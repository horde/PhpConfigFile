<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final readonly class SourceSpan
{
    public function __construct(
        public int $start,
        public int $end,
    ) {}

    public function length(): int
    {
        return $this->end - $this->start;
    }
}
