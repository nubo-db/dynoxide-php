<?php

declare(strict_types=1);

namespace Dynoxide\PHPUnit;

use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber as PhpunitErroredSubscriber;

/**
 * Empties the tables after a test whose setUp() errored, which PHPUnit
 * doesn't follow with Test\Finished.
 *
 * @internal
 */
final class ErroredSubscriber implements PhpunitErroredSubscriber
{
    public function __construct(private readonly Session $session)
    {
    }

    public function notify(Errored $event): void
    {
        $this->session->endedUnprepared($event->test()->id());
    }
}
