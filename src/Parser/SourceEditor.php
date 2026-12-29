<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

use InvalidArgumentException;

/**
 * Source Editor limited to our config file editing needs.
 */
final class SourceEditor
{
    /**
     * @param list<TextEdit> $edits
     */
    public function apply(SourceText $source, array $edits): SourceText
    {
        usort(
            $edits,
            static fn(TextEdit $left, TextEdit $right): int => $right->span->start <=> $left->span->start
        );

        $end = $source->length();
        $previousStart = null;
        $result = $source->value();
        foreach ($edits as $edit) {
            if ($edit->span->start < 0
                || $edit->span->end < $edit->span->start
                || $edit->span->end > $source->length()
                || $edit->span->end > $end
                || $edit->span->start === $previousStart
            ) {
                throw new InvalidArgumentException('Source edits must be ordered and non-overlapping.');
            }

            $result = substr_replace(
                $result,
                $edit->replacement,
                $edit->span->start,
                $edit->span->length(),
            );
            $end = $edit->span->start;
            $previousStart = $edit->span->start;
        }

        return new SourceText($result);
    }
}
