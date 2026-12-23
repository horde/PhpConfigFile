<?php

declare(strict_types=1);

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 */

namespace Horde\PhpConfigFile\Formatter;

use Horde\PhpConfigFile\ConfigFormatterInterface;
use Horde\PhpConfigFile\LiteralCode;

use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function var_export;

/**
 * Modern PHP array formatter using var_export()
 *
 * Outputs configuration as modern PHP array syntax:
 * $config = ['key' => 'value'];
 *
 * This is the default formatter, maintaining backward compatibility
 * with the original PhpConfigFile behavior.
 */
class ModernArrayFormatter implements ConfigFormatterInterface
{
    public function format(array $config): string
    {
        $output = '';
        foreach ($config as $key => $value) {
            $output .= '$' . $key . ' = ' . $this->formatValue($value) . ";\n";
        }
        return $output;
    }

    private function formatValue(mixed $value): string
    {
        if ($value instanceof LiteralCode) {
            return $value->getCode();
        }
        if (is_array($value)) {
            if (!$this->containsLiteralCode($value)) {
                return var_export($value, true);
            }
            $formatted = [];
            foreach ($value as $key => $item) {
                $formatted[] = var_export($key, true) . ' => ' . $this->formatValue($item);
            }
            return '[' . implode(', ', $formatted) . ']';
        }
        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            return var_export($value, true);
        }
        if (is_string($value)) {
            return var_export($value, true);
        }

        return var_export($value, true);
    }

    private function containsLiteralCode(array $value): bool
    {
        foreach ($value as $item) {
            if ($item instanceof LiteralCode
                || (is_array($item) && $this->containsLiteralCode($item))) {
                return true;
            }
        }

        return false;
    }
}
