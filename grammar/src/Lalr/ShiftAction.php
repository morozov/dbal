<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

final readonly class ShiftAction implements Action
{
    public function __construct(public int $state)
    {
    }
}
