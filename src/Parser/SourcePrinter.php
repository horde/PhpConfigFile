<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final class SourcePrinter
{
    /**
     * @param list<TextEdit> $edits
     */
    public function print(SyntaxTree $tree, array $edits = []): string
    {
        if ($edits === []) {
            return $tree->source->value();
        }

        return (new SourceEditor())->apply($tree->source, $edits)->value();
    }

    public function printNode(SyntaxTree $tree, CstNode $node, string $replacement): string
    {
        return $this->print($tree, [
            TextEdit::replace($node->span(), $replacement),
        ]);
    }

    /**
     * @param list<array{0:CstNode,1:string}> $replacements
     */
    public function printNodes(SyntaxTree $tree, array $replacements): string
    {
        $edits = [];
        foreach ($replacements as [$node, $replacement]) {
            $edits[] = TextEdit::replace($node->span(), $replacement);
        }

        return $this->print($tree, $edits);
    }
}
