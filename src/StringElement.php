<?php


/**
 * Copyright 2025-2026 The Horde Project (https://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL-2.1-only). If you
 * did not receive this file, see https://www.horde.org/licenses/lgpl21.
 *
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  https://www.horde.org/licenses/lgpl21 LGPL-2.1-only
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile;

use Stringable;

/**
 * Model a string element in a configuration php file.
 *
 * @deprecated: Will be removed in FW 7.0 release. Use Schema namespace instead.
 */
class StringElement implements LeafElement
{
    use LeafElementTrait;
    private string $value;

    public function __construct(ParentElement $parent, string $name, string|Stringable $value = '')
    {
        $this->value = $value;
        $this->name = $name;
        $this->parent = $parent;
    }

    public function getValue(): string
    {
        return $this->value;
    }
    public function setValue(string|Stringable|null $value): void
    {
        if ($value instanceof Stringable) {
            $value = (string) $value; // Convert Stringable to string
        }
        $this->value = $value;
    }

    public function getAllowedTypes(): array
    {
        return ['string', Stringable::class, 'null'];
    }

    public function toPhpValue(): string
    {
        return $this->value;
    }

    public function isSerializable(): bool
    {
        return true; // String elements can always be serialized.
    }
}
