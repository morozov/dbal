<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar;

use function count;
use function implode;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function strlen;
use function trim;

/**
 * Evaluates the conditions of C preprocessor and Lemon conditional directives for a build that defines no macros.
 *
 * A condition consists of macro names, defined(), the operators !, && and ||, and parentheses. A macro name and
 * defined() evaluate to false.
 */
final class ConditionEvaluator
{
    /** @var list<string> */
    private array $tokens = [];

    private int $position = 0;

    /** @throws GrammarException */
    public function evaluate(string $condition): bool
    {
        $condition = trim($condition);

        preg_match_all('/\s*(defined|[A-Za-z_]\w*|&&|\|\||[!()])/A', $condition, $matches);

        if (strlen(implode('', $matches[0])) !== strlen($condition)) {
            throw new GrammarException(sprintf('Unable to tokenize the condition "%s".', $condition));
        }

        $this->tokens   = $matches[1];
        $this->position = 0;

        $value = $this->parseOr();

        if ($this->position !== count($this->tokens)) {
            throw new GrammarException(sprintf('Unable to evaluate the condition "%s".', $condition));
        }

        return $value;
    }

    /** @throws GrammarException */
    private function parseOr(): bool
    {
        $value = $this->parseAnd();

        while ($this->accept('||')) {
            $right = $this->parseAnd();
            $value = $value || $right;
        }

        return $value;
    }

    /** @throws GrammarException */
    private function parseAnd(): bool
    {
        $value = $this->parseUnary();

        while ($this->accept('&&')) {
            $right = $this->parseUnary();
            $value = $value && $right;
        }

        return $value;
    }

    /** @throws GrammarException */
    private function parseUnary(): bool
    {
        if ($this->accept('!')) {
            return ! $this->parseUnary();
        }

        if ($this->accept('(')) {
            $value = $this->parseOr();
            $this->expect(')');

            return $value;
        }

        if ($this->accept('defined')) {
            $this->expect('(');
            $this->expectMacroName();
            $this->expect(')');

            return false;
        }

        $this->expectMacroName();

        return false;
    }

    private function accept(string $token): bool
    {
        if (($this->tokens[$this->position] ?? null) !== $token) {
            return false;
        }

        $this->position++;

        return true;
    }

    /** @throws GrammarException */
    private function expect(string $token): void
    {
        if (! $this->accept($token)) {
            throw new GrammarException(sprintf('Expected "%s" in a condition.', $token));
        }
    }

    /** @throws GrammarException */
    private function expectMacroName(): void
    {
        $token = $this->tokens[$this->position] ?? null;

        if ($token === null || preg_match('/^[A-Za-z_]\w*$/', $token) !== 1) {
            throw new GrammarException('Expected a macro name in a condition.');
        }

        $this->position++;
    }
}
