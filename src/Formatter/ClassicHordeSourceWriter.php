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

namespace Horde\PhpConfigFile\Formatter;

use Horde\PhpConfigFile\LiteralCode;
use Horde\PhpConfigFile\Parser\InsertionPolicy;
use Horde\PhpConfigFile\Parser\Semantic\AssignmentIndex;
use Horde\PhpConfigFile\Parser\SourcePrinter;
use Horde\PhpConfigFile\Parser\SyntaxTree;
use Horde\PhpConfigFile\Parser\TextEdit;

use function is_array;
use function is_int;
use function is_string;
use function json_encode;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function var_export;

/**
 * Updates classic Horde assignments while preserving the original source.
 */
final class ClassicHordeSourceWriter
{
    private ClassicHordeFormatter $formatter;

    public function __construct(?ClassicHordeFormatter $formatter = null)
    {
        $this->formatter = $formatter ?? new ClassicHordeFormatter();
    }

    /**
     * @param array<string, mixed> $config
     * @param list<list<string|int>> $removedPaths
     */
    public function write(
        SyntaxTree $tree,
        array $config,
        string $variable = 'conf',
        ?InsertionPolicy $insertionPolicy = null,
        array $removedPaths = [],
    ): string {
        $values = $config[$variable] ?? $config;
        if (!is_array($values)) {
            return $tree->source->value();
        }

        $leaves = [];
        $this->flatten($values, [], $leaves);
        $index = (new AssignmentIndex())->forVariable($tree, $variable);
        $edits = [];
        $written = [];
        foreach ($index as $info) {
            $path = $info->literalPath;
            if ($path === null) {
                continue;
            }
            if ($this->overlapsRemovedPath($path, $removedPaths)) {
                $edits[] = TextEdit::delete($info->node->span());
                continue;
            }
            $id = $this->pathId($path);
            if (!isset($leaves[$id])) {
                continue;
            }
            $edits[] = TextEdit::replace(
                $info->node->expressionSpan,
                $this->formatValue($leaves[$id]['value']),
            );
            $written[$id] = true;
        }

        $missing = [];
        foreach ($leaves as $id => $value) {
            if (!isset($written[$id])) {
                $missing[$id] = $value;
            }
        }
        if ($missing === []) {
            return (new SourcePrinter())->print($tree, $edits);
        }

        $suffix = $this->formatter->format([$variable => $this->unflatten($missing)]);
        $policy = $insertionPolicy ?? InsertionPolicy::append();
        $offset = $policy->anchor === null
            ? $tree->source->length()
            : ($policy->before ? $policy->anchor->span()->start : $policy->anchor->span()->end);
        $source = $tree->source->value();
        $prefix = $offset > 0 && !str_ends_with(substr($source, 0, $offset), "\n") ? "\n" : '';
        if ($offset < strlen($source)
            && str_starts_with(substr($source, $offset), "\n")
            && str_ends_with($suffix, "\n")
        ) {
            $suffix = substr($suffix, 0, -1);
        }
        $suffixSeparator = $offset < strlen($source)
            && !str_ends_with($suffix, "\n")
            && !str_starts_with(substr($source, $offset), "\n") ? "\n" : '';
        $edits[] = TextEdit::insert($offset, $prefix . $suffix . $suffixSeparator);

        return (new SourcePrinter())->print($tree, $edits);
    }

    /**
     * @param array<string|int, mixed> $values
     * @param list<string|int> $prefix
     * @param array<string, array{path:list<string|int>, value:mixed}> $leaves
     */
    private function flatten(array $values, array $prefix, array &$leaves): void
    {
        if ($values === []) {
            $leaves[$this->pathId($prefix)] = ['path' => $prefix, 'value' => []];
            return;
        }
        foreach ($values as $key => $value) {
            $path = [...$prefix, $key];
            if (is_array($value) && $value !== []) {
                $this->flatten($value, $path, $leaves);
                continue;
            }
            $leaves[$this->pathId($path)] = ['path' => $path, 'value' => $value];
        }
    }

    /**
     * @param array<string, array{path:list<string|int>, value:mixed}> $missing
     * @return array<string|int, mixed>
     */
    private function unflatten(array $missing): array
    {
        $result = [];
        foreach ($missing as $item) {
            $target = & $result;
            $path = $item['path'];
            $last = array_pop($path);
            foreach ($path as $key) {
                $target[$key] ??= [];
                $target = & $target[$key];
            }
            $target[$last] = $item['value'];
            unset($target);
        }
        return $result;
    }

    /**
     * @param list<string|int> $path
     * @param list<list<string|int>> $removedPaths
     */
    private function overlapsRemovedPath(array $path, array $removedPaths): bool
    {
        foreach ($removedPaths as $removedPath) {
            $sharedLength = min(count($path), count($removedPath));
            if (array_slice($path, 0, $sharedLength) === array_slice($removedPath, 0, $sharedLength)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string|int> $path */
    private function pathId(array $path): string
    {
        return json_encode($path, JSON_THROW_ON_ERROR);
    }

    private function formatValue(mixed $value): string
    {
        if ($value instanceof LiteralCode) {
            return $value->getCode();
        }
        if (is_string($value)) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_array($value) && $value === []) {
            return '[]';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return var_export($value, true);
    }
}
