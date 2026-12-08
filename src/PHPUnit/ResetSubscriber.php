<?php

declare(strict_types=1);

namespace Dynoxide\PHPUnit;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

/**
 * Empties the tables after each test, when the extension's reset parameter
 * is on. PHPUnit sends Test\Finished for a test that passed, failed or
 * errored, and for one run in a separate process, but not for one that ended
 * before it was prepared: one whose setUp() threw anything other than a
 * failed assertion, or called markTestSkipped() or markTestIncomplete().
 * ErroredSubscriber, SkippedSubscriber and MarkedIncompleteSubscriber cover
 * those cases.
 *
 * @internal
 */
final class ResetSubscriber implements FinishedSubscriber
{
    public function __construct(private readonly Session $session)
    {
    }

    public function notify(Finished $event): void
    {
        $this->session->reset();
    }
}
