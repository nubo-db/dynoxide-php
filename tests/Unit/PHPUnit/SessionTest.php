<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Unit\PHPUnit;

use Dynoxide\Exception\StartException;
use Dynoxide\Exception\TableResetException;
use Dynoxide\Options;
use Dynoxide\PHPUnit\Extension;
use Dynoxide\PHPUnit\Session;
use Dynoxide\Process\DynamoClient;
use Dynoxide\Process\TableEmptier;
use Dynoxide\Server;
use Dynoxide\Tests\Support\FakeServer;
use Dynoxide\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    use TempDir;

    private const NAMES = [
        'AWS_ENDPOINT_URL_DYNAMODB', 'AWS_ENDPOINT_URL_DYNAMODB_STREAMS', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_REGION',
        'AWS_DEFAULT_REGION', 'DYNAMODB_ENDPOINT', 'AWS_SESSION_TOKEN', 'AWS_IGNORE_CONFIGURED_ENDPOINT_URLS',
    ];

    /** @var array<string, array{string|false, mixed, mixed}> */
    private array $saved = [];

    private int $starts = 0;

    private ?Server $started = null;

    private string $responderLog = '';

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->saved[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        }
    }

    protected function tearDown(): void
    {
        $this->started?->stop();
        self::loadExtension(null);
        foreach ($this->saved as $name => [$env, $envArray, $server]) {
            putenv($env === false ? $name : "{$name}={$env}");
            unset($_ENV[$name], $_SERVER[$name]);
            if ($envArray !== null) {
                $_ENV[$name] = $envArray;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
        }
    }

    private function fake(): \Closure
    {
        return function (): Server {
            $this->starts++;

            return $this->started = FakeServer::launcher()->start(FakeServer::binary(), new Options(log: static function (): void {
            }));
        };
    }

    private function failing(): \Closure
    {
        return function (): Server {
            $this->starts++;
            throw new StartException('the database is locked');
        };
    }

    public function testStartsOnceExportsAndStops(): void
    {
        $session = new Session($this->fake());

        $session->start();
        $session->start();

        self::assertSame(1, $this->starts);
        $server = $this->started;
        self::assertNotNull($server);
        self::assertTrue($server->isRunning());
        self::assertSame('http://127.0.0.1:54321', getenv('AWS_ENDPOINT_URL_DYNAMODB'));
        self::assertSame('http://127.0.0.1:54321', getenv('AWS_ENDPOINT_URL_DYNAMODB_STREAMS'));
        self::assertSame('http://127.0.0.1:54321', $_SERVER['DYNAMODB_ENDPOINT'] ?? null);

        $session->stop();
        self::assertFalse($server->isRunning());
    }

    public function testAFailedStartPointsTheTestsAtAPortWhereNothingListens(): void
    {
        putenv('AWS_ENDPOINT_URL_DYNAMODB=https://dynamodb.eu-west-2.amazonaws.com');
        putenv('AWS_ENDPOINT_URL_DYNAMODB_STREAMS=https://streams.dynamodb.eu-west-2.amazonaws.com');
        putenv('AWS_SESSION_TOKEN=real-token');
        putenv('AWS_IGNORE_CONFIGURED_ENDPOINT_URLS=true');
        $session = new Session($this->failing());

        try {
            $session->start();
            self::fail('expected the start to fail');
        } catch (StartException $e) {
            self::assertMatchesRegularExpression(
                "#^Dynoxide didn't start, so this run's DynamoDB calls go to http://127\\.0\\.0\\.1:1, where nothing is listening\\. the database is locked$#",
                $e->getMessage(),
            );
        }

        $endpoint = (string) getenv('AWS_ENDPOINT_URL_DYNAMODB');
        self::assertSame('http://127.0.0.1:1', $endpoint);
        self::assertSame($endpoint, $_ENV['AWS_ENDPOINT_URL_DYNAMODB'] ?? null);
        self::assertSame($endpoint, getenv('AWS_ENDPOINT_URL_DYNAMODB_STREAMS'));
        self::assertSame('dynoxide', getenv('AWS_ACCESS_KEY_ID'));
        self::assertFalse(getenv('AWS_SESSION_TOKEN'));
        self::assertSame('false', getenv('AWS_IGNORE_CONFIGURED_ENDPOINT_URLS'));
        self::assertFalse(@stream_socket_client(str_replace('http://', 'tcp://', $endpoint), $errno, $errstr, 0.5));
    }

    public function testAFailedStartIsNotRetried(): void
    {
        $session = new Session($this->failing());
        try {
            $session->start();
        } catch (StartException) {
        }

        $session->start();
        $session->stop();

        self::assertSame(1, $this->starts);
    }

    /**
     * Starts the fake server in its DynamoDB mode, answering each operation
     * with its list of routes in turn, and logging each call.
     *
     * @param array<string, list<array<string, mixed>>> $routes
     */
    private function responder(array $routes): \Closure
    {
        $dir = $this->tempDir();
        $prefixed = [];
        foreach ($routes as $operation => $responses) {
            $prefixed["DynamoDB_20120810.{$operation}"] = $responses;
        }
        file_put_contents("{$dir}/routes.json", json_encode($prefixed));
        $this->responderLog = "{$dir}/log.jsonl";
        file_put_contents($this->responderLog, '');

        return function () use ($dir): Server {
            $this->starts++;

            // A short grace, since on Windows the responder can't see stdin close.
            return $this->started = FakeServer::launcher(
                ['FAKE_MODE' => 'dynamo', 'FAKE_ROUTES' => "{$dir}/routes.json", 'FAKE_LOG' => $this->responderLog],
                graceSeconds: 0.5,
            )->start(FakeServer::binary(), new Options(log: static function (): void {
            }));
        };
    }

    /** @return list<string> the operations the responder was called with, in order */
    private function calls(): array
    {
        $calls = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->responderLog))) as $line) {
            $calls[] = substr((string) json_decode($line, true)['headers']['x-amz-target'], strlen('DynamoDB_20120810.'));
        }

        return $calls;
    }

    private const NO_TABLES = ['body' => '{"TableNames":[]}'];

    private const BROKEN = ['status' => 500, 'body' => '{"__type":"com.amazonaws.dynamodb.v20120810#InternalServerError","message":"Something broke"}'];

    public function testResetIsOffByDefault(): void
    {
        $session = new Session($this->responder(['ListTables' => [self::NO_TABLES]]));

        $session->start();
        $session->reset();

        self::assertSame([], $this->calls());
    }

    /** ParaTest announces the start once per test file; the first reset follows the one start. */
    public function testResetsOnceAtTheStartAndAfterEachTest(): void
    {
        $session = new Session($this->responder(['ListTables' => [self::NO_TABLES]]), true);

        $session->start();
        $session->start();
        $session->start();
        self::assertSame(1, $this->starts);
        self::assertSame(['ListTables'], $this->calls(), 'one reset however often the start is announced');

        $session->reset();
        $session->reset();
        self::assertSame(['ListTables', 'ListTables', 'ListTables'], $this->calls());
    }

    /**
     * A test whose setUp() errored, skipped or was marked incomplete gets no
     * Test\Finished, so that event is the cue. A test that ends this way once
     * prepared is reset when it finishes.
     */
    public function testATestThatEndsBeforeItWasPreparedResetsAndOneAfterDoesNot(): void
    {
        $session = new Session($this->responder(['ListTables' => [self::NO_TABLES]]), true);
        $session->start();

        $session->prepared('ATest::testOne');
        $session->endedUnprepared('ATest::testOne');
        self::assertSame(['ListTables'], $this->calls(), 'a prepared test waits for Test\Finished');

        $session->endedUnprepared('ATest::testTwo');
        self::assertSame(['ListTables', 'ListTables'], $this->calls(), 'a test that ended before it was prepared resets');
    }

    /**
     * A skip or incomplete in the test body comes after Test\Prepared and
     * before Test\Finished, so that test is reset once, by Test\Finished.
     * The next test, skipped in its setUp(), is reset on its own.
     */
    public function testATestThatSkipsOncePreparedIsResetOnceAndTheNextSkipInSetUpResetsAgain(): void
    {
        $session = new Session($this->responder(['ListTables' => [self::NO_TABLES]]), true);
        $session->start();

        $session->prepared('ATest::testOne');
        $session->endedUnprepared('ATest::testOne');
        $session->reset();
        self::assertSame(['ListTables', 'ListTables'], $this->calls(), 'one reset for a test skipped in its body');

        $session->endedUnprepared('ATest::testTwo');
        self::assertSame(['ListTables', 'ListTables', 'ListTables'], $this->calls(), 'a skip in the next setUp() resets');
    }

    public function testResetAfterTheStopDoesNothing(): void
    {
        $session = new Session($this->responder(['ListTables' => [self::NO_TABLES]]), true);
        $session->start();
        $session->stop();

        $session->reset();

        self::assertSame(['ListTables'], $this->calls());
    }

    /** The start failure is reported already; a warning after every test would bury it. */
    public function testResetAfterAFailedStartIsSilent(): void
    {
        $session = new Session($this->failing(), true);
        try {
            $session->start();
            self::fail('expected the start to fail');
        } catch (StartException) {
        }

        $session->reset();
        $session->reset();

        self::assertSame(1, $this->starts);
    }

    /** The environment is the server's even when the first reset fails. */
    public function testAFailedResetIsThrownEachTime(): void
    {
        $session = new Session($this->responder(['ListTables' => [self::BROKEN]]), true);

        foreach (['when the run started' => $session->start(...), 'after a test' => $session->reset(...)] as $when => $step) {
            foreach ([1, 2] as $_) {
                try {
                    $step();
                    self::fail('expected the reset to fail');
                } catch (TableResetException $e) {
                    self::assertSame(
                        "Dynoxide couldn't empty its tables {$when}, so the next test may see items this one wrote. "
                        . "Couldn't list the server's tables: Dynoxide refused ListTables with InternalServerError (Something broke).",
                        $e->getMessage(),
                    );
                }
                if ($when === 'when the run started') {
                    break;
                }
            }
        }
        self::assertNotNull($this->started);
        self::assertSame($this->started->endpoint, getenv('AWS_ENDPOINT_URL_DYNAMODB'));
        self::assertSame(['ListTables', 'ListTables', 'ListTables'], $this->calls());
    }

    public function testAServerThatDiedFailsOneResetAndLaterOnesAreSkipped(): void
    {
        $session = new Session($this->responder(['ListTables' => [self::NO_TABLES]]), true);
        $session->start();
        self::assertNotNull($this->started);
        // Stopped behind the session's back, as when it dies.
        $this->started->stop();

        try {
            $session->reset();
            self::fail('expected the reset to fail');
        } catch (TableResetException $e) {
            self::assertStringStartsWith(
                "Dynoxide couldn't empty its tables after a test, so later tests may see items earlier ones wrote, "
                . "and this process won't try again. The Dynoxide server at {$this->started->endpoint} has stopped",
                $e->getMessage(),
            );
        }

        $session->reset();
        $session->reset();
        self::assertSame(['ListTables'], $this->calls());
    }

    public function testAServerThatHungCostsOneTimeoutNotOnePerTest(): void
    {
        $session = new Session(
            $this->responder(['ListTables' => [self::NO_TABLES, ['stall' => true]]]),
            true,
            static fn (Server $server): array => (new TableEmptier(new DynamoClient($server->host, $server->port, 0.5)))->emptyTables(null),
        );
        $session->start();
        self::assertNotNull($this->started);

        $started = microtime(true);
        try {
            $session->reset();
            self::fail('expected the reset to time out');
        } catch (TableResetException $e) {
            self::assertStringStartsWith(
                "Dynoxide couldn't empty its tables after a test, so later tests may see items earlier ones wrote, "
                . "and this process won't try again. Couldn't list the server's tables: the Dynoxide server didn't answer ListTables within 0.5 seconds.",
                $e->getMessage(),
            );
        }
        self::assertTrue($this->started->isRunning(), 'it hung rather than died');

        // The responder is still stalled on the first call, so a second one
        // would wait out the timeout and throw.
        $again = microtime(true);
        $session->reset();
        $session->reset();
        self::assertLessThan(0.25, microtime(true) - $again, 'later resets skip the hung server');
        self::assertLessThan(5.0, $again - $started);
    }

    public function testSnapshotWithResetFailsTheStartAndKeepsTestsOffAws(): void
    {
        putenv('AWS_ENDPOINT_URL_DYNAMODB=https://dynamodb.eu-west-2.amazonaws.com');
        $session = Extension::session(['snapshot' => 'seed.db', 'reset' => 'true'], '/project', start: $this->fake());

        try {
            $session->start();
            self::fail('expected the start to fail');
        } catch (StartException $e) {
            self::assertStringContainsString("The Dynoxide extension's snapshot and reset parameters can't be used together", $e->getMessage());
        }

        self::assertSame(0, $this->starts);
        self::assertSame('http://127.0.0.1:1', getenv('AWS_ENDPOINT_URL_DYNAMODB'));
        $session->reset();
    }

    public function testALogFileThatCantBeOpenedFailsTheStartAndKeepsTestsOffAws(): void
    {
        putenv('AWS_ENDPOINT_URL_DYNAMODB=https://dynamodb.eu-west-2.amazonaws.com');
        $base = $this->tempDir();
        $session = Extension::session(['log' => 'missing/dynoxide.log', 'reset' => 'true'], $base, start: $this->fake());

        try {
            $session->start();
            self::fail('expected the start to fail');
        } catch (StartException $e) {
            self::assertStringContainsString($base . DIRECTORY_SEPARATOR . 'missing/dynoxide.log', $e->getMessage());
        }

        self::assertSame(0, $this->starts);
        self::assertSame('http://127.0.0.1:1', getenv('AWS_ENDPOINT_URL_DYNAMODB'));
    }

    public function testTheExtensionsSessionResetsWhenTheParameterSaysSo(): void
    {
        $start = $this->responder(['ListTables' => [self::NO_TABLES]]);
        Extension::session([], '/project', start: static fn (): Server => $start())->start();
        $this->started?->stop();
        self::assertSame([], $this->calls());

        Extension::session(['reset' => 'true'], '/project', start: static fn (): Server => $start())->start();
        self::assertSame(['ListTables'], $this->calls());
    }

    /**
     * What bootstrap() does with the session, without PHPUnit's runner, or
     * with null, as in a process where the extension isn't loaded.
     */
    private static function loadExtension(?Session $session): void
    {
        \Closure::bind(static function () use ($session): void {
            self::$session = $session;
        }, null, Extension::class)();
    }

    public function testTheExtensionHasNoServerWhenItIsNotLoaded(): void
    {
        self::loadExtension(null);

        self::assertNull(Extension::server());
    }

    public function testTheExtensionHandsOutItsServerWhileItRuns(): void
    {
        $session = new Session($this->fake());
        self::loadExtension($session);
        self::assertNull(Extension::server(), 'not started yet');

        $session->start();
        self::assertNotNull($this->started);
        self::assertSame($this->started, Extension::server());

        $session->stop();
        self::assertNull(Extension::server(), 'stopped');
    }

    public function testTheExtensionThrowsTheFailureOfAStartThatFailed(): void
    {
        $session = new Session($this->failing());
        self::loadExtension($session);
        try {
            $session->start();
            self::fail('expected the start to fail');
        } catch (StartException $thrown) {
        }

        foreach ([1, 2] as $_) {
            try {
                Extension::server();
                self::fail('expected the recorded failure');
            } catch (StartException $e) {
                self::assertSame($thrown, $e);
            }
        }
        $session->stop();
        $this->expectExceptionObject($thrown);
        Extension::server();
    }
}
