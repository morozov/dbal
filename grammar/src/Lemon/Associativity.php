<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

enum Associativity: string
{
    case LEFT            = 'left';
    case RIGHT           = 'right';
    case NON_ASSOCIATIVE = 'nonassoc';
}
