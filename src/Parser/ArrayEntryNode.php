<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final readonly class ArrayEntryNode implements CstNode
{
    public function __construct(
        private SourceSpan $span,
        public ?SourceSpan $keySpan,
        public ?SourceSpan $valueSpan,
    ) {}

    public function span(): SourceSpan
    {
        return $this->span;
    }
}
