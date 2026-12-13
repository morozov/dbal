<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

/**
 * The type of a token of a grammar file. The value names the type in error messages.
 */
enum TokenType: string
{
    case DIRECTIVE   = 'directive';
    case NAME        = 'name';
    case CODE        = 'code block';
    case PUNCTUATION = 'punctuation mark';
}
