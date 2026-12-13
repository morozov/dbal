<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar;

use Doctrine\DBAL\Grammar\Lalr\ErrorAction;
use Doctrine\DBAL\Grammar\Lalr\ParseTables;
use Doctrine\DBAL\Grammar\Lalr\ReduceAction;
use Doctrine\DBAL\Grammar\Lalr\ShiftAction;

use function array_map;
use function count;
use function implode;
use function in_array;
use function sprintf;

/**
 * Writes the parser tables as the PHP code of the generated classes.
 */
final class ParserWriter
{
    /** The case name of the end of input terminal, which tool/lemon.c names "$". */
    private const END_OF_INPUT = 'EOF';

    /**
     * @param list<string>          $header   The lines of the comment that opens each file.
     * @param array<string, string> $keywords The terminal of each keyword.
     *
     * @return array<string, string> The content of each file, keyed by its name.
     */
    public function write(ParseTables $tables, array $keywords, string $namespace, array $header): array
    {
        $tokenTypes = $this->tokenTypeNames($tables);

        return [
            'TokenType.php' => $this->writeTokenType($tokenTypes, $namespace, $header),
            'Keywords.php' => $this->writeKeywords($keywords, $namespace, $header),
            'Rule.php' => $this->writeRule($tables, $namespace, $header),
            'Tables.php' => $this->writeTables($tables, $tokenTypes, $namespace, $header),
        ];
    }

    /** @return list<string> */
    private function tokenTypeNames(ParseTables $tables): array
    {
        $names = [self::END_OF_INPUT];

        for ($terminal = 1; $terminal < count($tables->terminals); $terminal++) {
            if ($tables->terminals[$terminal] === self::END_OF_INPUT) {
                throw new GrammarException(sprintf('Terminal "%s" is reserved.', self::END_OF_INPUT));
            }

            $names[] = $tables->terminals[$terminal];
        }

        return $names;
    }

    /**
     * @param list<string> $tokenTypes
     * @param list<string> $header
     */
    private function writeTokenType(array $tokenTypes, string $namespace, array $header): string
    {
        $cases = '';

        foreach ($tokenTypes as $number => $name) {
            $cases .= sprintf("    case %s = %d;\n", $name, $number);
        }

        return $this->writeFile($namespace, $header, <<<PHP
            /** @internal */
            enum TokenType: int
            {
            $cases}

            PHP);
    }

    /**
     * @param array<string, string> $keywords
     * @param list<string>          $header
     */
    private function writeKeywords(array $keywords, string $namespace, array $header): string
    {
        $entries = '';

        foreach ($keywords as $keyword => $terminal) {
            $entries .= sprintf("        '%s' => TokenType::%s,\n", $keyword, $terminal);
        }

        return $this->writeFile($namespace, $header, <<<PHP
            /** @internal */
            final class Keywords
            {
                /**
                 * The token type of each keyword, keyed by the keyword in uppercase.
                 *
                 * @var array<string, TokenType>
                 */
                public const TOKEN_TYPES = [
            $entries    ];
            }

            PHP);
    }

    /** @param list<string> $header */
    private function writeRule(ParseTables $tables, string $namespace, array $header): string
    {
        $cases = '';
        $names = [];

        foreach ($tables->rules as $number => $rule) {
            $name = $this->ruleCaseName($tables->nonterminals[$rule->leftHandSide], $rule->rightHandSide);

            if (in_array($name, $names, true)) {
                throw new GrammarException(sprintf('Two rules have the case name "%s".', $name));
            }

            $names[] = $name;
            $cases  .= sprintf("    case %s = %d;\n", $name, $number);
        }

        return $this->writeFile($namespace, $header, <<<PHP
            /** @internal */
            enum Rule: int
            {
            $cases}

            PHP);
    }

    /**
     * Returns a case name built from the symbols of a rule. If an SQLite update changes a rule, its case name changes
     * too.
     *
     * @param list<non-empty-list<string>> $rightHandSide
     */
    private function ruleCaseName(string $leftHandSide, array $rightHandSide): string
    {
        $symbols = array_map(static fn (array $alternatives): string => implode('_or_', $alternatives), $rightHandSide);

        return $leftHandSide . '__' . implode('_', $symbols);
    }

    /**
     * @param list<string> $tokenTypes
     * @param list<string> $header
     */
    private function writeTables(ParseTables $tables, array $tokenTypes, string $namespace, array $header): string
    {
        $stateCount        = count($tables->actions);
        $firstReduceAction = $stateCount;
        $error             = $firstReduceAction + count($tables->rules);

        $actions = '';

        foreach ($tables->actions as $state => $stateActions) {
            if (count($stateActions) === 0) {
                continue;
            }

            $entries = [];

            foreach ($stateActions as $terminal => $action) {
                $entries[] = sprintf('%d => %d', $terminal, match (true) {
                    $action instanceof ShiftAction => $action->state,
                    $action instanceof ReduceAction => $firstReduceAction + $action->rule,
                    $action instanceof ErrorAction => $error,
                });
            }

            $actions .= sprintf("        %d => [%s],\n", $state, implode(', ', $entries));
        }

        $defaults = '';

        foreach ($tables->defaults as $state => $rule) {
            if ($rule === null) {
                continue;
            }

            $defaults .= sprintf("        %d => %d,\n", $state, $rule);
        }

        $gotos = '';

        foreach ($tables->gotos as $state => $stateGotos) {
            if (count($stateGotos) === 0) {
                continue;
            }

            $entries = [];

            foreach ($stateGotos as $nonterminal => $target) {
                $entries[] = sprintf('%d => %d', $nonterminal, $target);
            }

            $gotos .= sprintf("        %d => [%s],\n", $state, implode(', ', $entries));
        }

        $ruleLeftHandSides = [];
        $ruleLengths       = [];

        foreach ($tables->rules as $rule) {
            $ruleLeftHandSides[] = $rule->leftHandSide;
            $ruleLengths[]       = count($rule->rightHandSide);
        }

        $fallbacks = '';

        foreach ($tables->fallbacks as $terminal => $target) {
            $fallbacks .= sprintf(
                "        %d => %d, // %s => %s\n",
                $terminal,
                $target,
                $tokenTypes[$terminal],
                $tokenTypes[$target],
            );
        }

        $wildcard = 'null';

        if ($tables->wildcard !== null) {
            $wildcard = (string) $tables->wildcard;
        }

        $ruleLeftHandSideList = implode(', ', $ruleLeftHandSides);
        $ruleLengthList       = implode(', ', $ruleLengths);
        $startSymbol          = $tables->rules[0]->leftHandSide;

        return $this->writeFile($namespace, $header, <<<PHP
            /**
             * The LALR(1) tables that Lemon builds for SQLite's grammar.
             *
             * States, rules, terminals and nonterminals are numbered from 0. Terminals are numbered as the cases of
             * TokenType, and rules as the cases of Rule. An action is a state to shift to if it is less than
             * FIRST_REDUCE_ACTION, the rule to reduce by plus FIRST_REDUCE_ACTION if it is less than ERROR, or ERROR.
             *
             * @internal
             */
            final class Tables
            {
                public const FIRST_REDUCE_ACTION = $firstReduceAction;

                public const ERROR = $error;

                /** The nonterminal whose reduction accepts the input. */
                public const START = $startSymbol;

                /** The terminal that matches any terminal without an explicit action, other than the end of input. */
                public const WILDCARD = $wildcard;

                /**
                 * The explicit actions of each state, keyed by terminal.
                 *
                 * @var array<int, array<int, int>>
                 */
                public const ACTIONS = [
            $actions    ];

                /**
                 * The rule each state reduces by when it has no explicit action for a terminal, its fallback or the
                 * wildcard.
                 *
                 * @var array<int, int>
                 */
                public const DEFAULTS = [
            $defaults    ];

                /**
                 * The state each state goes to after a reduction, keyed by the left-hand side of the rule.
                 *
                 * @var array<int, array<int, int>>
                 */
                public const GOTOS = [
            $gotos    ];

                /**
                 * The nonterminal that each rule derives.
                 *
                 * @var list<int>
                 */
                public const RULE_LEFT_HAND_SIDES = [$ruleLeftHandSideList];

                /**
                 * The number of symbols in the right-hand side of each rule.
                 *
                 * @var list<int>
                 */
                public const RULE_LENGTHS = [$ruleLengthList];

                /**
                 * The terminal each terminal falls back to when a state has no explicit action for it.
                 *
                 * @var array<int, int>
                 */
                public const FALLBACKS = [
            $fallbacks    ];
            }

            PHP);
    }

    /** @param list<string> $header */
    private function writeFile(string $namespace, array $header, string $body): string
    {
        $comment = implode('', array_map(static fn (string $line): string => '// ' . $line . "\n", $header));

        return "<?php\n\n" . $comment . "\ndeclare(strict_types=1);\n\nnamespace " . $namespace . ";\n\n" . $body;
    }
}
