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
 * ConfigurationSchema root class for Horde PhpConfigFile.
 *
 * This is the root element of an OO configuration schema for Horde PhpConfigFile.
 * The design evolved from the config xml files used in Horde 3 to 6.
 *
 * @deprecated Superseded by classes in Schema namespace. Will be removed in 7.0
 */
interface ConfigurationElement
{
    /**
     * Determine if this element is the root element.
     *
     * @return bool true is the root element, false is everything else.
     */
    public function isRoot(): bool;
    /**
     * Null if this is the root element. All other elements return the parent element.
     */
    public function getParent(): ?ConfigurationElement;

    /**
     * The name of the element, e.g. 'database', 'cache', 'session'.
     *
     * This is used to identify the element in the configuration file.
     * It is also the parent key for child elements in a non-leaf element.
     */
    public function getName(): string;
    /**
     * Leaf elements render to an atomic PHP value (boolean, integer, float, string or null).
     */
    public function isLeaf(): bool;

    /**
     * Will this serialize to a line in the config file?
     *
     * @return bool true if renders, false for display-only elements..
     */
    public function isSerializable(): bool;
    /**
     * Render the element to a boolean, integer, float, string or null value or a hash-like array of sub values.
     */
    public function toPhpValue(): mixed;
}
