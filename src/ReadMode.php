<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile;
/**
 * Read Modes for PhpConfigFile:
 *
 * - EffectiveValue: The value and type PHP sees when loading the file as php code at runtime
 * - LiteralCode: Preserve expressions, literal variables, ternaries, octals etc as-is.
 */
enum ReadMode
{
    case EffectiveValue;
    case LiteralCode;
}
