<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final readonly class AssignmentNode implements CstNode
{
    public function __construct(
        private SourceSpan $span,
        public string $variable,
        public string $operator,
        public SourceSpan $targetSpan,
        public SourceSpan $expressionSpan,
        public TargetPathNode $target,
        public ?ArrayLiteralNode $arrayLiteral = null,
        public ?ExpressionNode $expression = null,
    ) {}

    public function span(): SourceSpan
    {
        return $this->span;
    }
}
