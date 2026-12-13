<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Lexer;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Node;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\ParserEngine;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\ParseTree;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Rule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function implode;
use function str_repeat;

final class ParserEngineTest extends TestCase
{
    public function testParseTree(): void
    {
        $tree = $this->parse('CREATE TABLE t (a)');

        self::assertSame(
            <<<'TREE'
                input__cmdlist
                    cmdlist__ecmd
                        ecmd__cmdx_SEMI ""
                            cmdx__cmd
                                cmd__create_table_create_table_args
                                    create_table__createkw_temp_TABLE_ifnotexists_nm_dbnm "TABLE"
                                        createkw__CREATE "CREATE"
                                        temp__
                                        ifnotexists__
                                        nm__idj "t"
                                        dbnm__
                                    create_table_args__LP_columnlist_conslist_opt_RP_table_option_set "(" ")"
                                        columnlist__columnname_carglist
                                            columnname__nm_typetoken
                                                nm__idj "a"
                                                typetoken__
                                            carglist__
                                        conslist_opt__
                                        table_option_set__
                TREE,
            $this->describe($tree, $tree->getRoot()),
        );
    }

    public function testNodeSpan(): void
    {
        $sql  = 'CREATE TABLE t (a) ';
        $tree = $this->parse($sql);
        $root = $tree->getRoot();

        self::assertSame(['CREATE', 0], [$root->firstToken?->text, $root->firstToken?->offset]);
        self::assertSame(['', 19], [$root->lastToken?->text, $root->lastToken?->offset]);

        $command = $this->find($tree, $root, Rule::cmd__create_table_create_table_args);

        self::assertSame(['CREATE', ')'], [$command->firstToken?->text, $command->lastToken?->text]);
        self::assertNull($this->find($tree, $root, Rule::temp__)->firstToken);
    }

    #[DataProvider('statementSyntaxProvider')]
    public function testStatementSyntax(string $sql): void
    {
        self::assertSame(Rule::input__cmdlist, $this->parse($sql)->getRoot()->rule);
    }

    /** @return iterable<string, array{string}> */
    public static function statementSyntaxProvider(): iterable
    {
        yield 'keywords that fall back to identifiers' => ['CREATE TABLE key (rowid action)'];
        yield 'wildcard arguments' => ["CREATE VIRTUAL TABLE t USING m(a = 'b', c (d SELECT) e)"];
        yield 'operators of different precedence' => ['CREATE TABLE t (a DEFAULT (1 + 2 * 3))'];
        yield 'semicolon' => ['CREATE TABLE t (a);'];
        yield 'trailing comment' => ['CREATE TABLE t (a) -- x'];
        yield 'two statements' => ['CREATE TABLE t (a); CREATE TABLE u (b)'];
        yield 'no statement' => [''];
    }

    public function testDeeplyNestedStatement(): void
    {
        $tree = $this->parse('CREATE TABLE t (a' . str_repeat(' NOT NULL', 100_000) . ')');

        self::assertSame(Rule::input__cmdlist, $tree->getRoot()->rule);
    }

    public function testParseErrorAfterDeeplyNestedClauses(): void
    {
        $sql = 'CREATE TABLE t (a' . str_repeat(' NOT NULL', 100_000) . ',)';

        $this->expectException(ParseError::class);
        $this->parse($sql);
    }

    private function parse(string $sql): ParseTree
    {
        return (new ParserEngine())->parse($sql, (new Lexer())->tokenize($sql));
    }

    /**
     * Describes a node with one line per node, its child nodes indented under it. A line holds the rule of the node,
     * followed by the text of each of its tokens in quotes.
     */
    private function describe(ParseTree $tree, Node $node, string $indent = ''): string
    {
        $line = $indent . $node->rule->name;

        foreach ($tree->getTokens($node) as $token) {
            $line .= ' "' . $token->text . '"';
        }

        $lines = [$line];

        foreach ($tree->getNodes($node) as $child) {
            $lines[] = $this->describe($tree, $child, $indent . '    ');
        }

        return implode("\n", $lines);
    }

    private function find(ParseTree $tree, Node $node, Rule $rule): Node
    {
        $found = $this->findOrNull($tree, $node, $rule);

        if ($found === null) {
            self::fail('No node for rule ' . $rule->name);
        }

        return $found;
    }

    private function findOrNull(ParseTree $tree, Node $node, Rule $rule): ?Node
    {
        if ($node->rule === $rule) {
            return $node;
        }

        foreach ($tree->getNodes($node) as $child) {
            $found = $this->findOrNull($tree, $child, $rule);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
