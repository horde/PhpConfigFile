<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final class SyntaxWalker
{
    /**
     * Visit every CST node in source order.
     *
     * @param callable(CstNode): void $visitor
     */
    public function walk(SyntaxTree $tree, callable $visitor): void
    {
        foreach ($tree->statements as $statement) {
            $this->visit($statement, $visitor);
        }
    }

    /**
     * @param callable(CstNode): bool $predicate
     * @return list<CstNode>
     */
    public function find(SyntaxTree $tree, callable $predicate): array
    {
        $matches = [];
        $this->walk($tree, function (CstNode $node) use (&$matches, $predicate): void {
            if ($predicate($node)) {
                $matches[] = $node;
            }
        });

        return $matches;
    }

    /**
     * @param callable(CstNode): void $visitor
     */
    private function visit(CstNode $node, callable $visitor): void
    {
        $visitor($node);

        if ($node instanceof StatementNode && $node->assignment !== null) {
            $this->visit($node->assignment, $visitor);
            $this->visit($node->assignment->target, $visitor);
            foreach ($node->assignment->target->subscripts as $subscript) {
                $this->visit($subscript, $visitor);
            }
            if ($node->assignment->expression !== null) {
                $this->visit($node->assignment->expression, $visitor);
            }
            if ($node->assignment->arrayLiteral !== null) {
                $this->visit($node->assignment->arrayLiteral, $visitor);
            }
        }

        if ($node instanceof ExpressionNode) {
            foreach ($node->children as $child) {
                $this->visit($child, $visitor);
            }
        }

        if ($node instanceof ArrayLiteralNode) {
            foreach ($node->entries as $entry) {
                $this->visit($entry, $visitor);
            }
        }
    }
}
