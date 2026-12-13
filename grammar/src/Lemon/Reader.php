<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

use Doctrine\DBAL\Grammar\ConditionalBlocks;
use Doctrine\DBAL\Grammar\ConditionEvaluator;
use Doctrine\DBAL\Grammar\GrammarException;

use function array_keys;
use function array_shift;
use function count;
use function ctype_alnum;
use function ctype_space;
use function ctype_upper;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function substr;
use function substr_count;

/**
 * Reads a grammar file in the syntax of the Lemon parser generator.
 *
 * It evaluates conditional directives for a build that defines no macros. It reads only the declarations that define
 * the language that the grammar accepts.
 */
final class Reader
{
    private const NAME_CHARACTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

    /** Directives followed by a code block. */
    private const CODE_DIRECTIVES = [
        'default_type',
        'extra_context',
        'include',
        'stack_overflow',
        'syntax_error',
        'token_type',
    ];

    /** Directives followed by a symbol and a code block. */
    private const SYMBOL_CODE_DIRECTIVES = ['destructor', 'type'];

    /** Directives followed by one value. */
    private const VALUE_DIRECTIVES = ['free', 'name', 'realloc', 'stack_size', 'stack_size_limit'];

    /** @var list<Token> */
    private array $tokens = [];

    private int $position = 0;

    /** @var array<string, true> */
    private array $terminals = [];

    /** @var array<string, true> */
    private array $fallbackTargets = [];

    /** @var list<Rule> */
    private array $rules = [];

    /** @var array<string, list<string>> */
    private array $fallbacks = [];

    private ?string $wildcard = null;

    /** @var array<string, list<string>> */
    private array $tokenClasses = [];

    /** @var list<PrecedenceLevel> */
    private array $precedence = [];

    private string $tokenPrefix = '';

    /** @throws GrammarException */
    public function read(string $source): Grammar
    {
        $this->tokens          = $this->tokenize($this->preprocess($source));
        $this->position        = 0;
        $this->terminals       = [];
        $this->rules           = [];
        $this->fallbacks       = [];
        $this->fallbackTargets = [];
        $this->wildcard        = null;
        $this->tokenClasses    = [];
        $this->precedence      = [];
        $this->tokenPrefix     = '';

        while ($this->position < count($this->tokens)) {
            $token = $this->tokens[$this->position++];

            if ($token->type === TokenType::DIRECTIVE) {
                $this->readDirective($token->text, $token->line);
            } elseif ($token->type === TokenType::NAME && ! ctype_upper($token->text[0])) {
                $this->readRule($token->text);
            } else {
                throw new GrammarException(sprintf('Unexpected "%s" on line %d.', $token->text, $token->line));
            }
        }

        return new Grammar(
            terminals: array_keys($this->terminals),
            rules: $this->rules,
            fallbacks: $this->fallbacks,
            wildcard: $this->wildcard,
            tokenClasses: $this->tokenClasses,
            precedence: $this->precedence,
            tokenPrefix: $this->tokenPrefix,
        );
    }

    /**
     * Blanks the lines that conditional directives exclude, and the directives themselves, keeping line numbers.
     *
     * @throws GrammarException
     */
    private function preprocess(string $source): string
    {
        $evaluator = new ConditionEvaluator();
        $lines     = explode("\n", $source);

        $blocks = new ConditionalBlocks();

        foreach ($lines as $number => $line) {
            if (preg_match('/^%(ifdef|ifndef|if|else|endif)\b(.*)$/', $line, $matches) === 1) {
                [, $directive, $argument] = $matches;
                $lines[$number]           = '';

                switch ($directive) {
                    case 'ifdef':
                    case 'ifndef':
                    case 'if':
                        $blocks->open(match ($directive) {
                            'ifdef' => $evaluator->evaluate(sprintf('defined(%s)', $argument)),
                            'ifndef' => ! $evaluator->evaluate(sprintf('defined(%s)', $argument)),
                            'if' => $evaluator->evaluate($argument),
                        });
                        break;

                    case 'else':
                        if (! $blocks->switchToElse()) {
                            throw new GrammarException(sprintf('Unmatched %%else on line %d.', $number + 1));
                        }

                        break;

                    case 'endif':
                        if (! $blocks->close()) {
                            throw new GrammarException(sprintf('Unmatched %%endif on line %d.', $number + 1));
                        }

                        break;
                }

                continue;
            }

            if ($blocks->isIncluded()) {
                continue;
            }

            $lines[$number] = '';
        }

        if ($blocks->isOpen()) {
            throw new GrammarException('Unterminated conditional directive.');
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<Token>
     *
     * @throws GrammarException
     */
    private function tokenize(string $source): array
    {
        $tokens = [];
        $length = strlen($source);
        $line   = 1;
        $offset = 0;

        while ($offset < $length) {
            $character = $source[$offset];

            if (ctype_space($character)) {
                if ($character === "\n") {
                    $line++;
                }

                $offset++;
                continue;
            }

            $start = $offset;

            if (str_starts_with(substr($source, $offset, 2), '//')) {
                $end    = strpos($source, "\n", $offset);
                $offset = $end === false ? $length : $end;
                continue;
            }

            if (str_starts_with(substr($source, $offset, 2), '/*')) {
                $end = strpos($source, '*/', $offset + 2);

                if ($end === false) {
                    throw new GrammarException(sprintf('Unterminated comment on line %d.', $line));
                }

                $offset = $end + 2;
            } elseif ($character === '{') {
                $offset   = $this->skipCode($source, $offset, $line);
                $tokens[] = new Token(TokenType::CODE, substr($source, $start, $offset - $start), $line);
            } elseif ($character === '%') {
                preg_match('/%([a-z_]+)/A', $source, $matches, 0, $offset);

                if (! isset($matches[1])) {
                    throw new GrammarException(sprintf('Invalid directive on line %d.', $line));
                }

                $offset  += strlen($matches[0]);
                $tokens[] = new Token(TokenType::DIRECTIVE, $matches[1], $line);
            } elseif (substr($source, $offset, 3) === '::=') {
                $offset  += 3;
                $tokens[] = new Token(TokenType::PUNCTUATION, '::=', $line);
            } elseif (ctype_alnum($character) || $character === '_') {
                $name     = substr($source, $offset, strspn($source, self::NAME_CHARACTERS, $offset));
                $offset  += strlen($name);
                $tokens[] = new Token(TokenType::NAME, $name, $line);
            } elseif (in_array($character, ['.', '|', '(', ')', '[', ']'], true)) {
                $offset++;
                $tokens[] = new Token(TokenType::PUNCTUATION, $character, $line);
            } else {
                throw new GrammarException(sprintf('Unexpected character "%s" on line %d.', $character, $line));
            }

            $line += substr_count($source, "\n", $start, $offset - $start);
        }

        return $tokens;
    }

    /**
     * Returns the offset that follows the code block starting at the given offset. Braces in comments, strings
     * and character literals don't count.
     *
     * @throws GrammarException
     */
    private function skipCode(string $source, int $offset, int $line): int
    {
        $length = strlen($source);
        $depth  = 0;

        while ($offset < $length) {
            $character = $source[$offset];

            if ($character === '{') {
                $depth++;
            } elseif ($character === '}') {
                $depth--;

                if ($depth === 0) {
                    return $offset + 1;
                }
            } elseif ($character === '/' && ($source[$offset + 1] ?? '') === '*') {
                $end = strpos($source, '*/', $offset + 2);

                if ($end === false) {
                    break;
                }

                $offset = $end + 1;
            } elseif ($character === '/' && ($source[$offset + 1] ?? '') === '/') {
                $end = strpos($source, "\n", $offset);

                if ($end === false) {
                    break;
                }

                $offset = $end;
            } elseif ($character === '"' || $character === "'") {
                $offset++;

                while ($offset < $length && $source[$offset] !== $character) {
                    if ($source[$offset] === '\\') {
                        $offset++;
                    }

                    $offset++;
                }
            }

            $offset++;
        }

        throw new GrammarException(sprintf('Unterminated code block on line %d.', $line));
    }

    /** @throws GrammarException */
    private function readDirective(string $directive, int $line): void
    {
        if (in_array($directive, self::CODE_DIRECTIVES, true)) {
            $this->expect(TokenType::CODE, null);

            return;
        }

        if (in_array($directive, self::SYMBOL_CODE_DIRECTIVES, true)) {
            $this->expect(TokenType::NAME, null);
            $this->expect(TokenType::CODE, null);

            return;
        }

        if (in_array($directive, self::VALUE_DIRECTIVES, true)) {
            $this->expect(TokenType::NAME, null);

            return;
        }

        switch ($directive) {
            case 'token_prefix':
                $this->tokenPrefix = $this->expect(TokenType::NAME, null)->text;

                return;

            case 'token':
                $this->readTerminalList();

                return;

            case 'fallback':
                $terminals = $this->readTerminalList();
                $target    = array_shift($terminals);

                if ($target === null || count($terminals) === 0) {
                    throw new GrammarException(sprintf('Incomplete %%fallback on line %d.', $line));
                }

                foreach ($terminals as $terminal) {
                    if (isset($this->fallbackTargets[$terminal])) {
                        throw new GrammarException(sprintf(
                            'More than one fallback assigned to "%s" on line %d.',
                            $terminal,
                            $line,
                        ));
                    }

                    $this->fallbackTargets[$terminal] = true;
                    $this->fallbacks[$target][]       = $terminal;
                }

                return;

            case 'wildcard':
                $terminals = $this->readTerminalList();

                if (count($terminals) !== 1) {
                    throw new GrammarException(sprintf('Invalid %%wildcard on line %d.', $line));
                }

                $this->wildcard = $terminals[0];

                return;

            case 'token_class':
                $name                      = $this->expect(TokenType::NAME, null)->text;
                $this->tokenClasses[$name] = $this->readMultiTerminal($this->readTerminal());
                $this->expect(TokenType::PUNCTUATION, '.');

                return;

            case 'left':
            case 'right':
            case 'nonassoc':
                $terminals = $this->readTerminalList();

                if (count($terminals) === 0) {
                    throw new GrammarException(sprintf('Empty precedence directive on line %d.', $line));
                }

                $this->precedence[] = new PrecedenceLevel(Associativity::from($directive), $terminals);

                return;
        }

        throw new GrammarException(sprintf('Unsupported directive %%%s on line %d.', $directive, $line));
    }

    /**
     * @return list<string>
     *
     * @throws GrammarException
     */
    private function readTerminalList(): array
    {
        $terminals = [];

        while (! $this->accept(TokenType::PUNCTUATION, '.')) {
            $terminals[] = $this->readTerminal();
        }

        return $terminals;
    }

    /**
     * Returns the terminals of a multi-terminal whose first terminal has been read.
     *
     * @return non-empty-list<string>
     *
     * @throws GrammarException
     */
    private function readMultiTerminal(string $first): array
    {
        $terminals = [$first];

        while ($this->accept(TokenType::PUNCTUATION, '|')) {
            $terminals[] = $this->readTerminal();
        }

        return $terminals;
    }

    /** @throws GrammarException */
    private function readTerminal(): string
    {
        $token = $this->expect(TokenType::NAME, null);

        if (! ctype_upper($token->text[0])) {
            throw new GrammarException(sprintf(
                'Expected a terminal, found "%s" on line %d.',
                $token->text,
                $token->line,
            ));
        }

        $this->terminals[$token->text] = true;

        return $token->text;
    }

    /** @throws GrammarException */
    private function readRule(string $leftHandSide): void
    {
        $this->readAlias();
        $this->expect(TokenType::PUNCTUATION, '::=');

        $rightHandSide = [];

        while (! $this->accept(TokenType::PUNCTUATION, '.')) {
            $name = $this->expect(TokenType::NAME, null)->text;

            if (ctype_upper($name[0])) {
                $this->terminals[$name] = true;

                $symbol = $this->readMultiTerminal($name);
            } else {
                $symbol = [$name];
            }

            $this->readAlias();

            $rightHandSide[] = $symbol;
        }

        $precedence = null;

        if ($this->accept(TokenType::PUNCTUATION, '[')) {
            $precedence = $this->readTerminal();
            $this->expect(TokenType::PUNCTUATION, ']');
        }

        $this->accept(TokenType::CODE, null);

        $this->rules[] = new Rule($leftHandSide, $rightHandSide, $precedence);
    }

    /** @throws GrammarException */
    private function readAlias(): void
    {
        if (! $this->accept(TokenType::PUNCTUATION, '(')) {
            return;
        }

        $this->expect(TokenType::NAME, null);
        $this->expect(TokenType::PUNCTUATION, ')');
    }

    private function accept(TokenType $type, ?string $value): bool
    {
        $token = $this->tokens[$this->position] ?? null;

        if ($token === null || $token->type !== $type || ($value !== null && $token->text !== $value)) {
            return false;
        }

        $this->position++;

        return true;
    }

    /** @throws GrammarException */
    private function expect(TokenType $type, ?string $value): Token
    {
        $token = $this->tokens[$this->position] ?? null;

        if ($token === null || $token->type !== $type || ($value !== null && $token->text !== $value)) {
            throw new GrammarException(sprintf(
                'Expected %s, found %s.',
                $value === null ? 'a ' . $type->value : '"' . $value . '"',
                $token === null ? 'the end of the grammar' : sprintf('"%s" on line %d', $token->text, $token->line),
            ));
        }

        $this->position++;

        return $token;
    }
}
