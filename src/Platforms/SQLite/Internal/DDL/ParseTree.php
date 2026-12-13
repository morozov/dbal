<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

use function spl_object_id;

/**
 * A parse tree. No node refers to another, so PHP releases a tree without recursion.
 *
 * @internal
 */
final readonly class ParseTree
{
    /**
     * @param array<int, list<Node>>  $nodes  The reductions of the nonterminals of each node's rule, in rule order,
     *                                        keyed by the ID of the node.
     * @param array<int, list<Token>> $tokens The tokens of the terminals of each node's rule, in rule order, keyed by
     *                                        the ID of the node.
     */
    public function __construct(private Node $root, private array $nodes, private array $tokens)
    {
    }

    public function getRoot(): Node
    {
        return $this->root;
    }

    /**
     * Returns the reductions of the nonterminals of a node's rule, in rule order.
     *
     * @return list<Node>
     */
    public function getNodes(Node $node): array
    {
        return $this->nodes[spl_object_id($node)];
    }

    /**
     * Returns the tokens of the terminals of a node's rule, in rule order.
     *
     * @return list<Token>
     */
    public function getTokens(Node $node): array
    {
        return $this->tokens[spl_object_id($node)];
    }
}
