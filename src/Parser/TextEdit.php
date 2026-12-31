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
/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

namespace Horde\PhpConfigFile\Parser;

/**
 * OO representation of a text edit operation on a source file.
 */
final readonly class TextEdit
{
    public function __construct(
        public SourceSpan $span,
        public string $replacement,
    ) {}

    public static function replace(SourceSpan $span, string $replacement): self
    {
        return new self($span, $replacement);
    }

    public static function insert(int $offset, string $text): self
    {
        return new self(new SourceSpan($offset, $offset), $text);
    }

    public static function delete(SourceSpan $span): self
    {
        return new self($span, '');
    }
}
