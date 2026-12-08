<?php

declare(strict_types=1);

namespace Dynoxide\PHPUnit;

use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber as PhpunitPreparedSubscriber;

/**
 * Tells the session which test is prepared, so an error, skip or incomplete
 * before that point can be told apart from one in the test itself.
 *
 * @internal
 */
final class PreparedSubscriber implements PhpunitPreparedSubscriber
{
    public function __construct(private readonly Session $session)
    {
    }

    public function notify(Prepared $event): void
    {
        $this->session->prepared($event->test()->id());
    }
}
