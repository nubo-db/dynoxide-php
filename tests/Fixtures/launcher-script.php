<?php

// Starts a fake server in a process of its own, for what a test can't do from
// inside PHPUnit. Usage: launcher-script.php <mode> <marker file>
//   exit-without-stop  print the output directory, then exit without stopping
//   shutdown-exit      the same, with a 1.6.x-style server, after an earlier
//                      shutdown function calls exit() as PHPUnit's does after
//                      a test calls exit(); prints the directory and the port
//   fork               start on a snapshot, then fork; the child calls stop()
//                      and exits normally; then report whether the server is
//                      still running and its copy of the snapshot still there
//   fatal              like shutdown-exit, then dies of a fatal error (a
//                      function declared twice), so neither shutdown functions nor destructors
//                      stop the server; prints the directory and the port first
//   fatal-wrapped      the same, with the server behind a wrapper that runs it
//                      as a child
// LAUNCHER_TEMP_ROOT, when set, is where the output directory goes.

declare(strict_types=1);

use Dynoxide\Options;
use Dynoxide\Tests\Support\FakeServer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $mode, $marker] = $argv;
$fatal = $mode === 'fatal' || $mode === 'fatal-wrapped';
if ($mode === 'shutdown-exit' || $fatal) {
    register_shutdown_function(static function (): void {
        exit(2);
    });
}
$legacy = $mode === 'shutdown-exit' || $fatal;
$launcher = FakeServer::launcher(
    ['FAKE_MODE' => $legacy ? 'legacy' : 'ready', 'FAKE_MARKER' => $marker],
    tempRoot: getenv('LAUNCHER_TEMP_ROOT') ?: null,
);
$binary = $mode === 'fatal-wrapped'
    ? FakeServer::binary(false, dirname(__DIR__) . '/Fixtures/forking-wrapper.php')
    : FakeServer::binary(!$legacy);
$snapshot = null;
if ($mode === 'fork') {
    $snapshot = $marker . '.seed';
    file_put_contents($snapshot, 'the seed');
}
$server = $launcher->start($binary, new Options(snapshot: $snapshot, log: static function (): void {
}));
$dir = (function (): string {
    return $this->process->outputDir;
})->call($server);

if ($mode === 'exit-without-stop') {
    echo $dir, "\n";
    exit(0);
}

if ($mode === 'shutdown-exit') {
    echo $dir, "\n", $server->port, "\n";
    exit(0);
}

if ($fatal) {
    echo $dir, "\n", $server->port, "\n";
    // A fatal error that doesn't depend on the allocator, as running out of
    // memory does: it goes through the same path, so no destructors run.
    eval('function dynoxide_twice() {} function dynoxide_twice() {}');
}

if ($mode === 'fork') {
    $child = pcntl_fork();
    if ($child === 0) {
        // stop() does nothing here, and the exit runs the shutdown function
        // and destructors as any normal exit would.
        echo json_encode(['child' => [$server->isRunning(), $server->stop()]]), "\n";
        exit(0);
    }
    pcntl_waitpid($child, $status);
    usleep(300_000);
    // Without the guard the child can't signal the server, but it would
    // close its stdin copy and delete the server's output directory, and the
    // snapshot copy the server runs on with it.
    $kept = is_dir($dir) && is_file($dir . DIRECTORY_SEPARATOR . 'snapshot.db');
    echo $server->isRunning() && !is_file($marker) && $kept ? "still running\n" : "stopped\n";
    $server->stop();
    exit(0);
}

fwrite(STDERR, "unknown mode {$mode}\n");
exit(64);
