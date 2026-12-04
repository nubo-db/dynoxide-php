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
 * With strictTiming a new table is CREATING until it has been described, and
 * refuses writes until then. Without it, a new table is ready at once.
 *
 * DYNOXIDE_TEST_BINARY names a 1.9.0 or later binary; without it these tests
 * are skipped.
 */
final class StrictTimingTest extends TestCase
{
    private const TABLE = [
        'TableName' => 'made',
        'AttributeDefinitions' => [['AttributeName' => 'id', 'AttributeType' => 'S']],
        'KeySchema' => [['AttributeName' => 'id', 'KeyType' => 'HASH']],
        'BillingMode' => 'PAY_PER_REQUEST',
    ];

    private const ITEM = ['TableName' => 'made', 'Item' => ['id' => ['S' => 'one']]];

    private ?Server $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testANewTableIsCreatingUntilItHasBeenDescribed(): void
    {
        $endpoint = $this->start(true)->endpoint;
        self::assertSame(200, Dynamo::call($endpoint, 'CreateTable', self::TABLE)[0]);

        [$status, $body] = Dynamo::call($endpoint, 'PutItem', self::ITEM);
        self::assertSame([400, 'ResourceNotFoundException'], [$status, substr((string) ($body['__type'] ?? ''), (int) strrpos((string) ($body['__type'] ?? ''), '#') + 1)]);
        self::assertSame('CREATING', Dynamo::call($endpoint, 'DescribeTable', ['TableName' => 'made'])[1]['Table']['TableStatus'] ?? null);
        self::assertSame('ACTIVE', Dynamo::call($endpoint, 'DescribeTable', ['TableName' => 'made'])[1]['Table']['TableStatus'] ?? null);
        self::assertSame(200, Dynamo::call($endpoint, 'PutItem', self::ITEM)[0]);
    }

    public function testWithoutItANewTableIsReadyAtOnce(): void
    {
        $endpoint = $this->start(false)->endpoint;
        self::assertSame(200, Dynamo::call($endpoint, 'CreateTable', self::TABLE)[0]);

        self::assertSame(200, Dynamo::call($endpoint, 'PutItem', self::ITEM)[0]);
    }

    private function start(bool $strictTiming): Server
    {
        $binary = getenv('DYNOXIDE_TEST_BINARY');
        if ($binary === false || $binary === '') {
            self::markTestSkipped('Set DYNOXIDE_TEST_BINARY to a Dynoxide 1.9.0 or later binary.');
        }
        $version = VersionCheck::run([$binary], $binary);
        if (version_compare((string) preg_replace('/[-+].*$/', '', $version), '1.9.0', '<')) {
            self::markTestSkipped("DYNOXIDE_TEST_BINARY is Dynoxide {$version}, which has no --strict-timing. It needs 1.9.0 or later.");
        }

        return $this->server = Dynoxide::start(new Options(binary: $binary, strictTiming: $strictTiming, log: static function (): void {
        }));
    }
}
