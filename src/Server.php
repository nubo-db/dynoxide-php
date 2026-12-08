<?php

declare(strict_types=1);

namespace Dynoxide;

use Dynoxide\Exception\DynoxideException;
use Dynoxide\Exception\TableResetException;
use Dynoxide\Process\DynamoClient;
use Dynoxide\Process\ServerProcess;

/**
 * A running Dynoxide server.
 *
 * The server keeps running if this object goes out of scope, and stops when
 * stop() is called or PHP exits. If PHP is killed outright or dies of a fatal
 * error, a Dynoxide 1.7.0 or later server stops by itself once it notices; an
 * older one keeps running.
 */
final class Server
{
    public const REGION = AwsEnvironment::REGION;
    public const ACCESS_KEY_ID = AwsEnvironment::ACCESS_KEY_ID;
    public const SECRET_ACCESS_KEY = AwsEnvironment::SECRET_ACCESS_KEY;

    /** DynamoDB's limit on the requests in one BatchWriteItem. */
    private const BATCH_SIZE = 25;

    /** How many times one batch is sent before the items it leaves unprocessed are an error. */
    private const BATCH_ATTEMPTS = 10;

    /** How long a table that's still being created is waited for. */
    private const CREATING_WAIT_SECONDS = 10.0;

    /**
     * Seconds each call emptyTables() makes may take. Only tests change it,
     * to see a hung server without waiting out the full timeout.
     */
    private float $callTimeout = 30.0;

    public readonly string $region;
    public readonly string $accessKeyId;
    public readonly string $secretAccessKey;

    /** @internal Servers come from Dynoxide::start(). */
    public function __construct(
        public readonly string $endpoint,
        public readonly string $host,
        public readonly int $port,
        private readonly ServerProcess $process,
    ) {
        $this->region = self::REGION;
        $this->accessKeyId = self::ACCESS_KEY_ID;
        $this->secretAccessKey = self::SECRET_ACCESS_KEY;
    }

    /**
     * Settings for the AWS SDK's DynamoDbClient: new DynamoDbClient($server->clientConfig()).
     *
     * @return array{endpoint: string, region: string, version: string, credentials: array{key: string, secret: string}}
     */
    public function clientConfig(): array
    {
        return [
            'endpoint' => $this->endpoint,
            'region' => $this->region,
            'version' => 'latest',
            'credentials' => ['key' => $this->accessKeyId, 'secret' => $this->secretAccessKey],
        ];
    }

    /**
     * The variables exportEnv() sets. AWS_ENDPOINT_URL is never among them:
     * it would send every AWS service to Dynoxide.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        return AwsEnvironment::for($this->endpoint);
    }

    /**
     * Points AWS SDKs in this process, and processes it starts, at this
     * server, through putenv(), $_ENV and $_SERVER. The credentials apply to
     * every AWS client that reads the environment, which is why this isn't
     * done on start.
     *
     * It also removes AWS_SESSION_TOKEN, so a real session token from CI
     * isn't sent along with the dummy credentials.
     */
    public function exportEnv(): void
    {
        AwsEnvironment::export($this->endpoint);
    }

    public function isRunning(): bool
    {
        return $this->process->exited() === null;
    }

    /**
     * Stops the server: closes its stdin and waits, then on Linux and macOS
     * sends SIGTERM and waits, then kills it. Safe to call more than once.
     *
     * @return int|null its exit status, or null if it was killed by a signal or couldn't be stopped.
     *         In a process forked after the start this does nothing and returns null.
     */
    public function stop(): ?int
    {
        $exited = $this->process->stop();

        return $exited === null || $exited['signaled'] ? null : $exited['exitcode'];
    }

    /**
     * Deletes every item from the named tables, or from every table on the
     * server when given null, leaving the tables themselves, their indexes
     * and their settings in place. Each table's key comes from DescribeTable,
     * and its items are found by a Scan of the table and deleted in batches
     * of 25.
     *
     * This only ever reaches this server, never the endpoint an app is
     * configured with. It isn't atomic: an item another client writes while
     * it runs may survive. Stream consumers see a REMOVE record for every
     * item it deletes. With strict timing, its DescribeTable calls move a
     * table on from CREATING as an SDK waiter's would, and a table that's
     * still CREATING (one being restored from a backup) is waited for, for up
     * to 10 seconds.
     *
     * A table that doesn't exist, is being deleted or disappears partway
     * through is passed over, not an error, and named in what's returned, so
     * the caller can create it again.
     *
     * @param list<string>|null $tables the tables to empty; null for every table, [] for none
     * @return list<string> the tables passed over because they didn't exist, were being deleted or
     *         disappeared partway through; [] when every table was emptied
     * @throws DynoxideException when $tables holds something other than a table name
     * @throws TableResetException when the server has stopped, doesn't answer in time, or refuses a call
     */
    public function emptyTables(?array $tables = null): array
    {
        if (!$this->isRunning()) {
            throw new TableResetException(
                "The Dynoxide server at {$this->endpoint} has stopped, so its tables can't be emptied. Start another server.",
            );
        }
        if ($tables !== null) {
            foreach ($tables as $table) {
                if (!is_string($table)) {
                    throw new DynoxideException(
                        'emptyTables() takes a list of table names, and was given ' . get_debug_type($table) . '.',
                    );
                }
            }
            $tables = array_values(array_unique($tables));
            if ($tables === []) {
                return [];
            }
        }

        $client = new DynamoClient($this->host, $this->port, $this->callTimeout);
        $skipped = [];
        foreach ($tables ?? self::listTables($client) as $table) {
            if (!self::emptyTable($client, $table)) {
                $skipped[] = $table;
            }
        }

        return $skipped;
    }

    /** @return list<string> */
    private static function listTables(DynamoClient $client): array
    {
        $names = [];
        $input = [];
        do {
            $page = $client->call('ListTables', $input);
            $found = $page['TableNames'] ?? null;
            if (!is_array($found)) {
                throw new TableResetException("Couldn't list the server's tables: Dynoxide's answer to ListTables has no TableNames.");
            }
            foreach ($found as $name) {
                if (is_string($name)) {
                    $names[] = $name;
                }
            }
            $last = $page['LastEvaluatedTableName'] ?? null;
            $input = ['ExclusiveStartTableName' => $last];
        } while (is_string($last));

        return $names;
    }

    /** Deletes every item in one table; false if the table was passed over. */
    private static function emptyTable(DynamoClient $client, string $table): bool
    {
        $keys = self::keyNames($client, $table);
        if ($keys === null) {
            return false;
        }

        // Placeholders, since key names such as "key" and "name" are reserved words.
        $names = [];
        foreach ($keys as $i => $key) {
            $names["#k{$i}"] = $key;
        }
        $scan = [
            'TableName' => $table,
            'ProjectionExpression' => implode(', ', array_keys($names)),
            'ExpressionAttributeNames' => $names,
        ];
        do {
            $page = $client->callOnTable('Scan', $scan, $table);
            if ($page === null) {
                return false;
            }
            $found = [];
            foreach (is_array($page['Items'] ?? null) ? $page['Items'] : [] as $item) {
                // The key's AttributeValues go back as they came, so a number
                // keeps its exact digits and binary stays base64. An object,
                // so a key attribute named "0" still encodes as a JSON map.
                $found[] = ['DeleteRequest' => ['Key' => (object) array_intersect_key((array) $item, array_flip($keys))]];
            }
            foreach (array_chunk($found, self::BATCH_SIZE) as $batch) {
                if (!self::deleteBatch($client, $table, $batch)) {
                    return false;
                }
            }
            $last = $page['LastEvaluatedKey'] ?? null;
            $scan['ExclusiveStartKey'] = $last;
        } while (is_array($last) && $last !== []);

        return true;
    }

    /**
     * The table's key attributes, hash key first, once it's ACTIVE; null if
     * it doesn't exist or is being deleted.
     *
     * @return list<string>|null
     */
    private static function keyNames(DynamoClient $client, string $table): ?array
    {
        $deadline = microtime(true) + self::CREATING_WAIT_SECONDS;
        while (true) {
            $described = $client->callOnTable('DescribeTable', ['TableName' => $table], $table);
            if ($described === null) {
                return null;
            }
            $status = $described['Table']['TableStatus'] ?? null;
            if ($status === 'DELETING') {
                return null;
            }
            if ($status !== 'CREATING') {
                break;
            }
            if (microtime(true) >= $deadline) {
                throw new TableResetException(
                    "Couldn't empty the table {$table}: it was still CREATING after "
                    . (int) self::CREATING_WAIT_SECONDS . ' seconds. Wait for it to be ACTIVE and try again.',
                );
            }
            usleep(20_000);
        }

        $hash = null;
        $range = null;
        foreach (is_array($described['Table']['KeySchema'] ?? null) ? $described['Table']['KeySchema'] : [] as $element) {
            $name = $element['AttributeName'] ?? null;
            if (is_string($name) && ($element['KeyType'] ?? null) === 'HASH') {
                $hash = $name;
            } elseif (is_string($name) && ($element['KeyType'] ?? null) === 'RANGE') {
                $range = $name;
            }
        }
        if ($hash === null) {
            throw new TableResetException("Couldn't empty the table {$table}: Dynoxide's answer to DescribeTable has no hash key in its KeySchema.");
        }

        return $range === null ? [$hash] : [$hash, $range];
    }

    /**
     * Deletes one batch, sending again whatever comes back unprocessed, with
     * a short wait that doubles each time. False if the table has gone.
     *
     * @param list<array<string, mixed>> $requests
     */
    private static function deleteBatch(DynamoClient $client, string $table, array $requests): bool
    {
        for ($attempt = 1; ; $attempt++) {
            $result = $client->callOnTable('BatchWriteItem', ['RequestItems' => [$table => $requests]], $table);
            if ($result === null) {
                return false;
            }
            $left = $result['UnprocessedItems'][$table] ?? [];
            if (!is_array($left) || $left === []) {
                return true;
            }
            if ($attempt === self::BATCH_ATTEMPTS) {
                $count = count($left);
                throw new TableResetException(
                    "Couldn't empty the table {$table}: Dynoxide still left {$count} " . ($count === 1 ? 'item' : 'items')
                    . ' unprocessed after ' . self::BATCH_ATTEMPTS . ' attempts to delete them. Try again, or stop the server and start another.',
                );
            }
            $requests = array_values($left);
            // 10, 20, 40 and 80 ms, then 100 ms each time: under a second in all.
            usleep(min(100_000, 10_000 * 2 ** ($attempt - 1)));
        }
    }
}
