<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

/**
 * The type of an action of a state while the tables are built. Actions on one symbol sort in the order of the cases.
 */
enum StateActionType: int
{
    case SHIFT                  = 0;
    case REDUCE                 = 1;
    case ERROR                  = 2;
    case SHIFT_SHIFT_CONFLICT   = 3;
    case SHIFT_REDUCE_CONFLICT  = 4;
    case REDUCE_REDUCE_CONFLICT = 5;
    case SHIFT_DISCARDED        = 6;
    case REDUCE_DISCARDED       = 7;
}
