<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Launcher;

use Dynoxide\Binary\VersionCheck;
use Dynoxide\Cache\CacheDirectory;
use Dynoxide\Cache\Installer;
use Dynoxide\Download\Downloader;
use Dynoxide\Dynoxide;
use Dynoxide\Environment;
use Dynoxide\Options;
use Dynoxide\Platform;
use Dynoxide\Server;
use Dynoxide\Tests\Support\Dynamo;
use Dynoxide\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * A database file Dynoxide 1.8 wrote is upgraded the first time Dynoxide
 * 1.9.0 or later opens it, before the ready line. The server says so on
 * stderr first, and start() waits for the upgrade however short the ready
 * timeout is.
 *
 * DYNOXIDE_TEST_BINARY names a 1.9.0 or later binary; without it this test
 * is skipped. Dynoxide 1.8.2, which writes the database, is downloaded and
 * checksum-verified into the cache.
 */
final class UpgradeTest extends TestCase
{
    use TempDir;

    /** Enough that the upgrade takes well over the ready timeout: 1 to 3 seconds on an Apple M4. */
    private const ITEMS = 300_000;

    private const READY_TIMEOUT = 0.3;

    /** The Dynoxide 1.8.2 release's checksums, as src/Release.php had them for that release. */
    private const OLD_VERSION = '1.8.2';
    private const OLD_SHA256 = [
        'x86_64-unknown-linux-musl' => ['f3f37fc873ad65892c469930b118685e953eecc4b27dabbe35b220c6a53e2085', 'e1b858e18ac3fd3a4d11dd40c65c7ca911a425866607045664f4be015b007d40'],
        'aarch64-unknown-linux-musl' => ['5fe2d6882993b709736c58d5c5519437aee29f1bf9a1317dcf8d6a1b929c0b07', 'e4d6a8ec664631aafc76f2ba88be7ac06993f6bda5b832f5b56f688e690fa5c5'],
        'x86_64-apple-darwin' => ['d6bceeeabd041fb9de1e27d3397773614d94cd2aa5e1f5ae0b66e06dfa5dd622', 'c7499f6ee78b75393263bf9442a528533dcb4ed84de772dcde1abce578e0a071'],
        'aarch64-apple-darwin' => ['0a6dbe05f7eca0bcfa9b628f7e1b53884151c598205fc9418d028bf4d45d2285', '906b8c722c2b1976aafbc79cd791ccd515053ab8932158021ae472fae56b9009'],
        'x86_64-pc-windows-msvc' => ['49cdac8fdd1ebdd3683a0d1a17d2982580424105e59ca1f2651f626fcd563426', '0591dfa5f4ce68fbbbcb4322f13caa0dfb2247f08501bc2b179f948e71cea98d'],
    ];

    private ?Server $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testStartWaitsForADatabaseUpgradePastTheReadyTimeout(): void
    {
        $binary = getenv('DYNOXIDE_TEST_BINARY');
        if ($binary === false || $binary === '') {
            self::markTestSkipped('Set DYNOXIDE_TEST_BINARY to a Dynoxide 1.9.0 or later binary.');
        }
        $version = VersionCheck::run([$binary], $binary);
        if (version_compare((string) preg_replace('/[-+].*$/', '', $version), '1.9.0', '<')) {
            self::markTestSkipped("DYNOXIDE_TEST_BINARY is Dynoxide {$version}, which doesn't upgrade a 1.8 database. It needs 1.9.0 or later.");
        }

        $dbPath = $this->writeOldDatabase();

        $started = microtime(true);
        $this->server = Dynoxide::start(new Options(
            binary: $binary,
            dbPath: $dbPath,
            startTimeout: self::READY_TIMEOUT,
            log: static function (): void {
            },
        ));
        $took = microtime(true) - $started;

        $stderr = (string) file_get_contents($this->outputDir($this->server) . DIRECTORY_SEPARATOR . 'stderr.log');
        self::assertMatchesRegularExpression('/^Dynoxide is upgrading this database/m', $stderr);
        self::assertMatchesRegularExpression('/^Dynoxide finished upgrading this database/m', $stderr);
        self::assertGreaterThan(self::READY_TIMEOUT, $took, 'the upgrade took longer than the ready timeout, and was waited for');

        [$status, $body] = Dynamo::call($this->server->endpoint, 'Query', [
            'TableName' => 'things',
            'IndexName' => 'byKind',
            'KeyConditionExpression' => 'kind = :k',
            'ExpressionAttributeValues' => [':k' => ['S' => 'k7']],
            'Select' => 'COUNT',
        ]);
        self::assertSame([200, self::ITEMS / 50], [$status, $body['Count'] ?? null]);
    }

    /** Writes a table with a global secondary index through Dynoxide 1.8.2's import. */
    private function writeOldDatabase(): string
    {
        $dir = $this->tempDir();
        $data = $dir . DIRECTORY_SEPARATOR . 'export' . DIRECTORY_SEPARATOR . 'things' . DIRECTORY_SEPARATOR . 'data';
        mkdir($data, 0700, true);
        $file = fopen($data . DIRECTORY_SEPARATOR . 'part.jsonl', 'wb');
        self::assertNotFalse($file);
        for ($i = 0; $i < self::ITEMS; $i++) {
            fwrite($file, '{"Item":{"id":{"S":"item-' . $i . '"},"kind":{"S":"k' . ($i % 50) . '"}}}' . "\n");
        }
        fclose($file);
        $schema = $dir . DIRECTORY_SEPARATOR . 'schema.json';
        file_put_contents($schema, json_encode(['Table' => [
            'TableName' => 'things',
            'AttributeDefinitions' => [
                ['AttributeName' => 'id', 'AttributeType' => 'S'],
                ['AttributeName' => 'kind', 'AttributeType' => 'S'],
            ],
            'KeySchema' => [['AttributeName' => 'id', 'KeyType' => 'HASH']],
            'BillingModeSummary' => ['BillingMode' => 'PAY_PER_REQUEST'],
            'GlobalSecondaryIndexes' => [[
                'IndexName' => 'byKind',
                'KeySchema' => [['AttributeName' => 'kind', 'KeyType' => 'HASH'], ['AttributeName' => 'id', 'KeyType' => 'RANGE']],
                'Projection' => ['ProjectionType' => 'ALL'],
            ]],
        ]], JSON_THROW_ON_ERROR));

        $dbPath = $dir . DIRECTORY_SEPARATOR . 'old.db';
        $process = proc_open(
            [$this->oldBinary(), 'import', '--source', dirname($data, 2), '--schema', $schema, '--output', $dbPath],
            [1 => ['file', $dir . DIRECTORY_SEPARATOR . 'import.log', 'w'], 2 => ['file', $dir . DIRECTORY_SEPARATOR . 'import.log', 'a']],
            $pipes,
        );
        self::assertNotFalse($process);
        $status = proc_close($process);
        self::assertSame(0, $status, 'Dynoxide 1.8.2 imported the items: ' . file_get_contents($dir . DIRECTORY_SEPARATOR . 'import.log'));

        return $dbPath;
    }

    private function oldBinary(): string
    {
        $env = Environment::normalise(getenv());
        $platform = Platform::detect();
        [$archive, $binary] = self::OLD_SHA256[$platform->target];

        return (new Installer(
            CacheDirectory::fromEnvironment($env),
            new Downloader($env),
            $platform,
            self::OLD_VERSION,
            $archive,
            $binary,
        ))->install();
    }

    private function outputDir(Server $server): string
    {
        return (function (): string {
            return $this->process->outputDir;
        })->call($server);
    }
}
