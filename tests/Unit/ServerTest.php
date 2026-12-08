<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Unit;

use Dynoxide\Exception\DynoxideException;
use Dynoxide\Exception\TableResetException;
use Dynoxide\Options;
use Dynoxide\Process\DynamoClient;
use Dynoxide\Process\TableEmptier;
use Dynoxide\Server;
use Dynoxide\Tests\Support\FakeServer;
use Dynoxide\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

final class ServerTest extends TestCase
{
    use TempDir;

    private const ACTIVE = ['Table' => [
        'TableName' => 'orders',
        'TableStatus' => 'ACTIVE',
        'KeySchema' => [['AttributeName' => 'n', 'KeyType' => 'HASH'], ['AttributeName' => 'b', 'KeyType' => 'RANGE']],
    ]];

    private const NOT_FOUND = ['status' => 400, 'body' => '{"__type":"com.amazonaws.dynamodb.v20120810#ResourceNotFoundException","message":"Requested resource not found"}'];

    private const NAMES = [
        'AWS_ENDPOINT_URL_DYNAMODB', 'AWS_ENDPOINT_URL_DYNAMODB_STREAMS', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_REGION',
        'AWS_DEFAULT_REGION', 'DYNAMODB_ENDPOINT', 'AWS_ENDPOINT_URL', 'AWS_SESSION_TOKEN',
        'AWS_IGNORE_CONFIGURED_ENDPOINT_URLS',
    ];

    private ?Server $server = null;

    /** A server whose endpoint answers DynamoDB calls, as fake-server.php's dynamo mode. */
    private ?Server $responder = null;

    private string $responderLog = '';

    /** @var array<string, array{string|false, mixed, mixed}> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->saved[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        $this->server = FakeServer::launcher()->start(FakeServer::binary(), new Options(log: static function (): void {
        }));
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->responder?->stop();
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

    public function testExportsTheContractsVariablesEveryWayPhpReadsThem(): void
    {
        $this->server?->exportEnv();

        $expected = [
            'AWS_ENDPOINT_URL_DYNAMODB' => 'http://127.0.0.1:54321',
            'AWS_ENDPOINT_URL_DYNAMODB_STREAMS' => 'http://127.0.0.1:54321',
            'AWS_ACCESS_KEY_ID' => 'dynoxide',
            'AWS_SECRET_ACCESS_KEY' => 'dynoxide',
            'AWS_REGION' => 'us-east-1',
            'AWS_DEFAULT_REGION' => 'us-east-1',
            'DYNAMODB_ENDPOINT' => 'http://127.0.0.1:54321',
            'AWS_IGNORE_CONFIGURED_ENDPOINT_URLS' => 'false',
        ];
        foreach ($expected as $name => $value) {
            self::assertSame([$value, $value, $value], [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null], $name);
        }
    }

    public function testRemovesARealSessionToken(): void
    {
        putenv('AWS_SESSION_TOKEN=real-token-from-ci');
        $_ENV['AWS_SESSION_TOKEN'] = $_SERVER['AWS_SESSION_TOKEN'] = 'real-token-from-ci';

        $this->server?->exportEnv();

        self::assertSame(
            [false, null, null],
            [getenv('AWS_SESSION_TOKEN'), $_ENV['AWS_SESSION_TOKEN'] ?? null, $_SERVER['AWS_SESSION_TOKEN'] ?? null],
        );
    }

    public function testOverridesASettingThatWouldSendTheTestsToAws(): void
    {
        // With this true, in the environment or the shared config file, the
        // SDKs ignore AWS_ENDPOINT_URL_DYNAMODB. The environment is read
        // first, so false here beats the config file too.
        putenv('AWS_IGNORE_CONFIGURED_ENDPOINT_URLS=true');
        $_ENV['AWS_IGNORE_CONFIGURED_ENDPOINT_URLS'] = $_SERVER['AWS_IGNORE_CONFIGURED_ENDPOINT_URLS'] = 'true';

        $this->server?->exportEnv();

        self::assertSame(
            ['false', 'false', 'false'],
            [getenv('AWS_IGNORE_CONFIGURED_ENDPOINT_URLS'), $_ENV['AWS_IGNORE_CONFIGURED_ENDPOINT_URLS'] ?? null, $_SERVER['AWS_IGNORE_CONFIGURED_ENDPOINT_URLS'] ?? null],
        );
    }

    public function testNeverSetsTheEndpointForEveryService(): void
    {
        $this->server?->exportEnv();

        self::assertSame([false, null, null], [getenv('AWS_ENDPOINT_URL'), $_ENV['AWS_ENDPOINT_URL'] ?? null, $_SERVER['AWS_ENDPOINT_URL'] ?? null]);
    }

    public function testStartingExportsNothing(): void
    {
        self::assertFalse(getenv('AWS_ENDPOINT_URL_DYNAMODB'));
        self::assertFalse(getenv('AWS_ACCESS_KEY_ID'));
    }

    public function testGivesTheSdkItsSettings(): void
    {
        self::assertSame(
            [
                'endpoint' => 'http://127.0.0.1:54321',
                'region' => 'us-east-1',
                'version' => 'latest',
                'credentials' => ['key' => 'dynoxide', 'secret' => 'dynoxide'],
            ],
            $this->server?->clientConfig(),
        );
    }

    public function testEmptyingNoTablesMakesNoCalls(): void
    {
        $server = $this->responder([]);

        self::assertSame([], $server->emptyTables([]));
        self::assertSame([], $this->calls());
    }

    public function testDeletesEachPageOfKeysInBatchesOf25(): void
    {
        $items = [];
        for ($i = 0; $i < 30; $i++) {
            $items[] = ['n' => ['N' => "{$i}.50"], 'b' => ['B' => base64_encode(chr($i))]];
        }
        $server = $this->responder([
            'DescribeTable' => [self::ok(self::ACTIVE)],
            'Scan' => [
                self::ok(['Items' => array_slice($items, 0, 28), 'LastEvaluatedKey' => $items[27]]),
                self::ok(['Items' => array_slice($items, 28)]),
            ],
            'BatchWriteItem' => [self::ok(['UnprocessedItems' => new \stdClass()])],
        ]);

        self::assertSame([], $server->emptyTables(['orders', 'orders']));

        $calls = $this->calls();
        self::assertSame(
            ['DescribeTable', 'Scan', 'BatchWriteItem', 'BatchWriteItem', 'Scan', 'BatchWriteItem'],
            array_column($calls, 0),
            'A table named twice is emptied once.',
        );
        self::assertSame([
            'TableName' => 'orders',
            'ProjectionExpression' => '#k0, #k1',
            'ExpressionAttributeNames' => ['#k0' => 'n', '#k1' => 'b'],
        ], $calls[1][1]);
        self::assertSame($items[27], $calls[4][1]['ExclusiveStartKey'] ?? null);
        $deleted = [];
        foreach ([2, 3, 5] as $i) {
            $requests = $calls[$i][1]['RequestItems']['orders'];
            self::assertLessThanOrEqual(25, count($requests));
            foreach ($requests as $request) {
                $deleted[] = $request['DeleteRequest']['Key'];
            }
        }
        // Passed back as they came: the number keeps its digits, the binary its base64.
        self::assertSame($items, $deleted);
    }

    public function testNullEmptiesEveryTableListed(): void
    {
        $server = $this->responder([
            'ListTables' => [
                self::ok(['TableNames' => ['first'], 'LastEvaluatedTableName' => 'first']),
                self::ok(['TableNames' => ['second']]),
            ],
            'DescribeTable' => [self::ok(self::ACTIVE)],
            'Scan' => [self::ok(['Items' => []])],
        ]);

        self::assertSame([], $server->emptyTables());

        $calls = $this->calls();
        self::assertSame(['ListTables', 'ListTables', 'DescribeTable', 'Scan', 'DescribeTable', 'Scan'], array_column($calls, 0));
        self::assertSame([[], ['ExclusiveStartTableName' => 'first']], [$calls[0][1], $calls[1][1]]);
        self::assertSame([['TableName' => 'first'], ['TableName' => 'second']], [$calls[2][1], $calls[4][1]]);
    }

    public function testPassesOverAndNamesTablesThatAreMissingOrBeingDeleted(): void
    {
        $deleting = self::ACTIVE;
        $deleting['Table']['TableStatus'] = 'DELETING';
        $server = $this->responder(['DescribeTable' => [self::NOT_FOUND, self::ok($deleting)]]);

        self::assertSame(['absent', 'going'], $server->emptyTables(['absent', 'going']));
        self::assertSame(['DescribeTable', 'DescribeTable'], array_column($this->calls(), 0));
    }

    public function testPassesOverAndNamesATableDeletedPartway(): void
    {
        $server = $this->responder([
            'DescribeTable' => [self::ok(self::ACTIVE)],
            'Scan' => [self::ok(['Items' => [['n' => ['N' => '1'], 'b' => ['B' => 'AA==']]]]), self::ok(['Items' => []])],
            'BatchWriteItem' => [self::NOT_FOUND],
        ]);

        self::assertSame(['orders'], $server->emptyTables(['orders', 'kept']));
        self::assertSame(['DescribeTable', 'Scan', 'BatchWriteItem', 'DescribeTable', 'Scan'], array_column($this->calls(), 0));
    }

    public function testWaitsForATableThatIsStillCreating(): void
    {
        $creating = self::ACTIVE;
        $creating['Table']['TableStatus'] = 'CREATING';
        $server = $this->responder([
            'DescribeTable' => [self::ok($creating), self::ok($creating), self::ok(self::ACTIVE)],
            'Scan' => [self::ok(['Items' => []])],
        ]);

        self::assertSame([], $server->emptyTables(['orders']));
        self::assertSame(['DescribeTable', 'DescribeTable', 'DescribeTable', 'Scan'], array_column($this->calls(), 0));
    }

    public function testSendsUnprocessedItemsAgain(): void
    {
        $key = ['n' => ['N' => '1'], 'b' => ['B' => 'AA==']];
        $other = ['n' => ['N' => '2'], 'b' => ['B' => 'AQ==']];
        $server = $this->responder([
            'DescribeTable' => [self::ok(self::ACTIVE)],
            'Scan' => [self::ok(['Items' => [$key, $other]])],
            'BatchWriteItem' => [
                self::ok(['UnprocessedItems' => ['orders' => [['DeleteRequest' => ['Key' => $other]]]]]),
                self::ok(['UnprocessedItems' => new \stdClass()]),
            ],
        ]);

        self::assertSame([], $server->emptyTables(['orders']));

        $batches = array_values(array_filter($this->calls(), static fn (array $c): bool => $c[0] === 'BatchWriteItem'));
        self::assertCount(2, $batches);
        self::assertSame([['DeleteRequest' => ['Key' => $other]]], $batches[1][1]['RequestItems']['orders']);
    }

    public function testGivesUpOnItemsLeftUnprocessedTenTimes(): void
    {
        $key = ['n' => ['N' => '1'], 'b' => ['B' => 'AA==']];
        $server = $this->responder([
            'DescribeTable' => [self::ok(self::ACTIVE)],
            'Scan' => [self::ok(['Items' => [$key]])],
            'BatchWriteItem' => [self::ok(['UnprocessedItems' => ['orders' => [['DeleteRequest' => ['Key' => $key]]]]])],
        ]);

        try {
            $server->emptyTables(['orders']);
            self::fail('Items left unprocessed every time should be an error.');
        } catch (TableResetException $e) {
            self::assertSame(
                "Couldn't empty the table orders: Dynoxide still left 1 item unprocessed after 10 attempts to delete them. "
                . 'Try again, or stop the server and start another.',
                $e->getMessage(),
            );
        }
        self::assertCount(10, array_filter($this->calls(), static fn (array $c): bool => $c[0] === 'BatchWriteItem'));
    }

    /**
     * The answers are decoded into arrays, where a key attribute named "0"
     * looks like a list. What goes back must still be a JSON object.
     */
    public function testAKeyNamedZeroGoesBackAsAnObject(): void
    {
        $zero = self::ACTIVE;
        $zero['Table']['KeySchema'] = [['AttributeName' => '0', 'KeyType' => 'HASH']];
        $server = $this->responder([
            'DescribeTable' => [self::ok($zero)],
            'Scan' => [
                ['body' => '{"Items":[{"0":{"S":"a"}}],"LastEvaluatedKey":{"0":{"S":"a"}}}'],
                ['body' => '{"Items":[]}'],
            ],
            'BatchWriteItem' => [
                ['body' => '{"UnprocessedItems":{"orders":[{"DeleteRequest":{"Key":{"0":{"S":"a"}}}}]}}'],
                ['body' => '{"UnprocessedItems":{}}'],
            ],
        ]);

        self::assertSame([], $server->emptyTables(['orders']));

        $bodies = $this->bodies();
        self::assertSame(['DescribeTable', 'Scan', 'BatchWriteItem', 'BatchWriteItem', 'Scan'], array_column($bodies, 0));
        $key = '{"0":{"S":"a"}}';
        self::assertStringContainsString('"Key":' . $key, $bodies[2][1], 'the first delete');
        self::assertStringContainsString('"Key":' . $key, $bodies[3][1], 'the unprocessed delete, sent again');
        self::assertStringContainsString('"ExclusiveStartKey":' . $key, $bodies[4][1], 'the next page of the scan');
    }

    public function testGivesUpOnATableStillCreatingAfterTheWait(): void
    {
        $creating = self::ACTIVE;
        $creating['Table']['TableStatus'] = 'CREATING';
        $server = $this->responder(['DescribeTable' => [self::ok($creating)]]);
        $emptier = new TableEmptier(new DynamoClient($server->host, $server->port), creatingWait: 0.2);

        try {
            $emptier->emptyTables(['orders']);
            self::fail('A table that stays CREATING should be an error.');
        } catch (TableResetException $e) {
            self::assertSame(
                "Couldn't empty the table orders: it was still CREATING after 0.2 seconds. Wait for it to be ACTIVE and try again.",
                $e->getMessage(),
            );
        }
        self::assertGreaterThan(1, count($this->calls()), 'it asked again while it waited');
        self::assertSame([], array_diff(array_column($this->calls(), 0), ['DescribeTable']));
    }

    public function testRefusesATableWithNoHashKey(): void
    {
        $rangeOnly = self::ACTIVE;
        $rangeOnly['Table']['KeySchema'] = [['AttributeName' => 'b', 'KeyType' => 'RANGE']];
        $server = $this->responder(['DescribeTable' => [self::ok($rangeOnly)]]);

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessage("Couldn't empty the table orders: Dynoxide's answer to DescribeTable has no hash key in its KeySchema.");

        $server->emptyTables(['orders']);
    }

    public function testRefusesAListOfTablesWithNoTableNames(): void
    {
        $server = $this->responder(['ListTables' => [['body' => '{}']]]);

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessage("Couldn't list the server's tables: Dynoxide's answer to ListTables has no TableNames.");

        $server->emptyTables();
    }

    public function testRefusesAnythingButTableNames(): void
    {
        $server = $this->responder([]);

        try {
            $server->emptyTables(['orders', 42]);
            self::fail('A number should be refused.');
        } catch (TableResetException $e) {
            self::fail('That is a mistake in the call, not a failed reset: ' . $e->getMessage());
        } catch (DynoxideException $e) {
            self::assertSame('emptyTables() takes a list of table names, and was given int.', $e->getMessage());
        }
        self::assertSame([], $this->calls());
    }

    public function testRefusesOnceTheServerHasStopped(): void
    {
        $server = $this->responder([]);
        $server->stop();

        foreach ([null, [], ['orders']] as $tables) {
            try {
                $server->emptyTables($tables);
                self::fail('A stopped server should be refused.');
            } catch (TableResetException $e) {
                self::assertSame(
                    "The Dynoxide server at {$server->endpoint} has stopped, so its tables can't be emptied. Start another server.",
                    $e->getMessage(),
                );
            }
        }
    }

    /** @param array<string, list<array<string, mixed>>> $routes responses by operation, in order */
    private function responder(array $routes): Server
    {
        $dir = $this->tempDir();
        $prefixed = [];
        foreach ($routes as $operation => $responses) {
            $prefixed["DynamoDB_20120810.{$operation}"] = $responses;
        }
        file_put_contents("{$dir}/routes.json", json_encode($prefixed));
        $this->responderLog = "{$dir}/log.jsonl";
        file_put_contents($this->responderLog, '');

        // A short grace, since on Windows the responder can't see stdin close.
        return $this->responder = FakeServer::launcher(
            ['FAKE_MODE' => 'dynamo', 'FAKE_ROUTES' => "{$dir}/routes.json", 'FAKE_LOG' => $this->responderLog],
            graceSeconds: 0.5,
        )->start(FakeServer::binary(), new Options(log: static function (): void {
        }));
    }

    /** @return list<array{string, array<string, mixed>}> each call's operation and input, in order */
    private function calls(): array
    {
        $calls = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->responderLog))) as $line) {
            $request = json_decode($line, true);
            $calls[] = [
                substr((string) $request['headers']['x-amz-target'], strlen('DynamoDB_20120810.')),
                json_decode((string) $request['body'], true),
            ];
        }

        return $calls;
    }

    /** @return list<array{string, string}> each call's operation and raw request body, in order */
    private function bodies(): array
    {
        $bodies = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->responderLog))) as $line) {
            $request = json_decode($line, true);
            $bodies[] = [
                substr((string) $request['headers']['x-amz-target'], strlen('DynamoDB_20120810.')),
                (string) $request['body'],
            ];
        }

        return $bodies;
    }

    /** @param array<string, mixed> $body */
    private static function ok(array $body): array
    {
        return ['body' => json_encode($body === [] ? new \stdClass() : $body)];
    }
}
