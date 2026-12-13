<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;

use function array_merge;
use function array_pop;
use function array_reverse;
use function array_slice;
use function count;
use function spl_object_id;
use function strlen;

/**
 * Runs the generated tables as the parser that Lemon generates for SQLite does.
 *
 * @internal
 */
final class ParserEngine
{
    /**
     * Parses the tokens of a statement, fed as sqlite3RunParser() in tokenize.c feeds them to SQLite's parser.
     *
     * @param list<Token> $tokens The tokens of the statement, spaces and comments included.
     *
     * @return ParseTree The tree whose root is the reduction of the start rule.
     *
     * @throws ParseError
     */
    public function parse(string $sql, array $tokens): ParseTree
    {
        $tokens  = $this->feed($sql, $tokens);
        $index   = 0;
        $states  = [0];
        $symbols = [];

        // The reductions of the nonterminals and the tokens of the terminals of each node's rule, keyed by its ID
        $childNodes  = [];
        $childTokens = [];

        // The states when the current token arrived are those before the reductions it causes. They are the bottom
        // $arrivalHeight states of the stack, followed by the states that the reductions have popped below that height.
        $arrivalHeight = 1;
        $popped        = [];

        while (true) {
            $token  = $tokens[$index];
            $action = $this->findAction($states[count($states) - 1], $token->type->value);

            if ($action < Tables::FIRST_REDUCE_ACTION) {
                $states[]      = $action;
                $symbols[]     = $token;
                $arrivalHeight = count($states);
                $popped        = [];
                $index++;

                continue;
            }

            if ($action === Tables::ERROR) {
                // A reduction pops only the states of symbols, so the initial state stays at the bottom of the stack
                throw $this->unexpectedToken(
                    $sql,
                    $token,
                    array_merge([0], array_slice($states, 1, $arrivalHeight - 1), array_reverse($popped)),
                );
            }

            $rule         = $action - Tables::FIRST_REDUCE_ACTION;
            $length       = Tables::RULE_LENGTHS[$rule];
            $leftHandSide = Tables::RULE_LEFT_HAND_SIDES[$rule];

            $rightHandSide = $length > 0 ? array_slice($symbols, -$length) : [];
            $node          = new Node(
                Rule::from($rule),
                $this->firstToken($rightHandSide),
                $this->lastToken($rightHandSide),
            );

            $id               = spl_object_id($node);
            $childNodes[$id]  = [];
            $childTokens[$id] = [];

            foreach ($rightHandSide as $symbol) {
                if ($symbol instanceof Token) {
                    $childTokens[$id][] = $symbol;
                } else {
                    $childNodes[$id][] = $symbol;
                }
            }

            for ($count = 0; $count < $length; $count++) {
                array_pop($symbols);
                $state = array_pop($states);

                if (count($states) >= $arrivalHeight) {
                    continue;
                }

                $popped[]      = $state;
                $arrivalHeight = count($states);
            }

            if ($leftHandSide === Tables::START) {
                return new ParseTree($node, $childNodes, $childTokens);
            }

            $states[]  = Tables::GOTOS[$states[count($states) - 1]][$leftHandSide];
            $symbols[] = $node;
        }
    }

    /**
     * Skips spaces and comments, and appends a semicolon if the statement does not end with one, then the end of input.
     *
     * @param list<Token> $tokens
     *
     * @return non-empty-list<Token>
     */
    private function feed(string $sql, array $tokens): array
    {
        $fed = [];

        foreach ($tokens as $token) {
            if ($token->type === TokenType::SPACE || $token->type === TokenType::COMMENT) {
                continue;
            }

            $fed[] = $token;
        }

        if (count($fed) === 0 || $fed[count($fed) - 1]->type !== TokenType::SEMI) {
            $fed[] = new Token(TokenType::SEMI, '', strlen($sql));
        }

        $fed[] = new Token(TokenType::EOF, '', strlen($sql));

        return $fed;
    }

    /**
     * Finds the action of a state for a terminal. It is the explicit action for the terminal, else for its fallbacks in
     * turn, else for the wildcard. Otherwise, it is the default of the state.
     */
    private function findAction(int $state, int $terminal): int
    {
        $actions   = Tables::ACTIONS[$state] ?? [];
        $lookahead = $terminal;

        while (true) {
            if (isset($actions[$lookahead])) {
                return $actions[$lookahead];
            }

            if (! isset(Tables::FALLBACKS[$lookahead])) {
                break;
            }

            $lookahead = Tables::FALLBACKS[$lookahead];
        }

        if ($terminal !== TokenType::EOF->value && isset($actions[Tables::WILDCARD])) {
            return $actions[Tables::WILDCARD];
        }

        if (isset(Tables::DEFAULTS[$state])) {
            return Tables::FIRST_REDUCE_ACTION + Tables::DEFAULTS[$state];
        }

        return Tables::ERROR;
    }

    /** @param list<Node|Token> $symbols */
    private function firstToken(array $symbols): ?Token
    {
        foreach ($symbols as $symbol) {
            $token = $symbol instanceof Token ? $symbol : $symbol->firstToken;

            if ($token !== null) {
                return $token;
            }
        }

        return null;
    }

    /** @param list<Node|Token> $symbols */
    private function lastToken(array $symbols): ?Token
    {
        for ($index = count($symbols) - 1; $index >= 0; $index--) {
            $symbol = $symbols[$index];
            $token  = $symbol instanceof Token ? $symbol : $symbol->lastToken;

            if ($token !== null) {
                return $token;
            }
        }

        return null;
    }

    /** @param non-empty-list<int> $states */
    private function unexpectedToken(string $sql, Token $token, array $states): ParseError
    {
        $expected = [];

        foreach (TokenType::cases() as $type) {
            if (! $this->shifts($states, $type->value)) {
                continue;
            }

            $expected[] = $type;
        }

        return ParseError::unexpectedToken(
            $sql,
            $token->offset,
            $token->text,
            TokenDescriptions::phrase($expected),
        );
    }

    /**
     * Returns whether the parser would shift a terminal, or accept the end of input, from the states when the
     * unexpected token arrived. The reductions that the terminal causes come first. The terminal's fallbacks and the
     * wildcard don't take part: an identifier stands for every keyword that falls back to one.
     *
     * @param non-empty-list<int> $states
     */
    private function shifts(array $states, int $terminal): bool
    {
        // The stack is the bottom $height states, followed by the states that the reductions have pushed. A reduction
        // pops as many states as its rule has symbols, so it takes constant time.
        $height = count($states);
        $pushed = [];

        while (true) {
            $state = $pushed === [] ? $states[$height - 1] : $pushed[count($pushed) - 1];

            if (isset(Tables::ACTIONS[$state][$terminal])) {
                $action = Tables::ACTIONS[$state][$terminal];
            } elseif (isset(Tables::DEFAULTS[$state])) {
                $action = Tables::FIRST_REDUCE_ACTION + Tables::DEFAULTS[$state];
            } else {
                $action = Tables::ERROR;
            }

            if ($action < Tables::FIRST_REDUCE_ACTION) {
                return true;
            }

            if ($action === Tables::ERROR) {
                return false;
            }

            $rule         = $action - Tables::FIRST_REDUCE_ACTION;
            $leftHandSide = Tables::RULE_LEFT_HAND_SIDES[$rule];

            if ($leftHandSide === Tables::START) {
                return true;
            }

            for ($count = 0; $count < Tables::RULE_LENGTHS[$rule]; $count++) {
                if ($pushed === []) {
                    $height--;
                } else {
                    array_pop($pushed);
                }
            }

            $top      = $pushed === [] ? $states[$height - 1] : $pushed[count($pushed) - 1];
            $pushed[] = Tables::GOTOS[$top][$leftHandSide];
        }
    }
}
