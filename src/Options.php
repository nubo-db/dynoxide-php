<?php

declare(strict_types=1);

namespace Dynoxide;

use Dynoxide\Exception\DynoxideException;

/**
 * How to start a server. Every option is optional.
 */
final class Options
{
    /**
     * @param string|null $binary a Dynoxide binary to use instead of the one this package downloads.
     *        It isn't checksum-verified; its version is checked by running it with --version.
     * @param bool $binaryFromPath use the dynoxide found on PATH instead
     * @param string|null $dbPath a database file that survives a restart. Give each server its own.
     * @param string|null $schema a schema file whose tables exist before the server is ready
     * @param float $startTimeout seconds to wait for the server to be ready. Once it says it's upgrading
     *        its database, it's waited for however long that takes. Raise it if another process may
     *        hold the dbPath file, since the open waits up to 30 seconds for it, and that wait counts.
     * @param (\Closure(string): void)|null $log receives the line logged once per start, saying
     *        which binary ran and where it's listening, and any warnings. Defaults to stderr.
     * @param int $port the port to listen on. 0, the default, has the operating system pick a free
     *        one, which is what a test suite wants. A fixed port suits a dev setup where something
     *        needs the endpoint in advance, and needs Dynoxide 1.7.0 or later.
     * @param bool $strictTiming have tables and indexes pass through DynamoDB's CREATING, UPDATING
     *        and DELETING states, each ending once the table has been described, as an SDK waiter
     *        does. Needs Dynoxide 1.9.0 or later. Off, a new table is ready at once. The server also
     *        turns it on when DYNOXIDE_STRICT_TIMING is set in the environment, which false doesn't
     *        override.
     * @param string|null $snapshot a seed database file to start from. Each start copies it, and any
     *        -wal file beside it, into the server's own temporary directory and runs on the copy, so
     *        the seed is never written and parallel workers each get their own. The copy goes when
     *        the server stops. A seed written by an older Dynoxide is upgraded on every start, since
     *        only the copy is upgraded; start a server on the seed once as dbPath to upgrade it for
     *        good. Don't use a seed another server or an import has open, because the copy may catch
     *        it halfway through a write. On Windows the next start doesn't clear up after a run that
     *        died of a fatal error, so that run's copy stays in a dynoxide-* directory in the system
     *        temporary directory until it's deleted by hand. Can't be used with dbPath. A schema can
     *        be, and adds only the tables the seed doesn't have.
     */
    public function __construct(
        public readonly ?string $binary = null,
        public readonly bool $binaryFromPath = false,
        public readonly ?string $dbPath = null,
        public readonly ?string $schema = null,
        public readonly float $startTimeout = 10.0,
        public readonly ?\Closure $log = null,
        public readonly int $port = 0,
        public readonly bool $strictTiming = false,
        public readonly ?string $snapshot = null,
    ) {
        if (!is_finite($startTimeout) || $startTimeout <= 0) {
            throw new DynoxideException('startTimeout must be more than 0 seconds, not ' . var_export($startTimeout, true) . '.');
        }
        if ($port < 0 || $port > 65535) {
            throw new DynoxideException("port must be from 0 to 65535, not {$port}.");
        }
        if ($snapshot !== null && $dbPath !== null) {
            throw new DynoxideException(
                'snapshot and dbPath can\'t be used together: dbPath runs the server on that file and keeps '
                . 'what it writes, while snapshot runs it on a copy that is thrown away. Set one of them.',
            );
        }
    }

    /**
     * Options from an array with the constructor's parameter names as keys,
     * such as ['dbPath' => '/tmp/test.db'].
     *
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        $known = ['binary', 'binaryFromPath', 'dbPath', 'schema', 'startTimeout', 'log', 'port', 'strictTiming', 'snapshot'];
        $unknown = array_diff(array_keys($options), $known);
        if ($unknown !== []) {
            throw new DynoxideException(
                'Unknown Dynoxide option ' . implode(', ', $unknown) . '. The options are ' . implode(', ', $known) . '.',
            );
        }
        try {
            return new self(...$options);
        } catch (\TypeError $e) {
            throw new DynoxideException('A Dynoxide option has the wrong type: ' . $e->getMessage(), 0, $e);
        }
    }

    /** Where the start line and warnings go. */
    public function logger(): \Closure
    {
        return $this->log ?? static function (string $line): void {
            fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), $line . PHP_EOL);
        };
    }
}
