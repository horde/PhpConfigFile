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
 * CST node representing a target subscript in the parser.
 */
final readonly class TargetSubscriptNode implements CstNode
{
    public function __construct(
        private SourceSpan $span,
        public ?SourceSpan $expressionSpan,
        public string|int|null $literalKey,
        public bool $append,
    ) {}

    public function span(): SourceSpan
    {
        return $this->span;
    }
}
