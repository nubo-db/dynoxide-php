<?php

declare(strict_types=1);

namespace Dynoxide\Process;

use Dynoxide\Exception\TableResetException;

/**
 * Deletes every item from a server's tables, leaving the tables themselves
 * in place, through the server's own API. Server::emptyTables() checks the
 * server is running and the table names are names, then hands over to this.
 *
 * Each table's key comes from DescribeTable, and its items are found by a
 * Scan of the table and deleted in batches of 25. A table that doesn't exist,
 * is being deleted or disappears partway through is passed over.
 *
 * @internal
 */
final class TableEmptier
{
    /** DynamoDB's limit on the requests in one BatchWriteItem. */
    private const BATCH_SIZE = 25;

    /** How many times one batch is sent before the items it leaves unprocessed are an error. */
    private const BATCH_ATTEMPTS = 10;

    /**
     * @param float $creatingWait seconds a table that's still being created is waited for. Only
     *        tests shorten it, to see the wait run out without waiting 10 seconds.
     */
    public function __construct(
        private readonly DynamoClient $client,
        private readonly float $creatingWait = 10.0,
    ) {
    }

    /**
     * @param list<string>|null $tables the tables to empty, each named once; null for every table
     * @return list<string> the tables passed over
     * @throws TableResetException when the server doesn't answer in time or refuses a call
     */
    public function emptyTables(?array $tables): array
    {
        $skipped = [];
        foreach ($tables ?? $this->listTables() as $table) {
            if (!$this->emptyTable($table)) {
                $skipped[] = $table;
            }
        }

        return $skipped;
    }

    /** @return list<string> */
    private function listTables(): array
    {
        $names = [];
        $input = [];
        do {
            $page = $this->client->call('ListTables', $input);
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
    private function emptyTable(string $table): bool
    {
        $keys = $this->keyNames($table);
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
            $page = $this->client->callOnTable('Scan', $scan, $table);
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
                if (!$this->deleteBatch($table, $batch)) {
                    return false;
                }
            }
            $last = $page['LastEvaluatedKey'] ?? null;
            // An object for the same reason: the answer was decoded into
            // arrays, and a key named "0" would go back as a JSON list.
            $scan['ExclusiveStartKey'] = is_array($last) ? (object) $last : $last;
        } while (is_array($last) && $last !== []);

        return true;
    }

    /**
     * The table's key attributes, hash key first, once it's ACTIVE; null if
     * it doesn't exist or is being deleted.
     *
     * @return list<string>|null
     */
    private function keyNames(string $table): ?array
    {
        $deadline = microtime(true) + $this->creatingWait;
        while (true) {
            $described = $this->client->callOnTable('DescribeTable', ['TableName' => $table], $table);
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
                    . DynamoClient::seconds($this->creatingWait) . '. Wait for it to be ACTIVE and try again.',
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
    private function deleteBatch(string $table, array $requests): bool
    {
        for ($attempt = 1; ; $attempt++) {
            $result = $this->client->callOnTable('BatchWriteItem', ['RequestItems' => [$table => $requests]], $table);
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
            $requests = [];
            foreach ($left as $request) {
                // Decoded into arrays, so each key goes back as an object,
                // as it did the first time.
                $key = $request['DeleteRequest']['Key'] ?? null;
                $requests[] = is_array($key) ? ['DeleteRequest' => ['Key' => (object) $key]] : $request;
            }
            // 10, 20, 40 and 80 ms, then 100 ms each time: under a second in all.
            usleep(min(100_000, 10_000 * 2 ** ($attempt - 1)));
        }
    }
}
