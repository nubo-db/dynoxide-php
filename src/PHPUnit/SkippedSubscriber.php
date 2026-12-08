<?php

declare(strict_types=1);

namespace Dynoxide\PHPUnit;

use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber as PhpunitSkippedSubscriber;

/**
 * Empties the tables after a test whose setUp() called markTestSkipped(),
 * which PHPUnit doesn't follow with Test\Finished.
 *
 * @internal
 */
final class SkippedSubscriber implements PhpunitSkippedSubscriber
{
    public function __construct(private readonly Session $session)
    {
    }

    public function notify(Skipped $event): void
    {
        $this->session->endedUnprepared($event->test()->id());
    }
}
