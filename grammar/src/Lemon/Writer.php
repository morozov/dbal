<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

use function array_map;
use function count;
use function implode;
use function sprintf;
use function strlen;

/**
 * Writes a grammar in the syntax of the Lemon parser generator, without actions.
 */
final class Writer
{
    private const LINE_LENGTH = 100;

    /** @param list<string> $header Lines of the leading comment. */
    public function write(Grammar $grammar, array $header): string
    {
        $lines = array_map(static fn (string $line): string => '// ' . $line, $header);

        $lines[] = '';
        $lines[] = '%token_prefix ' . $grammar->tokenPrefix;
        $lines[] = '';
        $lines   = [...$lines, ...$this->writeList('%token', $grammar->terminals)];

        foreach ($grammar->fallbacks as $target => $terminals) {
            $lines = [...$lines, ...$this->writeList('%fallback ' . $target, $terminals)];
        }

        if ($grammar->wildcard !== null) {
            $lines[] = sprintf('%%wildcard %s.', $grammar->wildcard);
        }

        foreach ($grammar->tokenClasses as $name => $terminals) {
            $lines[] = sprintf('%%token_class %s %s.', $name, implode('|', $terminals));
        }

        foreach ($grammar->precedence as $level) {
            $lines[] = sprintf('%%%s %s.', $level->associativity->value, implode(' ', $level->terminals));
        }

        $lines[] = '';

        foreach ($grammar->rules as $rule) {
            $symbols = array_map(static fn (array $symbol): string => implode('|', $symbol), $rule->rightHandSide);

            $line = sprintf('%s ::=%s.', $rule->leftHandSide, count($symbols) > 0 ? ' ' . implode(' ', $symbols) : '');

            if ($rule->precedence !== null) {
                $line .= sprintf(' [%s]', $rule->precedence);
            }

            $lines[] = $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $items
     *
     * @return list<string>
     */
    private function writeList(string $directive, array $items): array
    {
        $lines   = [];
        $current = $directive;

        foreach ($items as $item) {
            if (strlen($current) + 1 + strlen($item) > self::LINE_LENGTH) {
                $lines[] = $current;
                $current = ' ';
            }

            $current .= ' ' . $item;
        }

        $lines[] = $current . '.';

        return $lines;
    }
}
