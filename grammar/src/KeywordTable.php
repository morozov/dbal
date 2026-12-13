<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar;

use function ctype_digit;
use function ctype_xdigit;
use function explode;
use function hexdec;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtok;
use function substr;

use const PREG_SET_ORDER;

/**
 * Reads the keyword table from SQLite's tool/mkkeywordhash.c.
 */
final class KeywordTable
{
    private const TABLE_START = 'static Keyword aKeywordTable[] = {';

    /**
     * Returns the name of the terminal of each keyword in a build that defines no macros, keyed by the keyword.
     *
     * @return array<string, string>
     *
     * @throws GrammarException
     */
    public static function read(string $source, string $tokenPrefix): array
    {
        $start = strpos($source, self::TABLE_START);

        if ($start === false) {
            throw new GrammarException('The keyword table is not found.');
        }

        $end = strpos($source, '};', $start);

        if ($end === false) {
            throw new GrammarException('The keyword table is not terminated.');
        }

        $masks = self::readMasks(substr($source, 0, $start));

        preg_match_all(
            '/\{\s*"(\w+)",\s*"(\w+)",\s*([\w|]+),\s*\d+\s*}/',
            substr($source, $start, $end - $start),
            $entries,
            PREG_SET_ORDER,
        );

        $keywords = [];

        foreach ($entries as [, $keyword, $token, $maskExpression]) {
            if (! str_starts_with($token, $tokenPrefix)) {
                throw new GrammarException(sprintf('The token "%s" lacks the prefix "%s".', $token, $tokenPrefix));
            }

            $mask = 0;

            foreach (explode('|', $maskExpression) as $name) {
                if (! isset($masks[$name])) {
                    throw new GrammarException(sprintf('The keyword mask "%s" is not defined.', $name));
                }

                $mask |= $masks[$name];
            }

            if ($mask === 0) {
                continue;
            }

            $keywords[$keyword] = substr($token, strlen($tokenPrefix));
        }

        return $keywords;
    }

    /**
     * Evaluates the preprocessor directives that define the keyword masks.
     *
     * @return array<string, int>
     *
     * @throws GrammarException
     */
    private static function readMasks(string $source): array
    {
        $evaluator = new ConditionEvaluator();
        $source    = preg_replace('/\\\\\n/', ' ', $source);
        $masks     = [];

        $blocks = new ConditionalBlocks();

        foreach (explode("\n", (string) $source) as $line) {
            if (preg_match('/^#\s*(if|ifdef|ifndef|else|endif|define)\b\s*(.*)$/', $line, $matches) !== 1) {
                continue;
            }

            [, $directive, $argument] = $matches;

            switch ($directive) {
                case 'if':
                case 'ifdef':
                case 'ifndef':
                    $blocks->open(match ($directive) {
                        'if' => $evaluator->evaluate($argument),
                        'ifdef' => $evaluator->evaluate(sprintf('defined(%s)', $argument)),
                        'ifndef' => ! $evaluator->evaluate(sprintf('defined(%s)', $argument)),
                    });
                    break;

                case 'else':
                    if (! $blocks->switchToElse()) {
                        throw new GrammarException('Unmatched #else.');
                    }

                    break;

                case 'endif':
                    if (! $blocks->close()) {
                        throw new GrammarException('Unmatched #endif.');
                    }

                    break;

                case 'define':
                    if (! $blocks->isIncluded()) {
                        break;
                    }

                    $name  = strtok($argument, " \t");
                    $value = strtok(" \t");

                    if ($name === false || $value === false || strtok(" \t") !== false) {
                        break;
                    }

                    if (ctype_digit($value)) {
                        $masks[$name] = (int) $value;
                    } elseif (str_starts_with($value, '0x') && ctype_xdigit(substr($value, 2))) {
                        $masks[$name] = (int) hexdec(substr($value, 2));
                    }

                    break;
            }
        }

        if ($blocks->isOpen()) {
            throw new GrammarException('Unterminated conditional directive.');
        }

        return $masks;
    }
}
