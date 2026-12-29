<?php
/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser\Semantic;

use Horde\PhpConfigFile\Parser\ArrayLiteralNode;
use Horde\PhpConfigFile\Parser\ArrayLiteralParser;
use Horde\PhpConfigFile\Parser\SourceText;
use Horde\PhpConfigFile\Parser\SyntaxTree;
use Horde\PhpConfigFile\Parser\TokenBuffer;

final class AssignmentIndex
{
    /**
     * @return list<AssignmentInfo>
     */
    public function forVariable(SyntaxTree $tree, string $variable): array
    {
        $result = [];
        foreach ($tree->assignments($variable) as $assignment) {
            $path = [];
            $supported = true;
            foreach ($assignment->target->subscripts as $subscript) {
                if ($subscript->append || $subscript->literalKey === null) {
                    $supported = false;
                    break;
                }
                $path[] = $subscript->literalKey;
            }

            $result[] = new AssignmentInfo(
                node: $assignment,
                literalPath: $supported ? $path : null,
            );
        }

        return $result;
    }

    /**
     * Classify assignments usable by literal-mode consumers.
     *
     * @return list<array{path: list<string|int>, code: string, literal: bool}>
     */
    public function literalAssignments(SyntaxTree $tree, string $variable): array
    {
        $definedVariables = [];
        foreach ($tree->assignments() as $assignment) {
            $definedVariables[$assignment->variable] = true;
        }

        $assignments = [];
        foreach ($this->forVariable($tree, $variable) as $info) {
            $assignment = $info->node;
            if ($info->literalPath === null || $assignment->operator !== '=') {
                $assignments[] = [
                    'path' => $info->literalPath ?? [],
                    'code' => '',
                    'literal' => false,
                ];
                continue;
            }
            if ($assignment->arrayLiteral !== null) {
                $assignments = [
                    ...$assignments,
                    ...$this->arrayAssignments($tree, $assignment->arrayLiteral, $info->literalPath),
                ];
                continue;
            }

            $code = $tree->text($assignment->expressionSpan);
            $assignments[] = [
                'path' => $info->literalPath,
                'code' => $code,
                'literal' => $this->isLiteralExpression($code, $variable, $definedVariables),
            ];
        }

        foreach ($assignments as &$assignment) {
            if (!$assignment['literal']) {
                continue;
            }
            $assignment['literal'] = $this->usesSupportedVariables(
                $assignment['code'],
                $variable,
                $definedVariables,
            );
        }
        unset($assignment);

        foreach ($assignments as $index => &$assignment) {
            if ($assignment['literal']
                && $this->pathIsAssignedElsewhere($assignments, $index)
            ) {
                $assignment['literal'] = false;
            }
            if ($assignment['literal']
                && $this->hasCyclicDependency($assignments, $index, $variable)
            ) {
                $assignment['literal'] = false;
            }
        }
        unset($assignment);

        return $assignments;
    }

    private function pathIsAssignedElsewhere(array $assignments, int $current): bool
    {
        foreach ($assignments as $index => $assignment) {
            if ($index !== $current && $this->pathsOverlap($assignments[$current]['path'], $assignment['path'])) {
                return true;
            }
        }
        return false;
    }

    private function pathsOverlap(array $left, array $right): bool
    {
        foreach (array_slice($left, 0, min(count($left), count($right))) as $index => $key) {
            if ($key !== $right[$index]) {
                return false;
            }
        }
        return true;
    }

    private function hasCyclicDependency(array $assignments, int $current, string $variable): bool
    {
        $root = $assignments[$current]['path'][0] ?? null;
        if (!is_string($root)) {
            return false;
        }
        foreach ($this->dependencyRoots($assignments[$current]['code'], $variable) as $dependency) {
            foreach ($assignments as $index => $assignment) {
                if ($index === $current || !$assignment['literal']) {
                    continue;
                }
                if (($assignment['path'][0] ?? null) === $dependency
                    && in_array($root, $this->dependencyRoots($assignment['code'], $variable), true)
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<string> */
    private function dependencyRoots(string $expression, string $variable): array
    {
        preg_match_all(
            '/\$' . preg_quote($variable, '/') . '\s*\[\s*([\'"])([^\'"]+)\1/',
            $expression,
            $matches,
        );
        return array_values(array_unique($matches[2] ?? []));
    }

    /**
     * @return list<array{path: list<string|int>, code: string, literal: bool}>
     */
    private function arrayAssignments(
        SyntaxTree $tree,
        ArrayLiteralNode $array,
        array $prefix,
    ): array {
        $result = [];
        $nextIndex = 0;
        foreach ($array->entries as $entry) {
            if ($entry->valueSpan === null) {
                continue;
            }
            $key = $entry->keySpan === null
                ? $nextIndex
                : $this->parseArrayKey($tree->text($entry->keySpan));
            if ($key === null) {
                continue;
            }
            $nextIndex = is_int($key) ? $key + 1 : $nextIndex + 1;
            $value = $tree->text($entry->valueSpan);
            $nested = (new ArrayLiteralParser())->parseSource($value);
            $path = [...$prefix, $key];
            if ($nested !== null) {
                $result = [
                    ...$result,
                    ...$this->arrayAssignments(
                        new SyntaxTree(new SourceText($value), TokenBuffer::tokenize($value), [], []),
                        $nested,
                        $path,
                    ),
                ];
                continue;
            }
            $result[] = [
                'path' => $path,
                'code' => $value,
                'literal' => $this->isLiteralExpression($value, '', []),
            ];
        }

        return $result;
    }

    private function parseArrayKey(string $key): string|int|null
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        if (($key[0] === "'" && substr($key, -1) === "'")
            || ($key[0] === '"' && substr($key, -1) === '"')) {
            return stripcslashes(substr($key, 1, -1));
        }
        return preg_match('/^-?\d+$/', $key) ? (int) $key : null;
    }

    private function isLiteralExpression(string $expression, string $variable, array $defined): bool
    {
        if (preg_match('/^(?:\[\s*.*\s*\]|array\s*\(.*\))$/is', $expression)
            || preg_match('/^(true|false|null)$/i', $expression)
            || (preg_match('/^[+-]?(?:\d+|\d*\.\d+)$/', $expression)
                && !preg_match('/^0\d+$/', ltrim($expression, '+-')))
        ) {
            return false;
        }
        $tokens = array_values(array_filter(
            TokenBuffer::tokenize($expression)->all(),
            static fn ($token): bool => !$token->isTrivia(),
        ));
        if (count($tokens) === 1 && $tokens[0]->id === T_CONSTANT_ENCAPSED_STRING) {
            return false;
        }
        return $this->usesSupportedVariables($expression, $variable, $defined);
    }

    private function usesSupportedVariables(string $expression, string $variable, array $defined): bool
    {
        foreach (TokenBuffer::tokenize($expression)->all() as $token) {
            if ($token->id !== T_VARIABLE) {
                continue;
            }
            $name = substr($token->text, 1);
            if ($name !== $variable && !str_starts_with($name, '_')) {
                return false;
            }
        }
        return true;
    }
}
