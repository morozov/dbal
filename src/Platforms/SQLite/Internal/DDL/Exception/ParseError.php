<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception;

use Doctrine\DBAL\Platforms\Exception\PlatformException;
use LogicException;

use function preg_replace;
use function rtrim;
use function sprintf;
use function str_repeat;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function substr_count;

/**
 * SQLite DDL that the parser can't parse. SQLite has accepted the DDL it introspects, so this is a defect in the
 * parser.
 *
 * @internal
 */
final class ParseError extends LogicException implements PlatformException
{
    /**
     * @param string $token       The text of the unexpected token, empty at the end of input.
     * @param string $expectation The expected terminals as a phrase.
     */
    public static function unexpectedToken(string $sql, int $offset, string $token, string $expectation): self
    {
        if ($token === '') {
            $found = 'the end of input';
        } else {
            $found = sprintf('"%s"', $token);
        }

        return self::create($sql, $offset, sprintf('Expected %s, found %s.', $expectation, $found));
    }

    public static function unrecognizedToken(string $sql, int $offset, string $token): self
    {
        return self::create($sql, $offset, sprintf('Unrecognized token "%s".', $token));
    }

    private static function create(string $sql, int $offset, string $reason): self
    {
        $lineStart = strrpos(substr($sql, 0, $offset), "\n");

        if ($lineStart === false) {
            $lineStart = 0;
        } else {
            $lineStart++;
        }

        $lineEnd = strpos($sql, "\n", $offset);

        if ($lineEnd === false) {
            $lineEnd = strlen($sql);
        }

        $line   = substr_count($sql, "\n", 0, $offset) + 1;
        $column = $offset - $lineStart + 1;

        $text   = rtrim(substr($sql, $lineStart, $lineEnd - $lineStart), "\r");
        $indent = (string) preg_replace('/[^\t]/', ' ', substr($text, 0, $column - 1));
        $gutter = str_repeat(' ', strlen((string) $line));

        $message = sprintf(
            "Unable to parse SQL at line %d, column %d:\n\n%s\n  %s | %s^\n\n%s",
            $line,
            $column,
            sprintf('  %d | %s', $line, $text),
            $gutter,
            $indent,
            $reason,
        );

        return new self($message);
    }
}
