<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;

use function array_map;
use function chr;
use function count;
use function implode;
use function range;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function strtoupper;
use function substr;

/**
 * Splits a statement into tokens as sqlite3GetToken() and sqlite3RunParser() in tokenize.c do.
 *
 * @internal
 */
final class Lexer
{
    /** The characters for which sqlite3Isspace() is true. */
    private const SPACE = " \t\n\x0B\f\r";

    private const DIGITS = '0123456789';

    private const HEX_DIGITS = '0123456789ABCDEFabcdef';

    private const DIGIT_SEPARATOR = '_';

    /** The tokens of one character that sqlite3GetToken() returns for the character regardless of what follows. */
    private const SINGLE_CHARACTER_TOKENS = [
        '(' => TokenType::LP,
        ')' => TokenType::RP,
        ';' => TokenType::SEMI,
        '+' => TokenType::PLUS,
        '*' => TokenType::STAR,
        '%' => TokenType::REM,
        ',' => TokenType::COMMA,
        '&' => TokenType::BITAND,
        '~' => TokenType::BITNOT,
    ];

    /**
     * Returns the tokens of a statement, spaces and comments included.
     *
     * @return list<Token>
     *
     * @throws ParseError If the statement has an unrecognized token, such as an unterminated literal.
     */
    public function tokenize(string $sql): array
    {
        $length = strlen($sql);
        $tokens = [];

        $offset = 0;

        while ($offset < $length) {
            $token = $this->getToken($sql, $offset);

            if ($token->type === TokenType::ILLEGAL) {
                throw ParseError::unrecognizedToken($sql, $offset, $token->text);
            }

            $tokens[] = $token;
            $offset  += strlen($token->text);
        }

        return $this->analyzeWindowKeywords($tokens);
    }

    /**
     * Returns the token at an offset, as sqlite3GetToken() in tokenize.c does. It takes time linear in the length of
     * the token and constant memory, whatever the runtime configuration.
     */
    private function getToken(string $sql, int $offset): Token
    {
        $character = $sql[$offset];
        $next      = $sql[$offset + 1] ?? '';

        if (isset(self::SINGLE_CHARACTER_TOKENS[$character])) {
            return $this->token($sql, self::SINGLE_CHARACTER_TOKENS[$character], $offset, $offset + 1);
        }

        switch ($character) {
            case ' ':
            case "\t":
            case "\n":
            case "\f":
            case "\r":
                $end = $offset + 1 + strspn($sql, self::SPACE, $offset + 1);

                return $this->token($sql, TokenType::SPACE, $offset, $end);

            case '-':
                if ($next === '-') {
                    $end = $offset + 2 + strcspn($sql, "\n", $offset + 2);

                    return $this->token($sql, TokenType::COMMENT, $offset, $end);
                }

                if ($next === '>') {
                    $end = $offset + (($sql[$offset + 2] ?? '') === '>' ? 3 : 2);

                    return $this->token($sql, TokenType::PTR, $offset, $end);
                }

                return $this->token($sql, TokenType::MINUS, $offset, $offset + 1);

            case '/':
                if ($next !== '*' || $offset + 2 >= strlen($sql)) {
                    return $this->token($sql, TokenType::SLASH, $offset, $offset + 1);
                }

                $close = strpos($sql, '*/', $offset + 2);

                return $this->token($sql, TokenType::COMMENT, $offset, $close === false ? strlen($sql) : $close + 2);

            case '=':
                return $this->token($sql, TokenType::EQ, $offset, $offset + ($next === '=' ? 2 : 1));

            case '<':
                return match ($next) {
                    '=' => $this->token($sql, TokenType::LE, $offset, $offset + 2),
                    '>' => $this->token($sql, TokenType::NE, $offset, $offset + 2),
                    '<' => $this->token($sql, TokenType::LSHIFT, $offset, $offset + 2),
                    default => $this->token($sql, TokenType::LT, $offset, $offset + 1),
                };

            case '>':
                return match ($next) {
                    '=' => $this->token($sql, TokenType::GE, $offset, $offset + 2),
                    '>' => $this->token($sql, TokenType::RSHIFT, $offset, $offset + 2),
                    default => $this->token($sql, TokenType::GT, $offset, $offset + 1),
                };

            case '!':
                if ($next === '=') {
                    return $this->token($sql, TokenType::NE, $offset, $offset + 2);
                }

                return $this->token($sql, TokenType::ILLEGAL, $offset, $offset + 1);

            case '|':
                if ($next === '|') {
                    return $this->token($sql, TokenType::CONCAT, $offset, $offset + 2);
                }

                return $this->token($sql, TokenType::BITOR, $offset, $offset + 1);

            case "'":
            case '"':
            case '`':
                return $this->getQuoted($sql, $offset);

            case '.':
                if (strspn($next, self::DIGITS) === 0) {
                    return $this->token($sql, TokenType::DOT, $offset, $offset + 1);
                }

                return $this->getNumber($sql, $offset);

            case '[':
                $close = strpos($sql, ']', $offset + 1);

                if ($close === false) {
                    return $this->token($sql, TokenType::ILLEGAL, $offset, strlen($sql));
                }

                return $this->token($sql, TokenType::ID, $offset, $close + 1);

            case '?':
                $end = $offset + 1 + strspn($sql, self::DIGITS, $offset + 1);

                return $this->token($sql, TokenType::VARIABLE, $offset, $end);

            case '$':
            case '@':
            case '#':
            case ':':
                return $this->getVariable($sql, $offset);

            case 'x':
            case 'X':
                if ($next === "'") {
                    return $this->getBlob($sql, $offset);
                }

                break;

            case "\xEF":
                if ($next === "\xBB" && ($sql[$offset + 2] ?? '') === "\xBF") {
                    return $this->token($sql, TokenType::SPACE, $offset, $offset + 3);
                }

                break;
        }

        if (strspn($character, self::DIGITS) === 1) {
            return $this->getNumber($sql, $offset);
        }

        $end = $offset + strspn($sql, self::identifierCharacters(), $offset);

        if ($end === $offset) {
            return $this->token($sql, TokenType::ILLEGAL, $offset, $offset + 1);
        }

        $type = Keywords::TOKEN_TYPES[strtoupper(substr($sql, $offset, $end - $offset))] ?? TokenType::ID;

        return $this->token($sql, $type, $offset, $end);
    }

    /** Returns the string literal or quoted identifier at an offset. */
    private function getQuoted(string $sql, int $offset): Token
    {
        $delimiter = $sql[$offset];
        $start     = $offset + 1;

        while (true) {
            $close = strpos($sql, $delimiter, $start);

            if ($close === false) {
                return $this->token($sql, TokenType::ILLEGAL, $offset, strlen($sql));
            }

            // A doubled delimiter stands for one delimiter in the text
            if (($sql[$close + 1] ?? '') !== $delimiter) {
                return $this->token($sql, $delimiter === "'" ? TokenType::STRING : TokenType::ID, $offset, $close + 1);
            }

            $start = $close + 2;
        }
    }

    /** Returns the numeric literal at an offset. */
    private function getNumber(string $sql, int $offset): Token
    {
        $type = TokenType::INTEGER;

        if (
            $sql[$offset] === '0'
            && (($sql[$offset + 1] ?? '') === 'x' || ($sql[$offset + 1] ?? '') === 'X')
            && strspn($sql, self::HEX_DIGITS, $offset + 2, 1) === 1
        ) {
            $end = $offset + 2 + strspn($sql, self::HEX_DIGITS . self::DIGIT_SEPARATOR, $offset + 2);
        } else {
            $end = $offset + strspn($sql, self::DIGITS . self::DIGIT_SEPARATOR, $offset);

            if (($sql[$end] ?? '') === '.') {
                $type = TokenType::FLOAT;
                $end += 1 + strspn($sql, self::DIGITS . self::DIGIT_SEPARATOR, $end + 1);
            }

            $exponent = $sql[$end] ?? '';
            $sign     = $sql[$end + 1] ?? '';

            if (
                ($exponent === 'e' || $exponent === 'E')
                && (
                    strspn($sign, self::DIGITS) === 1
                    || (($sign === '+' || $sign === '-') && strspn($sql, self::DIGITS, $end + 2, 1) === 1)
                )
            ) {
                $type = TokenType::FLOAT;
                $end += 2 + strspn($sql, self::DIGITS . self::DIGIT_SEPARATOR, $end + 2);
            }
        }

        if (strcspn($sql, self::DIGIT_SEPARATOR, $offset, $end - $offset) < $end - $offset) {
            $type = TokenType::QNUMBER;
        }

        $suffix = strspn($sql, self::identifierCharacters(), $end);

        if ($suffix > 0) {
            return $this->token($sql, TokenType::ILLEGAL, $offset, $end + $suffix);
        }

        return $this->token($sql, $type, $offset, $end);
    }

    /** Returns the variable at an offset that starts with $, @, # or :. */
    private function getVariable(string $sql, int $offset): Token
    {
        $end                  = $offset + 1;
        $nameLength           = 0;
        $identifierCharacters = self::identifierCharacters();

        while (true) {
            $run = strspn($sql, $identifierCharacters, $end);

            if ($run > 0) {
                $nameLength += $run;
                $end        += $run;

                continue;
            }

            $character = $sql[$end] ?? '';

            // A Tcl array element, such as $a(b)
            if ($character === '(' && $nameLength > 0) {
                $end += 1 + strcspn($sql, self::SPACE . ')', $end + 1);

                if (($sql[$end] ?? '') !== ')') {
                    return $this->token($sql, TokenType::ILLEGAL, $offset, $end);
                }

                return $this->token($sql, TokenType::VARIABLE, $offset, $end + 1);
            }

            if ($character === ':' && ($sql[$end + 1] ?? '') === ':') {
                $end += 2;

                continue;
            }

            break;
        }

        return $this->token($sql, $nameLength > 0 ? TokenType::VARIABLE : TokenType::ILLEGAL, $offset, $end);
    }

    /** Returns the blob literal at an offset. */
    private function getBlob(string $sql, int $offset): Token
    {
        $end = $offset + 2 + strspn($sql, self::HEX_DIGITS, $offset + 2);

        if (($sql[$end] ?? '') === "'" && ($end - $offset) % 2 === 0) {
            return $this->token($sql, TokenType::BLOB, $offset, $end + 1);
        }

        $end += strcspn($sql, "'", $end);

        return $this->token($sql, TokenType::ILLEGAL, $offset, $end < strlen($sql) ? $end + 1 : $end);
    }

    /** Returns the token of a type that spans from an offset to an end offset. */
    private function token(string $sql, TokenType $type, int $offset, int $end): Token
    {
        return new Token($type, substr($sql, $offset, $end - $offset), $offset);
    }

    /** Returns the characters for which IdChar() in tokenize.c is true. */
    private static function identifierCharacters(): string
    {
        static $characters;

        return $characters ??= 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_$'
            . implode('', array_map(chr(...), range(0x80, 0xFF)));
    }

    /**
     * Turns WINDOW, OVER and FILTER into identifiers outside window syntax, as analyzeWindowKeyword(),
     * analyzeOverKeyword() and analyzeFilterKeyword() in tokenize.c do.
     *
     * @param list<Token> $tokens
     *
     * @return list<Token>
     */
    private function analyzeWindowKeywords(array $tokens): array
    {
        $significant = [];

        foreach ($tokens as $token) {
            if ($token->type === TokenType::SPACE || $token->type === TokenType::COMMENT) {
                continue;
            }

            $significant[] = $token;
        }

        $types    = [];
        $previous = null;

        foreach ($significant as $position => $token) {
            $type = $token->type;

            if ($type === TokenType::WINDOW) {
                if (
                    $this->nextType($significant, $position + 1) !== TokenType::ID
                    || $this->nextType($significant, $position + 2) !== TokenType::AS
                ) {
                    $type = TokenType::ID;
                }
            } elseif ($type === TokenType::OVER) {
                $next = $this->nextType($significant, $position + 1);

                if ($previous !== TokenType::RP || ($next !== TokenType::LP && $next !== TokenType::ID)) {
                    $type = TokenType::ID;
                }
            } elseif ($type === TokenType::FILTER) {
                if ($previous !== TokenType::RP || $this->nextType($significant, $position + 1) !== TokenType::LP) {
                    $type = TokenType::ID;
                }
            }

            $types[$token->offset] = $type;
            $previous              = $type;
        }

        $result = [];

        foreach ($tokens as $token) {
            $type = $types[$token->offset] ?? $token->type;

            if ($type !== $token->type) {
                $token = new Token($type, $token->text, $token->offset);
            }

            $result[] = $token;
        }

        return $result;
    }

    /**
     * Returns the token type that getToken() in tokenize.c returns for the token at a position. It returns ID for
     * every token that can be an identifier.
     *
     * @param list<Token> $tokens The tokens other than spaces and comments.
     */
    private function nextType(array $tokens, int $position): ?TokenType
    {
        if ($position >= count($tokens)) {
            return null;
        }

        $type = $tokens[$position]->type;

        if (
            $type === TokenType::STRING
            || $type === TokenType::JOIN_KW
            || $type === TokenType::WINDOW
            || $type === TokenType::OVER
            || (Tables::FALLBACKS[$type->value] ?? null) === TokenType::ID->value
        ) {
            return TokenType::ID;
        }

        return $type;
    }
}
