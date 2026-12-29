<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile;

/**
 * Read Modes for PhpConfigFile:
 *
 * - EffectiveValue: The value and type PHP sees when loading the file as php code at runtime - faster
 * - LiteralCode: Preserve expressions, literal variables, ternaries, octals etc as-is. This is much slower.
 */
enum ReadMode
{
    case EffectiveValue;
    case LiteralCode;
}
