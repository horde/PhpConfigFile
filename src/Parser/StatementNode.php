<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

/**
 * CST node representing a statement in the parser.
 */
final readonly class StatementNode implements CstNode
{
    /**
     * @param list<Token> $tokens
     */
    public function __construct(
        private SourceSpan $span,
        private SourceSpan $fullSpan,
        private array $tokens,
        public bool $terminated,
        public ?AssignmentNode $assignment = null,
    ) {}

    public function span(): SourceSpan
    {
        return $this->span;
    }

    public function fullSpan(): SourceSpan
    {
        return $this->fullSpan;
    }

    /**
     * @return list<Token>
     */
    public function tokens(): array
    {
        return $this->tokens;
    }
}
