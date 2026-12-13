<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar;

use RuntimeException;

/**
 * Reports a grammar or a source file that the grammar tools cannot process.
 */
final class GrammarException extends RuntimeException
{
}
