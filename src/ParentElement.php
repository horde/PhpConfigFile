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

/**
 * @deprecated Use schema namespace. Will be removed in FW 7.0
 */
interface ParentElement extends ConfigurationElement
{
    /**
     * Get the child elements of this parent element.
     *
     * @return ConfigurationElement[] An array of child elements.
     */
    public function getChildren(): array;

    /**
     * Add a child element to this parent element.
     *
     * @param ConfigurationElement $child The child element to add.
     */
    public function addChild(ConfigurationElement $child): void;
    public function addChildren(ConfigurationElement ...$children): void;
    public function isLeaf(): false;

    /**
     * Remove a child element from this parent element.
     *
     * @param ConfigurationElement $child The child element to remove.
     */
    public function removeChild(ConfigurationElement $child): void;
}
