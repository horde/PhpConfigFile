<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

/**
 * Editor tool which inserts text before or after a specific node in the syntax tree or append to the end.
 */
final readonly class InsertionPolicy
{
    private function __construct(
        public ?CstNode $anchor,
        public bool $before,
    ) {}

    public static function before(CstNode $anchor): self
    {
        return new self($anchor, true);
    }

    public static function after(CstNode $anchor): self
    {
        return new self($anchor, false);
    }

    public static function append(): self
    {
        return new self(null, false);
    }
}
