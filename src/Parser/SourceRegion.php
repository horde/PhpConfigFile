<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final readonly class SourceRegion
{
    public function __construct(
        public string $name,
        public SourceSpan $span,
    ) {}

    public function text(SourceText $source): string
    {
        return $source->slice($this->span->start, $this->span->end);
    }
}
