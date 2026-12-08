<?php

declare(strict_types=1);

namespace Dynoxide\Process;

use Dynoxide\Binary\LocatedBinary;
use Dynoxide\Download\Url;
use Dynoxide\Exception\DynoxideException;
use Dynoxide\Exception\PortInUseException;
use Dynoxide\Exception\StartException;
use Dynoxide\Options;
use Dynoxide\Server;

/**
 * Starts a server and waits until it's ready.
 *
 * @internal
 */
final class Launcher
{
    private const POLL_MICROSECONDS = 25_000;

    /** The engine's exit status for a --port that is already taken (launcher contract 2). */
    private const EXIT_PORT_IN_USE = 4;

    /**
     * Turns a binary's path into the command that runs it; replaceable so
     * tests can run fake servers, which are PHP scripts, on every platform.
     *
     * @var \Closure(string): list<string>
     */
    private \Closure $command;

    /** Where each server's output directory is made; replaceable for tests. */
    private string $tempRoot;

    /** How long each step of stopping waits; shortened in tests. */
    private float $graceSeconds = 5.0;

    /**
     * @param array<array-key, string> $env the environment the server gets, less DYNOXIDE_ENCRYPTION_KEY;
     *        getenv() gives a variable whose name is a number an integer key
     */
    public function __construct(private readonly array $env, private readonly string $osFamily = PHP_OS_FAMILY)
    {
        $this->command = static fn (string $path): array => [$path];
        $this->tempRoot = sys_get_temp_dir();
    }

    public function start(LocatedBinary $binary, Options $options): Server
    {
        $log = $options->logger();
        // Without the launcher flags, readiness is a listening line and then
        // GET / answering, and a foreign server already on a fixed port would
        // pass the second check.
        if ($options->port !== 0 && !$binary->launcherFlags) {
            throw new DynoxideException(
                "A fixed port needs Dynoxide 1.7.0 or later, and {$binary->describe()} is older. "
                . 'Leave port at 0 to have the operating system pick one.',
            );
        }
        Leftovers::sweep($this->tempRoot, $this->graceSeconds, $this->osFamily === 'Windows');
        $dir = $this->outputDir();
        // Copied before the server starts, so a large seed doesn't count
        // against the start timeout.
        $dbPath = $options->snapshot === null ? $options->dbPath : self::copySnapshot($options->snapshot, $dir);
        $process = $this->spawn($binary, $options, $dir, $dbPath);
        Registry::add($process);
        // Read only while it's running: once PHP has collected an exited
        // process its ID is free, and could belong to someone else by now.
        $spawned = $process->rememberTree();
        Leftovers::record($dir, $spawned);

        // Until the Server is returned nobody else can stop it, so anything
        // that goes wrong first, the log callback included, stops it here.
        try {
            $ready = $binary->launcherFlags
                ? $this->readyLine($process, $binary, $options->startTimeout, $options->port)
                : $this->listeningLine($process, $binary, $options->startTimeout);
            Leftovers::record($dir, $process->rememberTree() + $spawned);

            $log("Dynoxide: {$binary->describe()}, listening on {$ready->endpoint}");
            if (!Url::isLoopback($ready->host)) {
                $log("Dynoxide: warning, the server bound {$ready->host}, which isn't a loopback address, "
                    . 'so other machines may be able to reach it. Dynoxide accepts any credentials.');
            }
        } catch (\Throwable $e) {
            $process->stop();
            throw $e;
        }

        return new Server($ready->endpoint, $ready->host, $ready->port, $process);
    }

    /** A new directory only this user can read, for the server's output. */
    private function outputDir(): string
    {
        $dir = rtrim($this->tempRoot, '/\\') . DIRECTORY_SEPARATOR . 'dynoxide-' . bin2hex(random_bytes(8));
        error_clear_last();
        if (!@mkdir($dir, 0700)) {
            throw new StartException(
                "Couldn't create {$dir} for the server's output: " . (error_get_last()['message'] ?? 'unknown error')
                . '. Check the system temporary directory (' . $this->tempRoot . ') is writable.',
            );
        }
        foreach (['stdout.log', 'stderr.log'] as $name) {
            $file = @fopen($dir . DIRECTORY_SEPARATOR . $name, 'xb');
            if ($file === false) {
                ServerProcess::removeDir($dir);
                throw new StartException("Couldn't create {$dir}" . DIRECTORY_SEPARATOR . "{$name} for the server's output.");
            }
            fclose($file);
        }
        Leftovers::record($dir);

        return $dir;
    }

    /**
     * Copies a seed database into the server's output directory, so the
     * server never opens the seed itself and stopping removes the copy with
     * the rest of the directory. A -wal file beside the seed holds writes not
     * yet moved into it, so it comes too. A -shm file is only an index of the
     * -wal, which SQLite rebuilds, and a stale one could mislead it, so it
     * doesn't.
     *
     * @return string the copy's path
     */
    private static function copySnapshot(string $seed, string $dir): string
    {
        $fix = 'Set snapshot to a readable database file written by Dynoxide.';
        $problem = match (true) {
            is_dir($seed) => 'is a directory, not a database file',
            !is_file($seed) => "doesn't exist",
            !is_readable($seed) => "can't be read",
            filesize($seed) === 0 => 'is empty',
            default => null,
        };
        $copy = $dir . DIRECTORY_SEPARATOR . 'snapshot.db';
        foreach ($problem === null ? [[$seed, $copy], [$seed . '-wal', $copy . '-wal']] : [] as [$from, $to]) {
            if ($from !== $seed && !is_file($from)) {
                continue;
            }
            error_clear_last();
            if (!@copy($from, $to)) {
                $problem = "couldn't be copied, because {$from} couldn't be copied to {$to}: "
                    . (error_get_last()['message'] ?? 'unknown error');
                $fix = 'Check the file can be read and that ' . dirname($dir) . ' has room for a copy.';
                break;
            }
        }
        if ($problem !== null) {
            ServerProcess::removeDir($dir);
            throw new StartException("The snapshot {$seed} {$problem}. {$fix}");
        }

        return $copy;
    }

    private function spawn(LocatedBinary $binary, Options $options, string $dir, ?string $dbPath): ServerProcess
    {
        $args = [...($this->command)($binary->path), 'serve', '--port', (string) $options->port];
        if ($binary->launcherFlags) {
            $args[] = '--ready-json';
            $args[] = '--exit-with-parent';
        }
        // One argument each, so a path starting with "-" can't be read as a flag.
        if ($dbPath !== null) {
            $args[] = '--db-path=' . $dbPath;
        }
        if ($options->schema !== null) {
            $args[] = '--schema=' . $options->schema;
        }
        if ($options->strictTiming) {
            $args[] = '--strict-timing';
        }

        // Output goes to files: a pipe nobody reads fills up and stalls the
        // server, and PHP can't read one in the background.
        error_clear_last();
        $process = @proc_open(
            $args,
            [
                0 => ['pipe', 'r'],
                1 => ['file', $dir . DIRECTORY_SEPARATOR . 'stdout.log', 'a'],
                2 => ['file', $dir . DIRECTORY_SEPARATOR . 'stderr.log', 'a'],
            ],
            $pipes,
            null,
            $this->childEnv(),
        );
        if ($process === false) {
            ServerProcess::removeDir($dir);
            throw new StartException(
                "Couldn't start {$binary->path}: " . (error_get_last()['message'] ?? 'unknown error') . '.',
            );
        }

        return new ServerProcess($process, $pipes[0], $dir, $binary->launcherFlags, $this->graceSeconds, $this->osFamily === 'Windows');
    }

    /**
     * The parent's environment without DYNOXIDE_ENCRYPTION_KEY: a test server
     * never wants encryption, and a release binary refuses to start with it set.
     *
     * Each variable goes to proc_open() as one "name=value" string. PHP keeps
     * a name like "606356171" as an integer key, and proc_open() writes a
     * variable with an integer key as its value alone, with no "name=". On
     * Windows that breaks the whole environment block, and CreateProcess
     * fails with "The parameter is incorrect". Symfony Process, which ParaTest
     * and Pest start their workers with, names the variables it makes on
     * Windows with eight random hex digits and a counter, so about one worker
     * in fifty gets a name like that. Empty values are left out, as
     * proc_open() did with the name-keyed array.
     *
     * @return list<string>
     */
    private function childEnv(): array
    {
        $env = [];
        foreach ($this->env as $name => $value) {
            $name = (string) $name;
            $drop = $this->osFamily === 'Windows'
                ? strcasecmp($name, 'DYNOXIDE_ENCRYPTION_KEY') === 0
                : $name === 'DYNOXIDE_ENCRYPTION_KEY';
            if (!$drop && $value !== '') {
                $env[] = $name . '=' . $value;
            }
        }

        return $env;
    }

    /**
     * Waits for the first stdout line of a server started with --ready-json.
     * A server that says it's upgrading its database is waited for with no
     * limit: it prints the ready line once the upgrade is done, or exits.
     */
    private function readyLine(ServerProcess $process, LocatedBinary $binary, float $timeout, int $port): ReadyLine
    {
        $stdout = $process->outputDir . DIRECTORY_SEPARATOR . 'stdout.log';
        $upgrading = new UpgradeNotice($process->outputDir . DIRECTORY_SEPARATOR . 'stderr.log');
        $deadline = microtime(true) + $timeout;
        while (true) {
            $text = (string) @file_get_contents($stdout, false, null, 0, 65536);
            $end = strpos($text, "\n");
            if ($end !== false) {
                try {
                    return ReadyLine::parse(substr($text, 0, $end));
                } catch (\UnexpectedValueException $e) {
                    throw $this->failure($process, $binary, $e->getMessage(), $e);
                }
            }
            $this->checkStillRunning($process, $binary, $port);
            if (!$upgrading->seen() && microtime(true) >= $deadline) {
                throw $this->failure($process, $binary, "didn't print its ready line within {$timeout} seconds");
            }
            usleep(self::POLL_MICROSECONDS);
        }
    }

    /**
     * For a binary older than the launcher flags: waits for the stderr line
     * "Dynoxide listening on http://<host>:<port>", then for GET / to answer 200.
     * An upgrading database stops the timeout here too, though no binary
     * this old says so.
     */
    private function listeningLine(ServerProcess $process, LocatedBinary $binary, float $timeout): ReadyLine
    {
        $stderr = $process->outputDir . DIRECTORY_SEPARATOR . 'stderr.log';
        $upgrading = new UpgradeNotice($stderr);
        $deadline = microtime(true) + $timeout;
        $ready = null;
        while (true) {
            if ($ready === null) {
                $text = (string) @file_get_contents($stderr, false, null, 0, 65536);
                // Only a whole line counts: half-written, "...:8080" could read as port 80.
                if (preg_match('#Dynoxide listening on (http://(\[[0-9a-fA-F:.]+\]|[^\s:/]+):(\d{1,5}))[ \t]*\r?\n#', $text, $m) === 1) {
                    try {
                        $ready = ReadyLine::of($m[1], trim($m[2], '[]'), (int) $m[3]);
                    } catch (\UnexpectedValueException $e) {
                        throw $this->failure($process, $binary, $e->getMessage(), $e);
                    }
                }
            }
            if ($ready !== null && self::answersGet($ready->host, $ready->port, 0.5)) {
                return $ready;
            }
            $this->checkStillRunning($process, $binary);
            if (!$upgrading->seen() && microtime(true) >= $deadline) {
                throw $this->failure(
                    $process,
                    $binary,
                    $ready === null
                        ? "didn't say it was listening within {$timeout} seconds"
                        : "didn't answer GET {$ready->endpoint}/ within {$timeout} seconds",
                );
            }
            usleep(self::POLL_MICROSECONDS);
        }
    }

    /** @param int $port the port asked for, or 0 when the operating system picks one */
    private function checkStillRunning(ServerProcess $process, LocatedBinary $binary, int $port = 0): void
    {
        $exited = $process->exited();
        if ($exited === null) {
            return;
        }
        // The status is read before the stderr tail, which can lag behind it.
        if ($port !== 0 && !$exited['signaled'] && $exited['exitcode'] === self::EXIT_PORT_IN_USE) {
            $tail = $process->stderrTail();
            throw new PortInUseException(
                $port,
                "Port {$port} is already in use, so the Dynoxide server ({$binary->describe()}) couldn't start on it."
                . ($tail === '' ? '' : " Its last stderr lines:\n{$tail}"),
            );
        }
        $how = match (true) {
            $exited['signaled'] => "was killed by signal {$exited['termsig']}",
            in_array($exited['exitcode'], [126, 127], true) => "exited with status {$exited['exitcode']}, which usually means it couldn't be executed",
            default => "exited with status {$exited['exitcode']}",
        };

        throw $this->failure($process, $binary, "{$how} before it was ready");
    }

    private function failure(ServerProcess $process, LocatedBinary $binary, string $what, ?\Throwable $previous = null): StartException
    {
        $tail = $process->stderrTail();

        return new StartException(
            "The Dynoxide server ({$binary->describe()}) {$what}."
            . ($tail === '' ? ' It wrote nothing to stderr.' : " Its last stderr lines:\n{$tail}"),
            0,
            $previous,
        );
    }

    /** Whether GET / on the server answers 200, within $timeout seconds. */
    private static function answersGet(string $host, int $port, float $timeout): bool
    {
        $address = str_contains($host, ':') ? "[{$host}]" : $host;
        $socket = @stream_socket_client("tcp://{$address}:{$port}", $errno, $errstr, $timeout);
        if ($socket === false) {
            return false;
        }
        stream_set_timeout($socket, (int) $timeout, (int) (fmod($timeout, 1.0) * 1e6));
        @fwrite($socket, "GET / HTTP/1.1\r\nHost: {$address}:{$port}\r\nConnection: close\r\n\r\n");
        $status = @fgets($socket, 256);
        fclose($socket);

        return is_string($status) && preg_match('#^HTTP/1\.[01] 200\b#', $status) === 1;
    }
}
