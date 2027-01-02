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

namespace Horde\PhpConfigFile\Schema;

/**
 * Dynamically supplies options at runtime.
 *
 * Use this for plugin-provided options or options which depend on other system configuration.
 * 
 * A schema names a source in PropertyMetadata::$optionsSource. The application
 * embedding this library decides what the source name means.
 */
interface OptionProvider
{
    /**
     * Provide option keys and labels
     * 
     * Use null if the source is temporarily unavailable.
     * 
     * @return array<int|string, mixed>|null Value => label pairs.
     */
    public function getOptions(string $source): ?array;
}
