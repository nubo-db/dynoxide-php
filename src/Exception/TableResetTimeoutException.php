<?php

declare(strict_types=1);

namespace Dynoxide\Exception;

/**
 * A call made while emptying tables that the server didn't answer in time.
 * The PHPUnit extension stops resetting after one of these, since a server
 * that has hung would make every later reset wait out the timeout again.
 *
 * @internal Catch TableResetException instead.
 */
final class TableResetTimeoutException extends TableResetException
{
}
