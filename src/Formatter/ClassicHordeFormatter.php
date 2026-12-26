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
use Horde\PhpConfigFile\LiteralAssignmentScanner;
use Horde\PhpConfigFile\LiteralCode;
use InvalidArgumentException;

use function addslashes;
use function array_keys;
use function array_shift;
use function array_slice;
use function get_debug_type;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function ksort;
use function preg_match_all;
use function preg_quote;
use function preg_replace_callback;
use function str_replace;
use function stripcslashes;
use function substr;
use function usort;
use function var_export;

/**
 * Classic Horde config formatter
 *
 * Outputs configuration in classic Horde format:
 * $conf['key1']['key2'] = 'value';
 *
 * Features:
 * - Alphabetical key sorting for deterministic output
 * - A LiteralCode value that references another key of the same root
 *   variable ($conf['b'] = $conf['z'] . '/x') is written after that key
 * - Numeric keys unquoted: $var[0] not $var['0']
 * - LiteralCode support for constants and expressions
 * - Empty arrays below the root produce empty array assignments
 *   ( $var['foo']['bar'] = []; ); an empty root array produces no output
 * - Only scalar values and LiteralCode supported at leaf level
 */
class ClassicHordeFormatter implements ConfigFormatterInterface
{
    public function format(array $config): string
    {
        // Sort root keys alphabetically
        ksort($config);

        $output = '';
        foreach ($config as $rootKey => $value) {
            if ($value === []) {
                continue;
            }
            $leaves = [];
            $this->collectLeaves([$rootKey], $value, $leaves);
            foreach ($this->orderLeaves((string) $rootKey, $leaves) as $leaf) {
                $output .= $this->formatLeafAssignment($leaf['path'], $leaf['value']);
            }
        }
        return $output;
    }

    /**
     * Flatten a value into leaf assignments, keys sorted at every level.
     *
     * @param list<string|int> $keyPath Path of keys leading to this value
     * @param mixed $value Value to flatten
     * @param list<array{path: list<string|int>, value: mixed}> $leaves Collected leaves
     */
    private function collectLeaves(array $keyPath, mixed $value, array &$leaves): void
    {
        if (is_array($value) && $value !== []) {
            $keys = array_keys($value);
            usort($keys, static fn(string|int $left, string|int $right): int => $left <=> $right);
            foreach ($keys as $subKey) {
                $this->collectLeaves([...$keyPath, $subKey], $value[$subKey], $leaves);
            }
            return;
        }

        $leaves[] = ['path' => $keyPath, 'value' => $value];
    }

    /**
     * Order leaves so that a LiteralCode leaf follows every leaf it references.
     *
     * References are detected as `$root['key']['key2']` inside the code. A
     * reference to a key matches every leaf at, below or above that key path.
     * Leaves without dependencies keep their sorted position.
     *
     * @param list<array{path: list<string|int>, value: mixed}> $leaves
     * @return list<array{path: list<string|int>, value: mixed}>
     */
    private function orderLeaves(string $rootKey, array $leaves): array
    {
        $dependencies = [];
        foreach ($leaves as $index => $leaf) {
            if (!$leaf['value'] instanceof LiteralCode) {
                continue;
            }
            foreach ($this->referencedPaths($rootKey, $leaf['value']->getCode()) as $reference) {
                foreach ($leaves as $otherIndex => $other) {
                    if ($otherIndex !== $index
                        && LiteralAssignmentScanner::pathsOverlap($reference, array_slice($other['path'], 1))
                    ) {
                        $dependencies[$index][] = $otherIndex;
                    }
                }
            }
        }
        if ($dependencies === []) {
            return $leaves;
        }

        $ordered = [];
        $visiting = [];
        $visited = [];
        $visit = function (int $index) use (&$visit, &$ordered, &$visiting, &$visited, $dependencies, $leaves): void {
            if (isset($visited[$index]) || isset($visiting[$index])) {
                return;
            }
            $visiting[$index] = true;
            foreach ($dependencies[$index] ?? [] as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$index]);
            $visited[$index] = true;
            $ordered[] = $leaves[$index];
        };
        foreach (array_keys($leaves) as $index) {
            $visit($index);
        }

        return $ordered;
    }

    /**
     * Extract the key paths a piece of code reads from `$root[...]`.
     *
     * @return list<list<string|int>>
     */
    private function referencedPaths(string $rootKey, string $code): array
    {
        $key = '(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|\d+)';
        preg_match_all(
            '/\$' . preg_quote($rootKey, '/') . '((?:\s*\[\s*' . $key . '\s*\])+)/',
            $code,
            $matches
        );

        $paths = [];
        foreach ($matches[1] as $brackets) {
            preg_match_all('/\[\s*(' . $key . ')\s*\]/', $brackets, $keys);
            $path = [];
            foreach ($keys[1] as $rawKey) {
                $path[] = $this->decodeKey($rawKey);
            }
            $paths[] = $path;
        }

        return $paths;
    }

    private function decodeKey(string $rawKey): string|int
    {
        if ($rawKey[0] === "'") {
            return (string) preg_replace_callback(
                '/\\\\([\\\\\'])/',
                static fn(array $match): string => $match[1],
                substr($rawKey, 1, -1)
            );
        }
        if ($rawKey[0] === '"') {
            return stripcslashes(substr($rawKey, 1, -1));
        }

        return (int) $rawKey;
    }

    /**
     * Format a leaf assignment: $var['key1'][2]['key3'] = value;
     *
     * @param list<string|int> $keyPath Full path of keys
     * @param mixed $value Leaf value (scalar, empty array or LiteralCode)
     * @return string Formatted assignment statement
     */
    private function formatLeafAssignment(array $keyPath, mixed $value): string
    {
        // Build $var['key1'][2]['key3']...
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
        if ($value === []) {
            return '[]';
        }

        // Reject non-scalar values
        throw new InvalidArgumentException(
            'Only scalar values and LiteralCode are supported. Got: ' . get_debug_type($value)
        );
    }
}
