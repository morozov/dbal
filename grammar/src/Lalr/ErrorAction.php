<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

/** An error that a non-associative precedence level causes. No fallback, wildcard or default overrides it. */
final readonly class ErrorAction implements Action
{
}
