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
 * @deprecated use Schema namespace. Remove in FW 7.0
 */
interface LeafElement extends ConfigurationElement
{
    /**
     * Get the value of this leaf element.
     */
    public function getValue(): mixed;

    public function isLeaf(): true;

    /**
     * Set the value of this leaf element.
     *
     */
    public function setValue(null $value): void;

    /**
     * Convert the leaf element to a PHP value.
     *
     * @return mixed The PHP value representation of the leaf element.
     */
    public function toPhpValue(): mixed;

    /**
     * Check if the leaf element is serializable.
     *
     * @return bool True if the leaf element can be serialized, false otherwise.
     */
    public function isSerializable(): bool;
}
