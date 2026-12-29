<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final readonly class ArrayLiteralNode implements CstNode
{
    /**
     * @param list<ArrayEntryNode> $entries
     */
    public function __construct(
        private SourceSpan $span,
        public string $syntax,
        public array $entries,
    ) {}

    public function span(): SourceSpan
    {
        return $this->span;
    }
}
