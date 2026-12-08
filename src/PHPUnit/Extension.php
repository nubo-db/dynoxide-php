<?php

declare(strict_types=1);

namespace Dynoxide\PHPUnit;

use Dynoxide\Dynoxide;
use Dynoxide\Exception\DynoxideException;
use Dynoxide\Exception\StartException;
use Dynoxide\Options;
use Dynoxide\Parallel;
use Dynoxide\Server;
use PHPUnit\Event\EventFacadeIsSealedException;
use PHPUnit\Runner\Extension\Extension as PhpunitExtension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Starts a Dynoxide server before the tests run, exports its environment for
 * AWS SDKs to find, and stops it afterwards. In phpunit.xml:
 *
 *     <extensions>
 *         <bootstrap class="Dynoxide\PHPUnit\Extension">
 *             <parameter name="db-path" value="var/dynoxide.db"/>
 *         </bootstrap>
 *     </extensions>
 *
 * Parameters, all optional, with paths relative to the configuration file:
 *
 * - binary: a Dynoxide binary to run instead of the one this package downloads.
 * - binary-from-path: true to run the dynoxide found on PATH.
 * - db-path: a database file that keeps its tables between runs.
 * - schema: a schema file whose tables exist before the tests start.
 * - snapshot: a seed database to start from. Each server runs on its own
 *   copy, so the seed is never written. Not with db-path or reset.
 * - timeout: seconds to wait for the server to start, 10 by default.
 * - reset: true to empty every table on the server when the run starts and
 *   after each test, including one whose setUp() threw or called
 *   markTestSkipped() or markTestIncomplete(). The tables themselves stay.
 * - strict-timing: true to have tables pass through CREATING, UPDATING and
 *   DELETING as in DynamoDB. False doesn't override DYNOXIDE_STRICT_TIMING
 *   in the environment, which turns it on too.
 * - log: where the start line and warnings go. stderr, the default; off to
 *   drop them; or a file to append them to, each line starting with the
 *   worker's number under ParaTest. Write a file named off as ./off.
 *
 * Under ParaTest or Pest --parallel each worker gets its own server, and
 * db-path gets the worker's TEST_TOKEN appended.
 *
 * The server starts when the tests start, so data providers and PHPUnit's
 * bootstrap file run before it exists and can't see its endpoint.
 */
final class Extension implements PhpunitExtension
{
    private const PARAMETERS = ['binary', 'binary-from-path', 'db-path', 'schema', 'snapshot', 'timeout', 'reset', 'strict-timing', 'log'];

    /**
     * This process's session. PHPUnit bootstraps an extension once per
     * process, before any test runs.
     */
    private static ?Session $session = null;

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $base = $configuration->hasConfigurationFile() ? dirname($configuration->configurationFile()) : (string) getcwd();
        $session = self::session(self::read($parameters), $base);
        try {
            $facade->registerSubscribers(
                new StartSubscriber($session),
                new PreparedSubscriber($session),
                new ResetSubscriber($session),
                new ErroredSubscriber($session),
                new SkippedSubscriber($session),
                new MarkedIncompleteSubscriber($session),
                new StopSubscriber($session),
            );
        } catch (EventFacadeIsSealedException) {
            // The ParaTest parent, which Pest --parallel also runs, loads
            // extensions after the events are sealed. It runs no tests, so it
            // needs no server; its workers each start their own.
            return;
        }
        self::$session = $session;
    }

    /**
     * The server this extension started in this process, for code that runs
     * inside the tests and wants it rather than the environment, such as a
     * framework integration that would otherwise start a second one.
     *
     * Null when the extension isn't loaded in this process (a test run in a
     * separate process doesn't load it), before the tests start, and after
     * they've finished.
     *
     * @throws StartException the failure, when the server was meant to start
     *         and couldn't. The tests' environment then points at a port where
     *         nothing listens.
     */
    public static function server(): ?Server
    {
        return self::$session?->server();
    }

    /**
     * The session the parameters describe. Parameters that can't be used are
     * reported when the tests start, like any other failure to start, so the
     * tests are still pointed away from AWS. Kept apart from bootstrap() so
     * it can be tested without PHPUnit's runner.
     *
     * @internal
     *
     * @param array<string, string> $parameters
     * @param (\Closure(string): void)|null $log as for starter()
     * @param (\Closure(Options): Server)|null $start as for starter()
     */
    public static function session(array $parameters, string $base, ?\Closure $log = null, ?\Closure $start = null): Session
    {
        try {
            [$starter, $reset] = self::configure($parameters, $base, $log, $start);
        } catch (DynoxideException $e) {
            $starter = static fn (): Server => throw $e;
            $reset = false;
        }

        return new Session($starter, $reset);
    }

    /**
     * Turns the parameters into a function that starts the server. Kept apart
     * from bootstrap() so it can be tested without PHPUnit's runner.
     *
     * @internal
     *
     * @param array<string, string> $parameters
     * @param (\Closure(string): void)|null $log where log lines go when the log parameter is unset or
     *        stderr; stderr unless a test says otherwise
     * @param (\Closure(Options): Server)|null $start what starts it, Dynoxide::start() unless a test says otherwise
     * @return \Closure(): Server
     */
    public static function starter(array $parameters, string $base, ?\Closure $log = null, ?\Closure $start = null): \Closure
    {
        return self::configure($parameters, $base, $log, $start)[0];
    }

    /**
     * Reads every parameter once, for both starter() and session(): the
     * function that starts the server, and whether reset is on.
     *
     * @param array<string, string> $parameters
     * @param (\Closure(string): void)|null $log as for starter()
     * @param (\Closure(Options): Server)|null $start as for starter()
     * @return array{\Closure(): Server, bool}
     */
    private static function configure(array $parameters, string $base, ?\Closure $log, ?\Closure $start): array
    {
        $start ??= static fn (Options $options): Server => Dynoxide::start($options);
        $path = static fn (?string $value): ?string => $value === null || $value === '' ? null : self::resolve($value, $base);
        $fromPath = self::flag($parameters['binary-from-path'] ?? 'false', 'binary-from-path');
        $strictTiming = self::flag($parameters['strict-timing'] ?? 'false', 'strict-timing');
        $reset = self::flag($parameters['reset'] ?? 'false', 'reset');
        $timeout = $parameters['timeout'] ?? '10';
        if (!is_numeric($timeout)) {
            throw new DynoxideException("The Dynoxide extension's timeout parameter must be a number of seconds, not \"{$timeout}\".");
        }
        $binary = $path($parameters['binary'] ?? null);
        $dbPath = $path($parameters['db-path'] ?? null);
        $schema = $path($parameters['schema'] ?? null);
        $snapshot = $path($parameters['snapshot'] ?? null);
        if ($snapshot !== null && $dbPath !== null) {
            throw new DynoxideException(
                "The Dynoxide extension's snapshot and db-path parameters can't be used together: db-path runs the "
                . 'server on that file and keeps what it writes, while snapshot runs it on a copy that is thrown away. '
                . 'Remove one of them.',
            );
        }
        if ($snapshot !== null && $reset) {
            throw new DynoxideException(
                "The Dynoxide extension's snapshot and reset parameters can't be used together: reset empties every "
                . "table when the run starts, which would throw away the snapshot's items. Remove one of them.",
            );
        }
        $logTo = trim($parameters['log'] ?? '');
        $logFile = match (strtolower($logTo)) {
            '', 'stderr', 'off' => null,
            default => self::resolve($logTo, $base),
        };
        if (strtolower($logTo) === 'off') {
            $log = static function (string $line): void {
            };
        }

        $starter = static function () use ($binary, $fromPath, $dbPath, $schema, $snapshot, $timeout, $strictTiming, $log, $logFile, $start): Server {
            if ($logFile !== null) {
                // Checked here rather than when the parameters are read, so a
                // run that starts no server, such as --list-tests, touches no file.
                $log = self::fileLog($logFile);
            }
            $options = new Options(
                binary: $binary,
                binaryFromPath: $fromPath,
                dbPath: $dbPath === null ? null : Parallel::workerDatabase($dbPath),
                schema: $schema,
                startTimeout: (float) $timeout,
                log: $log,
                strictTiming: $strictTiming,
                snapshot: $snapshot,
            );
            if ($options->dbPath !== $dbPath) {
                ($options->logger())('Dynoxide: parallel worker ' . getenv('TEST_TOKEN') . " uses the database {$options->dbPath}");
            }

            return $start($options);
        };

        return [$starter, $reset];
    }

    /** @return array<string, string> */
    private static function read(ParameterCollection $parameters): array
    {
        $values = [];
        foreach (self::PARAMETERS as $name) {
            if ($parameters->has($name)) {
                $values[$name] = $parameters->get($name);
            }
        }

        return $values;
    }

    private static function flag(string $value, string $name): bool
    {
        return match (strtolower(trim($value))) {
            'true', '1', 'yes', 'on' => true,
            'false', '0', 'no', 'off', '' => false,
            default => throw new DynoxideException(
                "The Dynoxide extension's {$name} parameter must be true or false, not \"{$value}\".",
            ),
        };
    }

    /**
     * Appends each line to the file, under a lock since ParaTest's workers
     * may share it, and starting with the worker's number when there is one.
     * A file that can't be opened fails the start; once it has been opened, a
     * line that can't be written is dropped, since logging must never stop
     * the server starting or the tests running.
     *
     * @return \Closure(string): void
     */
    private static function fileLog(string $file): \Closure
    {
        error_clear_last();
        $handle = @fopen($file, 'a');
        if ($handle === false) {
            throw new DynoxideException(
                "The Dynoxide extension's log parameter names {$file}, which can't be opened for writing ("
                . (error_get_last()['message'] ?? 'unknown error') . '). Check its directory exists and can be written to.',
            );
        }
        fclose($handle);
        $paratest = getenv('PARATEST');
        $token = getenv('TEST_TOKEN');
        // TEST_TOKEN alone is a common name for unrelated secrets, so it's
        // only a worker's number alongside PARATEST, as in Parallel.
        $prefix = $paratest !== false && $paratest !== '' && $token !== false && preg_match('/^\d+$/', $token) === 1
            ? "[worker {$token}] "
            : '';

        return static function (string $line) use ($file, $prefix): void {
            @file_put_contents($file, $prefix . $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        };
    }

    /** A path relative to the configuration file's directory, unless it's absolute. */
    private static function resolve(string $path, string $base): string
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\')
            || preg_match('#^[A-Za-z]:[/\\\\]#', $path) === 1;

        return $absolute ? $path : rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $path;
    }
}
