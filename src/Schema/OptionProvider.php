<?php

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
