<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final readonly class ExpressionNode implements CstNode
{
    /**
     * @param list<ExpressionNode> $children
     */
    public function __construct(
        private SourceSpan $span,
        public string $kind,
        public ?string $operator = null,
        public array $children = [],
    ) {}

    public function span(): SourceSpan
    {
        return $this->span;
    }
}
