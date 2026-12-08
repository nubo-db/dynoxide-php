<?php

declare(strict_types=1);

namespace Dynoxide\Exception;

/**
 * Server::emptyTables() couldn't finish: the server has stopped, didn't
 * answer in time, or refused a call. The message names the call, the table
 * and the error Dynoxide gave.
 *
 * Not final only so the package can tell a call that timed out from other
 * failures internally; catch this class, not anything that extends it.
 */
class TableResetException extends DynoxideException
{
}
