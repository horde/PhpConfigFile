<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final readonly class EvaluationResult
{
    public function __construct(
        public bool $supported,
        public mixed $value = null,
    ) {}
}
