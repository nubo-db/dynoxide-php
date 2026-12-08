<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Launcher;

use Dynoxide\Binary\VersionCheck;
use Dynoxide\Dynoxide;
use Dynoxide\Options;
use Dynoxide\Server;
use Dynoxide\Tests\Support\Dynamo;
use PHPUnit\Framework\TestCase;

/**
 * Server::emptyTables() against a real server: every item goes, whatever the
 * key's shape, and tables that aren't named keep theirs.
 *
 * DYNOXIDE_TEST_BINARY names the binary; without it these tests are skipped.
 * The strict timing tests also need 1.9.0 or later.
 */
final class EmptyTablesTest extends TestCase
{
    private ?Server $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testEmptiesTheNamedTablesAndLeavesTheOthers(): void
    {
        $endpoint = $this->start()->endpoint;
        $this->createTable($endpoint, 'hashed', ['id' => 'S']);
        $this->createTable($endpoint, 'ranged', ['pk' => 'S', 'sk' => 'S']);
        $this->createTable($endpoint, 'kept', ['id' => 'S']);
        for ($i = 0; $i < 60; $i++) {
            $this->put($endpoint, 'hashed', ['id' => ['S' => "item-{$i}"]]);
            $this->put($endpoint, 'ranged', ['pk' => ['S' => 'p' . ($i % 3)], 'sk' => ['S' => "s{$i}"]]);
        }
        for ($i = 0; $i < 5; $i++) {
            $this->put($endpoint, 'kept', ['id' => ['S' => "item-{$i}"]]);
        }

        self::assertSame([], $this->server?->emptyTables(['hashed', 'ranged']));

        self::assertSame(['hashed' => 0, 'ranged' => 0, 'kept' => 5], [
            'hashed' => $this->items($endpoint, 'hashed'),
            'ranged' => $this->items($endpoint, 'ranged'),
            'kept' => $this->items($endpoint, 'kept'),
        ]);
    }

    public function testNullEmptiesEveryTableOnTheServer(): void
    {
        $endpoint = $this->start()->endpoint;
        // ListTables returns at most 100 names a page, so this needs a second.
        $names = [];
        for ($i = 0; $i < 101; $i++) {
            $names[] = $name = sprintf('table-%03d', $i);
            $this->createTable($endpoint, $name, ['id' => 'S']);
            $this->put($endpoint, $name, ['id' => ['S' => 'one']]);
        }
        self::assertArrayHasKey('LastEvaluatedTableName', Dynamo::call($endpoint, 'ListTables')[1]);

        self::assertSame([], $this->server?->emptyTables());

        $counts = array_map(fn (string $name): int => $this->items($endpoint, $name), $names);
        self::assertSame(array_fill(0, 101, 0), $counts);
    }

    public function testDeletesByKeysNamedWithReservedWordsAndOfEveryType(): void
    {
        $endpoint = $this->start()->endpoint;
        $this->createTable($endpoint, 'reserved', ['key' => 'S', 'name' => 'S']);
        $this->createTable($endpoint, 'typed', ['n' => 'N', 'b' => 'B']);
        // PHP makes the name "0" an integer array key.
        $this->createTable($endpoint, 'numbered', ['0' => 'S']);
        foreach (['10', '-3.25', '0.5', '12345678901234567890'] as $i => $number) {
            $this->put($endpoint, 'reserved', ['key' => ['S' => "k{$i}"], 'name' => ['S' => "n{$i}"]]);
            $this->put($endpoint, 'typed', ['n' => ['N' => $number], 'b' => ['B' => base64_encode(random_bytes(16))]]);
            $this->put($endpoint, 'numbered', ['0' => ['S' => "z{$i}"]]);
        }

        self::assertSame([], $this->server?->emptyTables(['reserved', 'typed', 'numbered']));

        self::assertSame(
            [0, 0, 0],
            [$this->items($endpoint, 'reserved'), $this->items($endpoint, 'typed'), $this->items($endpoint, 'numbered')],
        );
    }

    public function testLeavesNothingInTheIndexes(): void
    {
        $endpoint = $this->start()->endpoint;
        self::assertSame(200, Dynamo::call($endpoint, 'CreateTable', [
            'TableName' => 'indexed',
            'AttributeDefinitions' => [
                ['AttributeName' => 'pk', 'AttributeType' => 'S'],
                ['AttributeName' => 'sk', 'AttributeType' => 'S'],
                ['AttributeName' => 'g', 'AttributeType' => 'S'],
                ['AttributeName' => 'l', 'AttributeType' => 'S'],
            ],
            'KeySchema' => [['AttributeName' => 'pk', 'KeyType' => 'HASH'], ['AttributeName' => 'sk', 'KeyType' => 'RANGE']],
            'GlobalSecondaryIndexes' => [[
                'IndexName' => 'by-g',
                'KeySchema' => [['AttributeName' => 'g', 'KeyType' => 'HASH']],
                'Projection' => ['ProjectionType' => 'ALL'],
            ]],
            'LocalSecondaryIndexes' => [[
                'IndexName' => 'by-l',
                'KeySchema' => [['AttributeName' => 'pk', 'KeyType' => 'HASH'], ['AttributeName' => 'l', 'KeyType' => 'RANGE']],
                'Projection' => ['ProjectionType' => 'ALL'],
            ]],
            'BillingMode' => 'PAY_PER_REQUEST',
        ])[0]);
        for ($i = 0; $i < 30; $i++) {
            $this->put($endpoint, 'indexed', ['pk' => ['S' => 'p'], 'sk' => ['S' => "s{$i}"], 'g' => ['S' => 'same'], 'l' => ['S' => "l{$i}"]]);
        }
        $queries = [
            'by-g' => ['#a' => 'g', ':v' => 'same'],
            'by-l' => ['#a' => 'pk', ':v' => 'p'],
        ];
        $counts = function () use ($endpoint, $queries): array {
            $counts = [];
            foreach ($queries as $index => $q) {
                [$status, $body] = Dynamo::call($endpoint, 'Query', [
                    'TableName' => 'indexed',
                    'IndexName' => $index,
                    'KeyConditionExpression' => '#a = :v',
                    'ExpressionAttributeNames' => ['#a' => $q['#a']],
                    'ExpressionAttributeValues' => [':v' => ['S' => $q[':v']]],
                    'Select' => 'COUNT',
                ]);
                self::assertSame(200, $status, json_encode($body) ?: '');
                $counts[$index] = $body['Count'] ?? null;
            }

            return $counts;
        };
        self::assertSame(['by-g' => 30, 'by-l' => 30], $counts());

        self::assertSame([], $this->server?->emptyTables(['indexed']));

        self::assertSame(['by-g' => 0, 'by-l' => 0], $counts());
        self::assertSame(0, $this->items($endpoint, 'indexed'));
    }

    public function testEmptiesATableLargerThanOneScanPage(): void
    {
        $endpoint = $this->start()->endpoint;
        $this->createTable($endpoint, 'large', ['id' => 'S']);
        $padding = str_repeat('x', 300_000);
        for ($i = 0; $i < 8; $i++) {
            $this->put($endpoint, 'large', ['id' => ['S' => "item-{$i}"], 'padding' => ['S' => $padding]]);
        }
        // Scan's 1 MB page counts the whole item, not only the projected key,
        // so the reset's own Scan has to page too.
        [, $page] = Dynamo::call($endpoint, 'Scan', [
            'TableName' => 'large',
            'ProjectionExpression' => '#k0',
            'ExpressionAttributeNames' => ['#k0' => 'id'],
        ]);
        self::assertArrayHasKey('LastEvaluatedKey', $page);

        self::assertSame([], $this->server?->emptyTables(['large']));

        self::assertSame(0, $this->items($endpoint, 'large'));
    }

    public function testSkipsAndNamesTablesThatDontExist(): void
    {
        $endpoint = $this->start()->endpoint;
        $this->createTable($endpoint, 'present', ['id' => 'S']);
        $this->createTable($endpoint, 'deleted', ['id' => 'S']);
        $this->put($endpoint, 'present', ['id' => ['S' => 'one']]);
        self::assertSame(200, Dynamo::call($endpoint, 'DeleteTable', ['TableName' => 'deleted'])[0]);

        self::assertSame(['absent', 'deleted'], $this->server?->emptyTables(['absent', 'present', 'deleted']));

        self::assertSame(0, $this->items($endpoint, 'present'));
    }

    public function testWaitsForARestoredTableThatIsStillCreating(): void
    {
        $endpoint = $this->start(strictTiming: true)->endpoint;
        $this->createTable($endpoint, 'source', ['id' => 'S']);
        $this->describeUntilActive($endpoint, 'source');
        for ($i = 0; $i < 30; $i++) {
            $this->put($endpoint, 'source', ['id' => ['S' => "item-{$i}"]]);
        }
        [$status, $backup] = Dynamo::call($endpoint, 'CreateBackup', ['TableName' => 'source', 'BackupName' => 'backup']);
        self::assertSame(200, $status, json_encode($backup) ?: '');
        $arn = (string) ($backup['BackupDetails']['BackupArn'] ?? '');
        // A first restore shows what the backup holds. The backup is in use
        // until that restore has finished, so it goes first.
        self::assertSame(200, Dynamo::call($endpoint, 'RestoreTableFromBackup', ['TargetTableName' => 'witness', 'BackupArn' => $arn])[0]);
        $this->describeUntilActive($endpoint, 'witness');
        self::assertSame(30, $this->items($endpoint, 'witness'));
        [$status, $restore] = Dynamo::call($endpoint, 'RestoreTableFromBackup', ['TargetTableName' => 'restored', 'BackupArn' => $arn]);
        self::assertSame(200, $status, json_encode($restore) ?: '');
        // Refused while CREATING. An item operation doesn't move the table
        // on, where DescribeTable would.
        self::assertSame(400, Dynamo::call($endpoint, 'PutItem', ['TableName' => 'restored', 'Item' => ['id' => ['S' => 'x']]])[0]);

        // Not skipped: a CREATING table also refuses Scan as not found.
        self::assertSame([], $this->server?->emptyTables(['restored']));

        self::assertSame(0, $this->items($endpoint, 'restored'));
    }

    public function testUnderStrictTimingSkipsAndNamesATableBeingDeleted(): void
    {
        $endpoint = $this->start(strictTiming: true)->endpoint;
        $this->createTable($endpoint, 'going', ['id' => 'S']);
        $this->describeUntilActive($endpoint, 'going');
        $this->put($endpoint, 'going', ['id' => ['S' => 'one']]);
        self::assertSame(200, Dynamo::call($endpoint, 'DeleteTable', ['TableName' => 'going'])[0]);

        self::assertSame(['going'], $this->server?->emptyTables(['going']));
    }

    /** @param array<string, string> $keys attribute name to type, hash key first */
    private function createTable(string $endpoint, string $name, array $keys): void
    {
        $definitions = [];
        $schema = [];
        foreach ($keys as $attribute => $type) {
            $definitions[] = ['AttributeName' => (string) $attribute, 'AttributeType' => $type];
            $schema[] = ['AttributeName' => (string) $attribute, 'KeyType' => $schema === [] ? 'HASH' : 'RANGE'];
        }
        [$status, $body] = Dynamo::call($endpoint, 'CreateTable', [
            'TableName' => $name,
            'AttributeDefinitions' => $definitions,
            'KeySchema' => $schema,
            'BillingMode' => 'PAY_PER_REQUEST',
        ]);
        self::assertSame(200, $status, json_encode($body) ?: '');
    }

    /** @param array<string, array<string, string>> $item */
    private function put(string $endpoint, string $table, array $item): void
    {
        [$status, $body] = Dynamo::call($endpoint, 'PutItem', ['TableName' => $table, 'Item' => (object) $item]);
        self::assertSame(200, $status, json_encode($body) ?: '');
    }

    private function items(string $endpoint, string $table): int
    {
        $count = 0;
        $input = ['TableName' => $table, 'Select' => 'COUNT'];
        do {
            [$status, $body] = Dynamo::call($endpoint, 'Scan', $input);
            self::assertSame(200, $status, json_encode($body) ?: '');
            $count += (int) ($body['Count'] ?? 0);
            $input['ExclusiveStartKey'] = $body['LastEvaluatedKey'] ?? null;
        } while ($input['ExclusiveStartKey'] !== null);

        return $count;
    }

    private function describeUntilActive(string $endpoint, string $table): void
    {
        for ($i = 0; $i < 10; $i++) {
            if ((Dynamo::call($endpoint, 'DescribeTable', ['TableName' => $table])[1]['Table']['TableStatus'] ?? null) === 'ACTIVE') {
                return;
            }
        }
        self::fail("{$table} never became ACTIVE.");
    }

    private function start(bool $strictTiming = false): Server
    {
        $binary = getenv('DYNOXIDE_TEST_BINARY');
        if ($binary === false || $binary === '') {
            self::markTestSkipped('Set DYNOXIDE_TEST_BINARY to a Dynoxide binary.');
        }
        if ($strictTiming) {
            $version = VersionCheck::run([$binary], $binary);
            if (version_compare((string) preg_replace('/[-+].*$/', '', $version), '1.9.0', '<')) {
                self::markTestSkipped("DYNOXIDE_TEST_BINARY is Dynoxide {$version}, which has no --strict-timing. It needs 1.9.0 or later.");
            }
        }

        return $this->server = Dynoxide::start(new Options(binary: $binary, strictTiming: $strictTiming, log: static function (): void {
        }));
    }
}
