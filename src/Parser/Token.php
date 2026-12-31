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

use PhpToken;

/**
 * Represents a single PHP token in the parser.
 */
final readonly class Token
{
    public function __construct(
        public int $id,
        public string $text,
        public int $line,
        public int $start,
    ) {}

    public static function fromPhpToken(PhpToken $token, ?int $start = null): self
    {
        return new self(
            id: $token->id,
            text: $token->text,
            line: $token->line,
            start: $start ?? $token->pos,
        );
    }

    public function span(): SourceSpan
    {
        return new SourceSpan($this->start, $this->start + strlen($this->text));
    }

    public function isTrivia(): bool
    {
        return in_array($this->id, [
            T_WHITESPACE,
            T_COMMENT,
            T_DOC_COMMENT,
            T_INLINE_HTML,
            T_OPEN_TAG,
            T_OPEN_TAG_WITH_ECHO,
            T_CLOSE_TAG,
        ], true);
    }
}
