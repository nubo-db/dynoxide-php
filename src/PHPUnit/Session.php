<?php

declare(strict_types=1);

namespace Dynoxide\PHPUnit;

use Dynoxide\AwsEnvironment;
use Dynoxide\Exception\StartException;
use Dynoxide\Exception\TableResetException;
use Dynoxide\Exception\TableResetTimeoutException;
use Dynoxide\Server;

/**
 * The server for one PHPUnit process. ParaTest workers announce the start of
 * execution once per test file, so the start is attempted on the first
 * announcement only, whether it works or not: retrying would wait out the
 * timeout again for every file.
 *
 * @internal
 */
final class Session
{
    private const NOWHERE = 'http://127.0.0.1:1';

    private bool $attempted = false;

    private ?Server $server = null;

    private ?StartException $failure = null;

    /** Set once a reset has found the server dead or hung, after which resets are skipped. */
    private bool $resetGivenUp = false;

    /** The ID of the test PHPUnit last prepared. */
    private ?string $prepared = null;

    /** @var \Closure(Server): mixed */
    private readonly \Closure $empty;

    /**
     * @param \Closure(): Server $start
     * @param bool $reset empty every table on the server once it's up and after each test
     * @param (\Closure(Server): mixed)|null $empty what empties the server's tables, Server::emptyTables()
     *        unless a test says otherwise
     */
    public function __construct(private readonly \Closure $start, private readonly bool $reset = false, ?\Closure $empty = null)
    {
        $this->empty = $empty ?? static fn (Server $server): array => $server->emptyTables(null);
    }

    /**
     * Starts the server and exports its environment. If it can't start, the
     * tests still run, so the environment is pointed at port 1 on loopback.
     * Nothing listens there by default, and every server asks for port 0,
     * which the system never answers with port 1, so any DynamoDB call stays
     * away from AWS and from another worker's server. The failure is thrown
     * for PHPUnit to report.
     *
     * With reset on, the tables are emptied straight after, so items a
     * database file kept from an earlier run are gone before the first test.
     * It happens here rather than on every announcement of the start, so
     * once per process.
     */
    public function start(): void
    {
        if ($this->attempted) {
            return;
        }
        $this->attempted = true;

        try {
            $this->server = ($this->start)();
        } catch (\Throwable $e) {
            AwsEnvironment::export(self::NOWHERE);
            throw $this->failure = new StartException(
                "Dynoxide didn't start, so this run's DynamoDB calls go to " . self::NOWHERE . ', where nothing is listening. '
                . $e->getMessage(),
                0,
                $e,
            );
        }
        $this->server->exportEnv();
        $this->reset('when the run started');
    }

    /**
     * Empties every table on the server, when reset is on. Does nothing when
     * it's off, before the start, after the stop, and when the start failed,
     * since that failure has been reported already and a warning per test
     * would bury it.
     *
     * A server that has died or stopped answering fails the reset once, and
     * later resets in this process are skipped, so a hung server costs one
     * timeout rather than one per test. Any other failure is thrown every
     * time, as the next reset may well work.
     *
     * @param string $when completes "Dynoxide couldn't empty its tables ..." in the message
     * @throws TableResetException for PHPUnit to report as a warning
     */
    public function reset(string $when = 'after a test'): void
    {
        if (!$this->reset || $this->server === null || $this->resetGivenUp) {
            return;
        }

        try {
            ($this->empty)($this->server);
        } catch (TableResetException $e) {
            if ($e instanceof TableResetTimeoutException || !$this->server->isRunning()) {
                $this->resetGivenUp = true;
                throw new TableResetException(
                    "Dynoxide couldn't empty its tables {$when}, so later tests may see items earlier ones wrote, "
                    . "and this process won't try again. {$e->getMessage()}",
                    0,
                    $e,
                );
            }
            throw new TableResetException(
                "Dynoxide couldn't empty its tables {$when}, so the next test may see items this one wrote. {$e->getMessage()}",
                0,
                $e,
            );
        }
    }

    /** Remembers the test PHPUnit has just prepared, its setUp() having run. */
    public function prepared(string $test): void
    {
        $this->prepared = $test;
    }

    /**
     * Resets after a test that ended before it was prepared: one whose
     * setUp() threw something other than a failed assertion, or called
     * markTestSkipped() or markTestIncomplete(). PHPUnit sends no
     * Test\Finished for it, so without this what setUp() wrote would stay
     * for the next test. A test that ends this way once prepared is reset
     * when it finishes, so it isn't reset twice.
     */
    public function endedUnprepared(string $test): void
    {
        if ($this->prepared !== $test) {
            $this->reset('after a test that ended in its set-up');
        }
    }

    /**
     * The running server, or null before the start and after the stop.
     *
     * @throws StartException the failure, if the start failed
     */
    public function server(): ?Server
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->server;
    }

    public function stop(): void
    {
        $this->server?->stop();
        $this->server = null;
    }
}
