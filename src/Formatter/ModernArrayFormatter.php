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
use InvalidArgumentException;

use function implode;
use function is_array;
use function preg_match;
use function preg_quote;
use function var_export;

/**
 * Modern PHP array formatter using var_export()
 *
 * Outputs configuration as modern PHP array syntax:
 * $config = ['key' => 'value'];
 *
 * This is the default formatter, maintaining backward compatibility
 * with the original PhpConfigFile behavior.
 *
 * LiteralCode values are written as-is, at the root and inside arrays. A
 * LiteralCode inside an array must not read from the root variable it is
 * part of ($conf = ['b' => $conf['z']]): the array literal is evaluated
 * before it is assigned, so the reference would see the previous value of
 * the variable. Such a value is rejected; use ClassicHordeFormatter for it.
 */
class ModernArrayFormatter implements ConfigFormatterInterface
{
    public function format(array $config): string
    {
        $output = '';
        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $this->assertNoSelfReference((string) $key, $value);
            }
            $output .= '$' . $key . ' = ' . $this->formatValue($value) . ";\n";
        }
        return $output;
    }

    private function formatValue(mixed $value): string
    {
        if ($value instanceof LiteralCode) {
            return $value->getCode();
        }
        if (is_array($value) && $this->containsLiteralCode($value)) {
            $formatted = [];
            foreach ($value as $key => $item) {
                $formatted[] = var_export($key, true) . ' => ' . $this->formatValue($item);
            }
            return '[' . implode(', ', $formatted) . ']';
        }

        return var_export($value, true);
    }

    /**
     * @param array<mixed> $value
     */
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

    /**
     * @param array<mixed> $value
     * @throws InvalidArgumentException If a nested LiteralCode reads from `$rootKey`
     */
    private function assertNoSelfReference(string $rootKey, array $value): void
    {
        foreach ($value as $item) {
            if (is_array($item)) {
                $this->assertNoSelfReference($rootKey, $item);
                continue;
            }
            if ($item instanceof LiteralCode
                && preg_match('/\$' . preg_quote($rootKey, '/') . '\s*\[/', $item->getCode())
            ) {
                throw new InvalidArgumentException(
                    "ModernArrayFormatter cannot write a LiteralCode inside \${$rootKey} that reads from \${$rootKey}: "
                    . $item->getCode() . '. Use ClassicHordeFormatter for self-referencing values.'
                );
            }
        }
    }
}
