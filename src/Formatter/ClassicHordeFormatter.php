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
use Horde\PhpConfigFile\Parser\SyntaxTree;
use Horde\PhpConfigFile\Parser\InsertionPolicy;
use InvalidArgumentException;

use function is_array;
use function is_bool;
use function is_int;
use function is_float;
use function is_string;
use function addslashes;
use function array_shift;
use function array_keys;
use function get_debug_type;
use function preg_match_all;
use function str_replace;
use function var_export;

/**
 * Classic Horde config formatter
 *
 * Outputs configuration in classic Horde format:
 * $conf['key1']['key2'] = 'value';
 * $conf['key1']['key3'] = 'value';
 * $conf['key2']['key4']['key5'] = 'value';
 *
 * Features:
 * - Alphabetical key sorting for deterministic output
 * - Numeric keys are unquoted: $var[0] not $var['0']
 * - LiteralCode support for keeping constants and expressions as-is
 * - Empty arrays produce empty array assignments ( $var['foo']['bar'] = []; )
 * - Only scalar values and LiteralCode supported at leaf level
 */
class ClassicHordeFormatter implements ConfigFormatterInterface
{
    /**
     * Update an existing classic source while preserving untouched bytes.
     *
     * @param array<string, mixed> $config
     * @param list<list<string|int>> $removedPaths
     */
    public function formatSource(
        SyntaxTree $tree,
        array $config,
        string $variable = 'conf',
        ?InsertionPolicy $insertionPolicy = null,
        array $removedPaths = [],
    ): string {
        return (new ClassicHordeSourceWriter($this))->write(
            $tree,
            $config,
            $variable,
            $insertionPolicy,
            $removedPaths,
        );
    }

    public function format(array $config): string
    {
        // Sort root keys alphabetically
        ksort($config);

        $output = '';
        foreach ($config as $rootKey => $value) {
            $output .= $this->formatValue($rootKey, [], $value);
        }
        return $output;
    }

    /**
     * Recursively format a value into classic Horde notation
     *
     * @param string|int $currentKey Current key being processed
     * @param array<string|int> $keyPath Path of keys leading to this point
     * @param mixed $value Value to format
     * @return string Formatted PHP code lines
     */
    private function formatValue(string|int $currentKey, array $keyPath, mixed $value): string
    {
        $keyPath[] = $currentKey;

        if (is_array($value)) {
            // Sort keys alphabetically for deterministic output
            $keys = $this->orderedKeys($value);

            if ($value === []) {
                return $this->formatLeafAssignment($keyPath, []);
            }

            // Recursively process nested arrays
            $output = '';
            foreach ($keys as $subKey) {
                $output .= $this->formatValue($subKey, $keyPath, $value[$subKey]);
            }
            return $output;
        }

        // Leaf value - generate assignment statement
        return $this->formatLeafAssignment($keyPath, $value);
    }

    /**
     * Format a leaf assignment: $var['key1'][2]['key3'] = value;
     *
     * @param array<string|int> $keyPath Full path of keys
     * @param mixed $value Leaf value (scalar or LiteralCode)
     * @return string Formatted assignment statement
     */
    private function formatLeafAssignment(array $keyPath, mixed $value): string
    {
        // Build $var['key1'][2]['key3'] like structure
        $varPath = '$' . array_shift($keyPath);
        foreach ($keyPath as $key) {
            if (is_int($key)) {
                // Numeric keys unquoted
                $varPath .= "[{$key}]";
            } else {
                // String keys quoted and escaped
                $varPath .= "['" . addslashes((string) $key) . "']";
            }
        }

        // Format value based on type
        $formattedValue = $this->formatScalar($value);

        return "{$varPath} = {$formattedValue};\n";
    }

    /**
     * @param array<mixed> $value
     * @return list<string|int>
     */
    private function orderedKeys(array $value): array
    {
        $keys = array_keys($value);
        usort($keys, static fn(string|int $left, string|int $right): int => $left <=> $right);
        $dependencies = [];

        foreach ($value as $key => $item) {
            if (!$item instanceof LiteralCode) {
                continue;
            }
            preg_match_all(
                '/\$conf\s*\[\s*([\'"])([^\'"]+)\1\s*\]/',
                $item->getCode(),
                $matches
            );
            foreach ($matches[2] as $dependency) {
                if (array_key_exists($dependency, $value) && $dependency !== $key) {
                    $dependencies[$key][] = $dependency;
                }
            }
        }

        $ordered = [];
        $visiting = [];
        $visited = [];
        $visit = function (string|int $key) use (&$visit, &$ordered, &$visiting, &$visited, $dependencies): void {
            if (isset($visited[$key]) || isset($visiting[$key])) {
                return;
            }
            $visiting[$key] = true;
            foreach ($dependencies[$key] ?? [] as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$key]);
            $visited[$key] = true;
            $ordered[] = $key;
        };
        foreach ($keys as $key) {
            $visit($key);
        }

        return $ordered;
    }

    /**
     * Format a scalar value for PHP output
     *
     * @param mixed $value Value to format
     * @return string Formatted value representation
     * @throws InvalidArgumentException If value is not scalar or LiteralCode
     */
    private function formatScalar(mixed $value): string
    {
        // Handle literal code expressions
        if ($value instanceof LiteralCode) {
            return $value->getCode();
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return var_export($value, true);
        }
        if (is_string($value)) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }
        if ($value === null) {
            return 'null';
        }
        if (is_array($value) && $value === []) {
            return '[]';
        }

        // Reject non-scalar values
        throw new InvalidArgumentException(
            'Only scalar values and LiteralCode are supported. Got: ' . get_debug_type($value)
        );
    }
}
