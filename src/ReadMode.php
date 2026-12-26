<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 */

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
