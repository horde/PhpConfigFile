<?php


/**
 * Copyright 2026 The Horde Project (https://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL-2.1-only). If you
 * did not receive this file, see https://www.horde.org/licenses/lgpl21.
 *
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  https://www.horde.org/licenses/lgpl21 LGPL-2.1-only
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

use InvalidArgumentException;

final readonly class SourceText
{
    public function __construct(
        private string $value,
    ) {}

    public function value(): string
    {
        return $this->value;
    }

    public function length(): int
    {
        return strlen($this->value);
    }

    public function slice(int $start, ?int $end = null): string
    {
        if ($start < 0 || $start > $this->length()) {
            throw new InvalidArgumentException('Source start is outside the source text.');
        }

        $end ??= $this->length();
        if ($end < $start || $end > $this->length()) {
            throw new InvalidArgumentException('Source end is outside the source text.');
        }

        return substr($this->value, $start, $end - $start);
    }
}
