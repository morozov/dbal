<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;

use function strcspn;
use function substr;

/**
 * Reads the definition of a table from the CREATE TABLE statement SQLite stores for it.
 *
 * @internal
 */
final readonly class Parser
{
    private Lexer $lexer;

    private ParserEngine $engine;

    public function __construct()
    {
        $this->lexer  = new Lexer();
        $this->engine = new ParserEngine();
    }

    /**
     * Reads the statement up to its first NUL byte, as SQLite does.
     *
     * @throws ParseError If the statement isn't exactly one CREATE TABLE statement with a column list and valid
     *                    syntax. It is also thrown for a constraint on an expression or on a name that isn't a column
     *                    of the table, and for an empty collation name.
     */
    public function parseCreateTable(string $sql): TableDefinition
    {
        $sql    = substr($sql, 0, strcspn($sql, "\0"));
        $tokens = $this->lexer->tokenize($sql);

        return (new Mapper($sql, $tokens, $this->engine->parse($sql, $tokens)))->map();
    }
}
