<?php

declare(strict_types=1);

namespace Dynoxide\PHPUnit;

use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\MarkedIncompleteSubscriber as PhpunitMarkedIncompleteSubscriber;

/**
 * Empties the tables after a test whose setUp() called markTestIncomplete(),
 * which PHPUnit doesn't follow with Test\Finished.
 *
 * @internal
 */
final class MarkedIncompleteSubscriber implements PhpunitMarkedIncompleteSubscriber
{
    public function __construct(private readonly Session $session)
    {
    }

    public function notify(MarkedIncomplete $event): void
    {
        $this->session->endedUnprepared($event->test()->id());
    }
}
