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
 * Supplies options which are only known at runtime.
 *
 * A schema names a source in PropertyMetadata::$optionsSource. The application
 * embedding this library decides what the source name means.
 */
interface OptionProvider
{
    /**
     * @return array<int|string, string>|null Value => label pairs, or null if
     *                                        the source cannot be resolved.
     */
    public function getOptions(string $source): ?array;
}
