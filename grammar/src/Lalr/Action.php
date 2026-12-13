<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

/**
 * An explicit action of a state on a terminal.
 *
 * @phpstan-sealed ShiftAction|ReduceAction|ErrorAction
 */
interface Action
{
}
