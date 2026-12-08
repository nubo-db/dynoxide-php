<?php

declare(strict_types=1);

/*
 * Times Server::emptyTables() against the two other ways to reset a table
 * over the DynamoDB API: deleting and creating it again, and deleting it and
 * restoring it from a backup taken while it was empty. Not run in CI.
 *
 *     php scripts/bench-empty-tables.php [--binary=/path/to/dynoxide] [--db-path]
 *
 * --db-path runs each server on a database file instead of in memory.
 */

use Dynoxide\Dynoxide;
use Dynoxide\Options;
use Dynoxide\Server;
use Dynoxide\Tests\Support\Dynamo;

require dirname(__DIR__) . '/vendor/autoload.php';

$args = getopt('', ['binary:', 'db-path']);
$binary = is_string($args['binary'] ?? null) ? $args['binary'] : null;
$onDisk = isset($args['db-path']);
$repeats = 5;

$tmp = sys_get_temp_dir() . '/dynoxide-bench-' . bin2hex(random_bytes(4));
mkdir($tmp);
$serial = 0;

/** A server with the options this run uses. */
$start = static function () use ($binary, $onDisk, $tmp, &$serial): Server {
    $serial++;

    return Dynoxide::start(new Options(
        binary: $binary,
        dbPath: $onDisk ? "{$tmp}/bench-" . getmypid() . "-{$serial}.db" : null,
        log: static function (string $line): void {
        },
    ));
};

/** @return array<string, mixed> */
$call = static function (Server $server, string $operation, array $body = []): array {
    [$status, $response] = Dynamo::call($server->endpoint, $operation, $body, 30.0);
    if ($status !== 200) {
        throw new RuntimeException("{$operation} answered {$status}: " . json_encode($response));
    }

    return $response;
};

$definition = static fn (string $name): array => [
    'TableName' => $name,
    'BillingMode' => 'PAY_PER_REQUEST',
    'AttributeDefinitions' => [
        ['AttributeName' => 'pk', 'AttributeType' => 'S'],
        ['AttributeName' => 'sk', 'AttributeType' => 'S'],
        ['AttributeName' => 'gpk', 'AttributeType' => 'S'],
    ],
    'KeySchema' => [
        ['AttributeName' => 'pk', 'KeyType' => 'HASH'],
        ['AttributeName' => 'sk', 'KeyType' => 'RANGE'],
    ],
    'GlobalSecondaryIndexes' => [[
        'IndexName' => 'by-gpk',
        'KeySchema' => [['AttributeName' => 'gpk', 'KeyType' => 'HASH']],
        'Projection' => ['ProjectionType' => 'ALL'],
    ]],
];

$fill = static function (Server $server, string $table, int $items) use ($call): void {
    for ($i = 0; $i < $items; $i += 25) {
        $requests = [];
        for ($j = $i; $j < min($items, $i + 25); $j++) {
            $requests[] = ['PutRequest' => ['Item' => [
                'pk' => ['S' => 'p' . intdiv($j, 10)],
                'sk' => ['S' => "s{$j}"],
                'gpk' => ['S' => 'g' . ($j % 7)],
                'body' => ['S' => str_repeat('x', 200)],
            ]]];
        }
        $call($server, 'BatchWriteItem', ['RequestItems' => [$table => $requests]]);
    }
};

$waitActive = static function (Server $server, string $table) use ($call): void {
    while (($call($server, 'DescribeTable', ['TableName' => $table])['Table']['TableStatus'] ?? null) !== 'ACTIVE') {
        usleep(1_000);
    }
};

$waitGone = static function (Server $server, string $table) use ($call): void {
    while (true) {
        [$status] = Dynamo::call($server->endpoint, 'DescribeTable', ['TableName' => $table], 30.0);
        if ($status !== 200) {
            return;
        }
        usleep(1_000);
    }
};

/** Median milliseconds of $repeats runs of $reset, each after $prepare. */
$time = static function (callable $prepare, callable $reset) use ($repeats): float {
    $samples = [];
    for ($i = 0; $i < $repeats; $i++) {
        $prepare();
        $t = hrtime(true);
        $reset();
        $samples[] = (hrtime(true) - $t) / 1e6;
    }
    sort($samples);

    return $samples[intdiv($repeats, 2)];
};

$version = trim((string) shell_exec(escapeshellarg($binary ?? trim((string) shell_exec('php ' . escapeshellarg(dirname(__DIR__) . '/bin/dynoxide') . ' install 2>/dev/null'))) . ' --version'));
printf("# %s, PHP %s, %s, %s, median of %d\n\n", $version, PHP_VERSION, php_uname('s') . ' ' . php_uname('m'), $onDisk ? 'database file' : 'in memory', $repeats);

// 1. One table with a sort key and a GSI, by item count.
echo "| Items in one table | emptyTables() | Delete + create | Delete + restore |\n|---:|---:|---:|---:|\n";
foreach ([0, 10, 100, 1000, 10000] as $items) {
    $server = $start();
    $call($server, 'CreateTable', $definition('bench'));
    $backup = $call($server, 'CreateBackup', ['TableName' => 'bench', 'BackupName' => 'empty'])['BackupDetails']['BackupArn'];

    $empty = $time(fn () => $fill($server, 'bench', $items), fn () => $server->emptyTables(['bench']));
    $recreate = $time(fn () => $fill($server, 'bench', $items), function () use ($server, $call, $definition, $waitGone, $waitActive): void {
        $call($server, 'DeleteTable', ['TableName' => 'bench']);
        $waitGone($server, 'bench');
        $call($server, 'CreateTable', $definition('bench'));
        $waitActive($server, 'bench');
    });
    $restore = $time(fn () => $fill($server, 'bench', $items), function () use ($server, $call, $backup, $waitGone, $waitActive): void {
        $call($server, 'DeleteTable', ['TableName' => 'bench']);
        $waitGone($server, 'bench');
        $call($server, 'RestoreTableFromBackup', ['TargetTableName' => 'bench', 'BackupArn' => $backup]);
        $waitActive($server, 'bench');
    });
    printf("| %s | %.1f ms | %.1f ms | %.1f ms |\n", number_format($items), $empty, $recreate, $restore);
    $server->stop();
}

// 2. Per-test overhead by table count: what reset="true" costs after every test.
echo "\n| Tables, items in each | emptyTables(null) |\n|---|---:|\n";
foreach ([[1, 0], [5, 0], [20, 0], [5, 20]] as [$tables, $items]) {
    $server = $start();
    for ($t = 0; $t < $tables; $t++) {
        $call($server, 'CreateTable', $definition("bench{$t}"));
    }
    $ms = $time(function () use ($server, $fill, $tables, $items): void {
        for ($t = 0; $t < $tables; $t++) {
            $fill($server, "bench{$t}", $items);
        }
    }, fn () => $server->emptyTables());
    printf("| %d, %d | %.1f ms |\n", $tables, $items, $ms);
    $server->stop();
}

// 3. The same, with four servers resetting at once, as ParaTest workers would.
if (function_exists('pcntl_fork')) {
    echo "\n| Four servers at once: tables, items in each | emptyTables(null), slowest worker |\n|---|---:|\n";
    foreach ([[5, 0], [5, 20]] as [$tables, $items]) {
        $results = [];
        $pids = [];
        for ($w = 0; $w < 4; $w++) {
            $out = "{$tmp}/worker-{$w}";
            $pid = pcntl_fork();
            if ($pid === 0) {
                $server = $start();
                for ($t = 0; $t < $tables; $t++) {
                    $call($server, 'CreateTable', $definition("bench{$t}"));
                }
                $ms = $time(function () use ($server, $fill, $tables, $items): void {
                    for ($t = 0; $t < $tables; $t++) {
                        $fill($server, "bench{$t}", $items);
                    }
                }, fn () => $server->emptyTables());
                file_put_contents($out, (string) $ms);
                $server->stop();
                exit(0);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        for ($w = 0; $w < 4; $w++) {
            $results[] = (float) file_get_contents("{$tmp}/worker-{$w}");
        }
        printf("| %d, %d | %.1f ms |\n", $tables, $items, max($results));
    }
}

array_map('unlink', glob("{$tmp}/*") ?: []);
rmdir($tmp);
