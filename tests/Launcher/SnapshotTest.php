<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Launcher;

use Dynoxide\Dynoxide;
use Dynoxide\Options;
use Dynoxide\Server;
use Dynoxide\Tests\Support\ChildEnv;
use Dynoxide\Tests\Support\Dynamo;
use Dynoxide\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * A server started from a snapshot runs on a copy of the seed: what it writes
 * never reaches the seed, and the copy goes when it stops.
 *
 * DYNOXIDE_TEST_BINARY names a 1.7.0 or later binary; without it these tests
 * are skipped.
 */
final class SnapshotTest extends TestCase
{
    use TempDir;

    private const HOLD_SCRIPT = __DIR__ . '/../Fixtures/scripts/hold-server.php';

    /** @var list<Server> */
    private array $servers = [];

    /** @var list<resource> */
    private array $processes = [];

    private string $binary;

    protected function setUp(): void
    {
        $binary = getenv('DYNOXIDE_TEST_BINARY');
        if ($binary === false || $binary === '') {
            self::markTestSkipped('Set DYNOXIDE_TEST_BINARY to a Dynoxide 1.7.0 or later binary.');
        }
        $this->binary = $binary;
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        foreach ($this->processes as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    public function testTheSeedIsNeverWrittenAndTheCopyGoesAtStop(): void
    {
        $seed = $this->seed();
        $before = self::state($seed);

        $server = $this->start($seed);
        self::assertSame(['S' => 'still here'], PersistenceTest::read($server->endpoint));
        self::put($server->endpoint, 'two');
        self::assertSame('two', self::get($server->endpoint, 'two'), 'the write landed');
        $dir = (fn (): string => $this->process->outputDir)->call($server);
        self::assertSame(0, $server->stop());

        self::assertSame($before, self::state($seed), 'the seed and the files beside it are as they were');
        self::assertDirectoryDoesNotExist($dir, 'the copy went with the output directory');
    }

    public function testTwoServersFromOneSeedDoNotSeeEachOthersWrites(): void
    {
        $seed = $this->seed();
        $first = $this->start($seed);
        $second = $this->start($seed);

        self::put($first->endpoint, 'first');
        self::put($second->endpoint, 'second');

        self::assertSame(
            [['S' => 'still here'], 'first', null, ['S' => 'still here'], null, 'second'],
            [
                PersistenceTest::read($first->endpoint), self::get($first->endpoint, 'first'), self::get($first->endpoint, 'second'),
                PersistenceTest::read($second->endpoint), self::get($second->endpoint, 'first'), self::get($second->endpoint, 'second'),
            ],
        );
    }

    /**
     * A server killed outright leaves its writes in the -wal file, not yet
     * moved into the database file. A copy of the database file alone
     * doesn't have them, so the -wal has to come too.
     */
    public function testWritesStillInTheSeedsWalAreThere(): void
    {
        $seed = $this->tempDir() . DIRECTORY_SEPARATOR . 'killed.db';
        $this->writeAndKill($seed);
        clearstatcache();
        self::assertGreaterThan(0, (int) @filesize($seed . '-wal'), 'the kill left writes in the -wal');

        $alone = $this->tempDir() . DIRECTORY_SEPARATOR . 'alone.db';
        copy($seed, $alone);
        [$status] = Dynamo::call($this->start($alone)->endpoint, 'GetItem', ['TableName' => 'kept', 'Key' => ['id' => ['S' => 'one']]]);
        self::assertNotSame(200, $status, 'control: the database file alone lacks the table');

        self::assertSame(['S' => 'still here'], PersistenceTest::read($this->start($seed)->endpoint));
    }

    /** The schema adds the tables the seed lacks and leaves the seed's own alone. */
    public function testASchemaAddsOnlyTheTablesTheSeedLacks(): void
    {
        $seed = $this->seed();
        $schema = $this->tempDir() . DIRECTORY_SEPARATOR . 'schema.json';
        file_put_contents($schema, json_encode(array_map(static fn (string $name): array => ['Table' => [
            'TableName' => $name,
            'AttributeDefinitions' => [['AttributeName' => 'id', 'AttributeType' => 'S']],
            'KeySchema' => [['AttributeName' => 'id', 'KeyType' => 'HASH']],
            'BillingModeSummary' => ['BillingMode' => 'PAY_PER_REQUEST'],
        ]], ['kept', 'added']), JSON_THROW_ON_ERROR));

        $endpoint = $this->start($seed, $schema)->endpoint;

        [, $body] = Dynamo::call($endpoint, 'ListTables');
        self::assertSame(['added', 'kept'], $body['TableNames'] ?? null);
        self::assertSame(['S' => 'still here'], PersistenceTest::read($endpoint));
    }

    /** A seed in a directory of its own, holding the kept table and one item, written by a server that stopped cleanly. */
    private function seed(): string
    {
        $dir = $this->tempDir() . DIRECTORY_SEPARATOR . 'seed';
        mkdir($dir);
        $seed = $dir . DIRECTORY_SEPARATOR . 'seed.db';
        $server = Dynoxide::start(new Options(binary: $this->binary, dbPath: $seed, log: static function (): void {
        }));
        PersistenceTest::write($server->endpoint);
        self::assertSame(0, $server->stop());

        return $seed;
    }

    private function start(string $snapshot, ?string $schema = null): Server
    {
        return $this->servers[] = Dynoxide::start(new Options(binary: $this->binary, schema: $schema, snapshot: $snapshot, log: static function (): void {
        }));
    }

    /**
     * Writes the kept item to a database file through a server in another
     * process, then kills that server outright, so nothing is moved from the
     * -wal into the database file.
     */
    private function writeAndKill(string $dbPath): void
    {
        // The holding script is killed too, so its output directory goes
        // in this test's directory rather than the system's.
        $tmp = $this->tempDir() . DIRECTORY_SEPARATOR . 'tmp';
        mkdir($tmp);
        $env = getenv();
        foreach (array_keys($env) as $name) {
            if (in_array(strtoupper((string) $name), ['TMPDIR', 'TEMP', 'TMP'], true)) {
                unset($env[$name]);
            }
        }
        $stderr = $this->tempDir() . DIRECTORY_SEPARATOR . 'hold-stderr.txt';
        $process = proc_open(
            [PHP_BINARY, self::HOLD_SCRIPT, 'package', $this->binary, $this->tempDir(), $dbPath],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $stderr, 'a']],
            $pipes,
            null,
            ChildEnv::pairs(array_replace($env, ['TMPDIR' => $tmp, 'TEMP' => $tmp, 'TMP' => $tmp])),
        );
        self::assertIsResource($process);
        $this->processes[] = $process;
        $line = fgets($pipes[1]);
        self::assertIsString($line, 'the script printed nothing: ' . file_get_contents($stderr));
        ['endpoint' => $endpoint, 'pid' => $pid] = json_decode($line, true, 4, JSON_THROW_ON_ERROR);

        PersistenceTest::write($endpoint);
        $kill = PHP_OS_FAMILY === 'Windows'
            ? ['taskkill', '/F', '/PID', (string) $pid]
            : ['sh', '-c', 'kill -9 "$1"', 'sh', (string) $pid];
        $killer = proc_open($kill, [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', $stderr, 'a']], $killPipes);
        self::assertIsResource($killer);
        self::assertSame(0, proc_close($killer), 'the server was killed');

        // Gone once nothing answers, and on Windows once its files are let go.
        $deadline = microtime(true) + 5;
        while (self::answers($endpoint) && microtime(true) < $deadline) {
            usleep(50_000);
        }
        self::assertFalse(self::answers($endpoint), 'the server is gone');
        usleep(200_000);
    }

    private static function put(string $endpoint, string $id): void
    {
        [$status, $body] = Dynamo::call($endpoint, 'PutItem', ['TableName' => 'kept', 'Item' => ['id' => ['S' => $id]]]);
        self::assertSame(200, $status, json_encode($body) ?: '');
    }

    private static function get(string $endpoint, string $id): ?string
    {
        [$status, $body] = Dynamo::call($endpoint, 'GetItem', ['TableName' => 'kept', 'Key' => ['id' => ['S' => $id]]]);
        self::assertSame(200, $status, json_encode($body) ?: '');

        return $body['Item']['id']['S'] ?? null;
    }

    /**
     * The seed's bytes and modification time, and every file beside it, so a
     * -wal or -shm made by opening it would show.
     *
     * @return array<string, array{string, int|false}>
     */
    private static function state(string $seed): array
    {
        clearstatcache();
        $state = [];
        foreach (scandir(dirname($seed)) ?: [] as $entry) {
            $path = dirname($seed) . DIRECTORY_SEPARATOR . $entry;
            if (is_file($path)) {
                $state[$entry] = [hash_file('sha256', $path) ?: '', filemtime($path)];
            }
        }

        return $state;
    }

    private static function answers(string $endpoint): bool
    {
        $socket = @stream_socket_client(str_replace('http://', 'tcp://', $endpoint), $errno, $errstr, 0.5);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
