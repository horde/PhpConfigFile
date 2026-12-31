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

use InvalidArgumentException;

/**
 * @deprecated Use Schema namespace. Will be removed in FW 7.0
 */
trait LeafElementTrait
{
    private ?ParentElement $parent = null;
    private string $name;

    public function getName(): string
    {
        return $this->name;
    }

    public function isLeaf(): true
    {
        // Parent elements are non-leaf elements. They can contain other elements.
        return true;
    }

    public function isRoot(): false
    {
        // We define the root element as not a leaf, even when it doesn't have any children.
        return false;
    }

    public function getParent(): ?ParentElement
    {
        // Parent elements do not have a parent in the same way leaf elements do.
        return $this->parent;
    }

    public function toPhpValue(): mixed
    {
        // Parent elements do not have a direct PHP value representation. They are collections of child elements.
        $elements = [];
        foreach ($this->children as $child) {
            if ($child->isSerializable()) {
                $elements[$child->getName()] = $child->toPhpValue();
            }
        }
        return $elements;
    }
}
