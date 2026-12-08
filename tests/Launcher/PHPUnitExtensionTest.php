<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Launcher;

use Dynoxide\Exception\StartException;
use Dynoxide\Process\ProcessTree;
use Dynoxide\Tests\Support\ChildEnv;
use Dynoxide\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs the projects in tests/Fixtures/projects under PHPUnit, ParaTest and
 * Pest with the extension configured, and checks what their tests saw.
 *
 * The binary is DYNOXIDE_TEST_BINARY if it's set, or else the release this
 * package embeds, from the cache or a download when DYNOXIDE_TEST_DOWNLOAD=1.
 *
 * The Pest tests are in the pest group. Pest 3 and later need PHP 8.2, and
 * Pest 2, the last for PHP 8.1, installs only beside PHPUnit releases that
 * Composer blocks for a security advisory, so PHP 8.1 runs without them.
 */
#[Group('embedded')]
final class PHPUnitExtensionTest extends TestCase
{
    use TempDir;

    private const ROOT = __DIR__ . '/../..';

    private const PROJECTS = __DIR__ . '/../Fixtures/projects';

    /** @var array<string, string> */
    private array $binaryEnv = [];

    protected function setUp(): void
    {
        $binary = getenv('DYNOXIDE_TEST_BINARY');
        if ($binary !== false && $binary !== '') {
            $this->binaryEnv = ['DYNOXIDE_BINARY' => $binary];
        } elseif (getenv('DYNOXIDE_TEST_DOWNLOAD') === '1') {
            $this->binaryEnv = ['DYNOXIDE_BINARY' => ''];
        } else {
            self::markTestSkipped('Set DYNOXIDE_TEST_BINARY, or DYNOXIDE_TEST_DOWNLOAD=1 to use the embedded release.');
        }
    }

    public function testEveryTestReachesOneServerThatIsGoneAfterwards(): void
    {
        [$code, $output, $reports] = $this->runTool('phpunit', $this->config('phpunit'));

        self::assertSame(0, $code, $output);
        self::assertSame(['a', 'b', 'c', 'isolated'], self::labels($reports));
        $endpoints = array_unique(array_column($reports, 'endpoint'));
        self::assertCount(1, $endpoints, 'one server, which the isolated child process reaches too');
        self::assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $endpoints[0]);
        self::assertSame([200], array_values(array_unique(array_column($reports, 'status'))));
        self::assertSame(1, substr_count($output, ', listening on '), $output);
        self::assertTheExtensionHandsOutTheServer($reports);
        self::assertAllStopped($endpoints);
    }

    public function testListingTestsStartsNoServer(): void
    {
        [$code, $output] = $this->runTool('phpunit', $this->config('phpunit'), ['--list-tests']);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('testReachesTheServer', $output);
        self::assertStringNotContainsString('Dynoxide', $output);
    }

    public function testParaTestGivesEachWorkerItsOwnServer(): void
    {
        [$code, $output, $reports] = $this->runTool('paratest', $this->config('phpunit'), ['--processes=3']);

        self::assertSame(0, $code, $output);
        self::assertSame(['a', 'b', 'c', 'isolated'], self::labels($reports));
        self::assertWorkersHaveTheirOwnServers($reports);
    }

    public function testParaTestWorkersEachGetTheirOwnDatabaseFile(): void
    {
        $config = $this->config('phpunit', '<parameter name="db-path" value="test.db"/>');
        [$code, $output, $reports] = $this->runTool('paratest', $config, ['--processes=3']);

        self::assertSame(0, $code, $output);
        $tokens = array_values(array_unique(array_column($reports, 'token')));
        sort($tokens);
        self::assertSame(['1', '2', '3'], $tokens);
        foreach ($tokens as $token) {
            self::assertFileExists(dirname($config) . "/test.db-{$token}");
        }
        self::assertFileDoesNotExist(dirname($config) . '/test.db', 'no worker uses the file a serial run would');
    }

    #[Group('pest')]
    public function testPest(): void
    {
        [$code, $output, $reports] = $this->runTool('pest', $this->config('pest'));

        self::assertSame(0, $code, $output);
        self::assertSame(['a', 'b', 'c'], self::labels($reports));
        self::assertCount(1, array_unique(array_column($reports, 'endpoint')));
        self::assertSame([200], array_values(array_unique(array_column($reports, 'status'))));
        self::assertTheExtensionHandsOutTheServer($reports);
        self::assertAllStopped(array_unique(array_column($reports, 'endpoint')));
    }

    #[Group('pest')]
    public function testPestInParallel(): void
    {
        [$code, $output, $reports] = $this->runTool('pest', $this->config('pest'), ['--parallel', '--processes=3']);

        self::assertSame(0, $code, $output . "\n" . json_encode($reports, JSON_PRETTY_PRINT));
        self::assertSame(['a', 'b', 'c'], self::labels($reports));
        self::assertWorkersHaveTheirOwnServers($reports);
    }

    /**
     * A server that can't start fails the run with the reason, and the tests,
     * which still run, are pointed at a loopback port where nothing listens
     * rather than at whatever the environment named.
     */
    public function testABinaryThatIsNotThereFailsTheRunAndKeepsTestsOffAws(): void
    {
        $config = $this->config('phpunit', '<parameter name="binary" value="no-such-dynoxide"/>');
        [$code, $output, $reports] = $this->runTool('phpunit', $config, [], ['AWS_ENDPOINT_URL_DYNAMODB' => 'https://dynamodb.eu-west-2.amazonaws.com']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString("Dynoxide didn't start", $output);
        self::assertStringContainsString('no-such-dynoxide', $output);
        self::assertSame(['a', 'b', 'c', 'isolated'], self::labels($reports));
        self::assertNowhere($reports);
    }

    /** A parameter that can't be read fails the run the same way. */
    public function testABadParameterFailsTheRunAndKeepsTestsOffAws(): void
    {
        $config = $this->config('phpunit', '<parameter name="timeout" value="soon"/>');
        [$code, $output, $reports] = $this->runTool('phpunit', $config, [], ['AWS_ENDPOINT_URL_DYNAMODB' => 'https://dynamodb.eu-west-2.amazonaws.com']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('timeout parameter must be a number of seconds', $output);
        self::assertSame(['a', 'b', 'c', 'isolated'], self::labels($reports));
        self::assertNowhere($reports);
    }

    /** Without worker numbers ParaTest's workers would share one file, so they don't start. */
    public function testParaTestWithoutTestTokensWontShareADatabaseFile(): void
    {
        $config = $this->config('phpunit', '<parameter name="db-path" value="test.db"/>');
        [$code, $output, $reports] = $this->runTool('paratest', $config, ['--processes=2', '--no-test-tokens']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('--no-test-tokens', $output);
        self::assertCount(4, $reports);
        self::assertNowhere($reports);
        self::assertSame([], glob(dirname($config) . '/test.db*'), 'no database file was opened');
    }

    /** ExecutionFinished still comes when a test fails, and stops the server. */
    public function testAFailingTestStillStopsTheServer(): void
    {
        [$code, $output, $reports] = $this->runTool('phpunit', $this->config('phpunit'), [], ['FIXTURE_FAIL' => '1']);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('failing on purpose', $output);
        self::assertSame([200], array_values(array_unique(array_column($reports, 'status'))));
        self::assertAllStopped(array_unique(array_column($reports, 'endpoint')));
    }

    /**
     * A worker hears that execution started once per test file; it tries to
     * start once. The binary here is a script that notes each time it's run
     * and then fails.
     */
    public function testAParaTestWorkerTriesToStartOnlyOnce(): void
    {
        $dir = $this->tempDir();
        $runs = $dir . DIRECTORY_SEPARATOR . 'runs.txt';
        if (PHP_OS_FAMILY === 'Windows') {
            $binary = $dir . DIRECTORY_SEPARATOR . 'counting.bat';
            file_put_contents($binary, "@echo run>>\"%COUNT_FILE%\"\r\n@exit /b 1\r\n");
        } else {
            $binary = $dir . DIRECTORY_SEPARATOR . 'counting';
            file_put_contents($binary, "#!/bin/sh\necho run >> \"\$COUNT_FILE\"\nexit 1\n");
            chmod($binary, 0755);
        }
        $config = $this->config('phpunit', '<parameter name="binary" value="' . htmlspecialchars($binary) . '"/>');
        [$code, $output, $reports] = $this->runTool('paratest', $config, ['--processes=1'], ['COUNT_FILE' => $runs]);

        self::assertNotSame(0, $code);
        self::assertStringContainsString("Dynoxide didn't start", $output);
        self::assertCount(4, $reports, 'four test files ran in the one worker');
        self::assertSame(1, count(file($runs, FILE_SKIP_EMPTY_LINES) ?: []), $output);
    }

    /**
     * The reset project's tests each count the items left in one table, and
     * the ones that write are followed by one that counts. With reset on,
     * every count is 0, including after a set-up that threw, skipped or was
     * marked incomplete, which PHPUnit follows with Test\Errored,
     * Test\Skipped or Test\MarkedIncomplete but no Test\Finished.
     * A test run in a separate process is reset after, since its events reach
     * the parent.
     */
    private const RESET = [
        'first' => 0, 'after-passing' => 0, 'failing' => 0, 'after-failing' => 0, 'erroring' => 0,
        'after-erroring' => 0, 'after-set-up-error' => 0, 'after-set-up-skip' => 0, 'after-set-up-incomplete' => 0, 'separate-process' => 0,
        'after-separate-process' => 0,
    ];

    /** The same tests with reset off: each count includes every earlier write. */
    private const NO_RESET = [
        'first' => 0, 'after-passing' => 1, 'failing' => 1, 'after-failing' => 2, 'erroring' => 2,
        'after-erroring' => 3, 'after-set-up-error' => 4, 'after-set-up-skip' => 5, 'after-set-up-incomplete' => 6, 'separate-process' => 6,
        'after-separate-process' => 7,
    ];

    public function testResetEmptiesTheTablesAfterEachTest(): void
    {
        $this->assertResets('phpunit', 'reset', []);
    }

    public function testResetEmptiesTheTablesAfterEachTestUnderParaTest(): void
    {
        $this->assertResets('paratest', 'reset', ['--processes=2']);
    }

    #[Group('pest')]
    public function testResetEmptiesTheTablesAfterEachTestUnderPest(): void
    {
        $this->assertResets('pest', 'reset-pest', []);
    }

    /**
     * Runs the project with reset on and with it off. The tests that expect
     * an empty table fail with it off, which shows they can.
     *
     * @param list<string> $args
     */
    private function assertResets(string $tool, string $project, array $args): void
    {
        // Pest's project has no separate-process or incomplete test.
        $expected = static fn (array $counts): array => $project === 'reset-pest'
            ? array_diff_key($counts, ['after-set-up-incomplete' => 0, 'separate-process' => 0, 'after-separate-process' => 0])
            : $counts;

        [$code, $output, $reports] = $this->runTool($tool, $this->config($project, '<parameter name="reset" value="true"/>'), $args);
        self::assertNotSame(0, $code, 'some tests fail or error on purpose');
        self::assertSame($expected(self::RESET), self::counts($reports), $output);
        self::assertStringNotContainsString("couldn't empty its tables", $output);
        self::assertStringNotContainsString('identical to 0', $output, 'no test that expects an empty table failed');

        [$code, $output, $reports] = $this->runTool($tool, $this->config($project, '<parameter name="reset" value="false"/>'), $args);
        self::assertNotSame(0, $code);
        self::assertSame($expected(self::NO_RESET), self::counts($reports), $output);
        self::assertSame(3, substr_count($output, 'identical to 0'), 'the three tests that expect an empty table failed: ' . $output);
    }

    /** Reset also runs when the run starts, so items a database file kept from an earlier run are gone. */
    public function testResetEmptiesADatabaseFileFromAnEarlierRun(): void
    {
        $db = $this->tempDir() . DIRECTORY_SEPARATOR . 'kept.db';
        $parameters = static fn (string $reset): string => '<parameter name="db-path" value="' . htmlspecialchars($db) . '"/>'
            . '<parameter name="reset" value="' . $reset . '"/>';

        $this->runTool('phpunit', $this->config('reset', $parameters('false')));
        [, $output, $reports] = $this->runTool('phpunit', $this->config('reset', $parameters('false')));
        self::assertSame(7, self::counts($reports)['first'] ?? null, 'without reset the first test sees the last run\'s items: ' . $output);

        [, $output, $reports] = $this->runTool('phpunit', $this->config('reset', $parameters('true')));
        self::assertSame(self::RESET, self::counts($reports), $output);
    }

    /**
     * @param list<array{label: string, count: int}> $reports
     * @return array<string, int> each test's count, in the order the tests ran
     */
    private static function counts(array $reports): array
    {
        return array_column($reports, 'count', 'label');
    }

    /** Writes a configuration for one of the fixture projects into a fresh directory. */
    private function config(string $project, string $parameters = ''): string
    {
        $dir = $this->tempDir() . DIRECTORY_SEPARATOR . 'config';
        @mkdir($dir);
        $config = $dir . DIRECTORY_SEPARATOR . 'phpunit.xml';
        file_put_contents($config, strtr((string) file_get_contents(self::PROJECTS . "/{$project}/phpunit.xml.in"), [
            '{{AUTOLOAD}}' => self::path(self::ROOT . '/vendor/autoload.php'),
            '{{TESTS}}' => self::path(self::PROJECTS . "/{$project}/tests"),
            '{{PARAMETERS}}' => $parameters,
        ]));

        return $config;
    }

    /**
     * Runs a tool from vendor/bin on a configuration, from the package root
     * (Pest names test classes after their path from there).
     *
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{int, string, list<array{label: string, pid: int, token: string, endpoint: string, status: int}>}
     */
    private function runTool(string $tool, string $config, array $args = [], array $env = []): array
    {
        $script = self::ROOT . "/vendor/bin/{$tool}";
        if (!is_file($script)) {
            self::markTestSkipped("{$tool} isn't installed.");
        }
        $report = $this->tempDir() . DIRECTORY_SEPARATOR . 'report-' . bin2hex(random_bytes(4)) . '.jsonl';
        touch($report);
        $output = $this->tempDir() . DIRECTORY_SEPARATOR . 'output-' . bin2hex(random_bytes(4)) . '.txt';

        $childEnv = getenv();
        foreach (array_keys($childEnv) as $name) {
            if (in_array(strtoupper((string) $name), ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN', 'AWS_ENDPOINT_URL_DYNAMODB', 'DYNAMODB_ENDPOINT'], true)) {
                unset($childEnv[$name]);
            }
        }
        // array_replace, not array_merge, which would renumber a variable whose name is a number.
        $childEnv = ChildEnv::pairs(array_replace($childEnv, $this->binaryEnv, ['FIXTURE_REPORT' => $report], $env));

        // One handle for both streams, so they share a file position. Two
        // handles opened in append mode write over each other on Windows.
        $outputHandle = fopen($output, 'a');
        self::assertIsResource($outputHandle);
        $process = proc_open(
            [PHP_BINARY, $script, '-c', $config, '--colors=never', ...$args],
            [0 => ['pipe', 'r'], 1 => $outputHandle, 2 => $outputHandle],
            $pipes,
            self::path(self::ROOT),
            $childEnv,
        );
        fclose($outputHandle);
        self::assertIsResource($process);
        fclose($pipes[0]);
        // FIXTURE_DEADLINE shortens the wait, to check what a timeout leaves.
        $seconds = (float) (getenv('FIXTURE_DEADLINE') ?: 300);
        $deadline = microtime(true) + $seconds;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
            usleep(50_000);
        }
        if ($status['running']) {
            // Under ParaTest and Pest --parallel this is the parent: its
            // workers, and their servers, are its children.
            if (PHP_OS_FAMILY === 'Windows') {
                ProcessTree::killOnWindows($status['pid']);
            } else {
                ProcessTree::kill($status['pid']);
            }
            proc_terminate($process, 9);
            self::fail("{$tool} was still running after {$seconds} seconds:\n" . file_get_contents($output));
        }
        proc_close($process);

        $reports = [];
        foreach (file($report, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $reports[] = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
        }

        return [$status['exitcode'], (string) file_get_contents($output), $reports];
    }

    /** @param list<array{label: string}> $reports */
    private static function labels(array $reports): array
    {
        $labels = array_column($reports, 'label');
        sort($labels);

        return $labels;
    }

    /** @param list<array{token: string, endpoint: string, status: int}> $reports */
    private static function assertWorkersHaveTheirOwnServers(array $reports): void
    {
        $byToken = [];
        foreach ($reports as $report) {
            self::assertNotSame('', $report['token'], 'ran in a worker');
            self::assertSame(200, $report['status'], json_encode($report) ?: '');
            $byToken[$report['token']][] = $report['endpoint'];
        }
        self::assertGreaterThanOrEqual(2, count($byToken), 'more than one worker ran tests');
        $endpoints = [];
        foreach ($byToken as $token => $seen) {
            self::assertCount(1, array_unique($seen), "worker {$token} used one server");
            $endpoints[] = $seen[0];
        }
        self::assertCount(count($byToken), array_unique($endpoints), 'and no two workers shared one');
        self::assertTheExtensionHandsOutTheServer($reports);
        self::assertAllStopped($endpoints);
    }

    /**
     * Extension::server() is the server the environment points at, in every
     * process that ran the extension. A test run in a separate process
     * doesn't run it, so has none.
     *
     * @param list<array{label: string, endpoint: string, extension: string}> $reports
     */
    private static function assertTheExtensionHandsOutTheServer(array $reports): void
    {
        foreach ($reports as $report) {
            self::assertSame($report['label'] === 'isolated' ? 'none' : $report['endpoint'], $report['extension'], json_encode($report) ?: '');
        }
    }

    /** @param list<array{endpoint: string, status: int}> $reports */
    private static function assertNowhere(array $reports): void
    {
        foreach ($reports as $report) {
            self::assertSame('http://127.0.0.1:1', $report['endpoint']);
            self::assertSame(0, $report['status'], 'nothing answered');
            if ($report['label'] !== 'isolated') {
                self::assertSame('threw ' . StartException::class, $report['extension'], 'the extension hands out the failure');
                self::assertStringContainsString("Dynoxide didn't start", $report['failure'], 'the report says why');
            }
        }
    }

    /** @param iterable<string> $endpoints */
    private static function assertAllStopped(iterable $endpoints): void
    {
        foreach ($endpoints as $endpoint) {
            $socket = @stream_socket_client(str_replace('http://', 'tcp://', $endpoint), $errno, $errstr, 1.0);
            self::assertFalse($socket, "{$endpoint} is still answering after the run");
        }
    }

    private static function path(string $path): string
    {
        return realpath($path) ?: $path;
    }
}
