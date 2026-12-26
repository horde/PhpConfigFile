<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author   Torben Dannhauer <torben@dannhauer.de>
 * @category Horde
 * @copyright 2026 The Horde Project
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 * @package  PhpConfigFile
 */

namespace Horde\PhpConfigFile;

use PhpToken;

use function array_filter;
use function array_key_last;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function max;
use function min;
use function preg_match;
use function preg_replace_callback;
use function str_starts_with;
use function stripcslashes;
use function strtolower;
use function substr;
use function trim;
use function var_export;

/**
 * Scan PHP config source for every statement that writes to one root variable.
 *
 * The scanner works on the token stream, not on the evaluated values. For
 * each write to `$variable` (or to a key path below it) it records:
 *
 * - `path`    the key path below the root variable (empty for the root itself)
 * - `code`    the right-hand side source text, comments removed
 * - `literal` whether the right-hand side is an expression worth keeping as
 *             source (constants, `$_SERVER` lookups, octals, ...) rather than a
 *             plain scalar literal
 * - `depth`   the brace nesting depth of the statement; 0 means top level
 *
 * Array literals on the right-hand side are expanded into one record per
 * entry (recursively), so `$conf = ['a' => ['b' => E_ALL]]` yields a record
 * for path `['a', 'b']`. The array assignment itself is recorded as a
 * non-literal write to the assigned path, because it replaces everything
 * below that path.
 *
 * Compound assignments (`.=`, `+=`, `??=`, ...), increments, appends
 * (`$conf['a'][] = ...`) and `unset()` are recorded as non-literal writes so
 * that callers can detect that a path was modified after a literal assignment.
 * A write through a dynamic key (`$conf['a'][$key] = ...`) is recorded as a
 * non-literal write to the longest static prefix (`['a']`) because the
 * affected key is unknown.
 *
 * Files that use the alternative control structure syntax (`if (...): ...
 * endif;`) report every statement at depth 1, because statement nesting
 * cannot be derived from braces there.
 *
 * Not recognised as writes: destructuring (`[$conf['a']] = ...`,
 * `list($conf['a']) = ...`), `foreach (... as $conf['a'])` and modifications
 * through references. Horde config files do not contain them.
 *
 * @phpstan-type Assignment array{path: list<string|int>, code: string, literal: bool, depth: int}
 */
final class LiteralAssignmentScanner
{
    private const COMPOUND_OPERATORS = [
        T_CONCAT_EQUAL,
        T_PLUS_EQUAL,
        T_MINUS_EQUAL,
        T_MUL_EQUAL,
        T_DIV_EQUAL,
        T_MOD_EQUAL,
        T_POW_EQUAL,
        T_AND_EQUAL,
        T_OR_EQUAL,
        T_XOR_EQUAL,
        T_SL_EQUAL,
        T_SR_EQUAL,
        T_COALESCE_EQUAL,
    ];

    private const ALTERNATIVE_SYNTAX_TERMINATORS = [
        T_ENDIF,
        T_ENDFOR,
        T_ENDFOREACH,
        T_ENDWHILE,
        T_ENDSWITCH,
        T_ENDDECLARE,
    ];

    private const OPENERS = ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
    private const CLOSERS = [')', ']', '}'];

    /**
     * @return list<Assignment>
     */
    public function scan(string $content, string $variable): array
    {
        $tokens = array_values(PhpToken::tokenize('<?php ' . $content));
        $count = count($tokens);
        $variableToken = '$' . $variable;
        $assignments = [];
        $depth = $this->usesAlternativeSyntax($tokens) ? 1 : 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is(T_UNSET)) {
                $i = $this->scanUnset($tokens, $i, $variableToken, $depth, $assignments);
                continue;
            }
            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
                continue;
            }
            if ($token->is('}')) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (!$token->is(T_VARIABLE) || $token->text !== $variableToken) {
                continue;
            }

            [$path, $cursor, $exact] = $this->readPath($tokens, $i + 1);
            $cursor = $this->skipIgnorable($tokens, $cursor);
            $operator = $tokens[$cursor] ?? null;
            if ($operator === null) {
                break;
            }
            $previous = $this->previousSignificant($tokens, $i);

            if ($operator->is([T_INC, T_DEC]) || ($previous !== null && $previous->is([T_INC, T_DEC]))) {
                $assignments[] = $this->nonLiteral($path, $depth);
                $i = $cursor;
                continue;
            }
            if ($operator->is(self::COMPOUND_OPERATORS)) {
                [, $end] = $this->readExpression($tokens, $cursor + 1);
                $assignments[] = $this->nonLiteral($path, $depth);
                $i = $end;
                continue;
            }
            if (!$operator->is('=')) {
                continue;
            }

            [$raw, $end, $chained] = $this->readExpression($tokens, $cursor + 1);
            if (!$exact || $chained) {
                // Dynamic key, append, or `$conf['a'] = $conf['b'] = ...`: freeze
                // the outer target. For a chain, rescan from the outer `=` so the
                // inner assignment is picked up as its own statement.
                $assignments[] = $this->nonLiteral($path, $depth);
                $i = $chained ? $cursor : $end;
                continue;
            }

            $this->recordValue($path, $raw, $depth, $assignments);
            $i = $end;
        }

        return $assignments;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function usesAlternativeSyntax(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token->is(self::ALTERNATIVE_SYNTAX_TERMINATORS)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record `unset($conf['a'], $conf['b'])` as non-literal writes.
     *
     * @param list<PhpToken> $tokens
     * @param list<Assignment> $assignments
     * @return int Index of the closing parenthesis
     */
    private function scanUnset(array $tokens, int $index, string $variableToken, int $depth, array &$assignments): int
    {
        $count = count($tokens);
        $cursor = $this->skipIgnorable($tokens, $index + 1);
        if (!isset($tokens[$cursor]) || !$tokens[$cursor]->is('(')) {
            return $index;
        }
        $parenDepth = 0;
        for ($i = $cursor; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is('(')) {
                $parenDepth++;
                continue;
            }
            if ($token->is(')')) {
                $parenDepth--;
                if ($parenDepth === 0) {
                    return $i;
                }
                continue;
            }
            if ($parenDepth === 1 && $token->is(T_VARIABLE) && $token->text === $variableToken) {
                [$path, $after] = $this->readPath($tokens, $i + 1);
                $assignments[] = $this->nonLiteral($path, $depth);
                $i = $after - 1;
            }
        }

        return $count - 1;
    }

    /**
     * Read the `['key']['key2']` groups following the root variable.
     *
     * Every bracket group is consumed. Keys are collected until the first
     * dynamic key or append (`[]`); from there on the path is a prefix only
     * and the result is flagged as not exact.
     *
     * @param list<PhpToken> $tokens
     * @return array{0: list<string|int>, 1: int, 2: bool} Path, index after the last group, whether the path is exact
     */
    private function readPath(array $tokens, int $index): array
    {
        $path = [];
        $exact = true;
        $count = count($tokens);

        while (true) {
            $cursor = $this->skipIgnorable($tokens, $index);
            if (!isset($tokens[$cursor]) || !$tokens[$cursor]->is('[')) {
                return [$path, $cursor, $exact];
            }
            $keyTokens = [];
            $bracketDepth = 0;
            $end = $cursor + 1;
            for (; $end < $count; $end++) {
                $token = $tokens[$end];
                if ($token->is(self::OPENERS)) {
                    $bracketDepth++;
                } elseif ($token->is(self::CLOSERS)) {
                    if ($bracketDepth === 0) {
                        break;
                    }
                    $bracketDepth--;
                }
                if (!$token->isIgnorable()) {
                    $keyTokens[] = $token;
                }
            }
            if ($end >= $count) {
                return [$path, $end, false];
            }
            if ($exact) {
                $key = $keyTokens === [] ? null : $this->staticKey($keyTokens);
                if ($key === null) {
                    $exact = false;
                } else {
                    $path[] = $key;
                }
            }
            $index = $end + 1;
        }
    }

    /**
     * Read an expression up to the terminating `;` (or close tag / end of input).
     *
     * Comments are dropped from the returned tokens. A `=` at depth 0 inside
     * the expression marks a chained assignment.
     *
     * @param list<PhpToken> $tokens
     * @return array{0: list<PhpToken>, 1: int, 2: bool} Tokens without comments, index of the terminator, whether a chained `=` was seen
     */
    private function readExpression(array $tokens, int $index): array
    {
        $raw = [];
        $depth = 0;
        $chained = false;
        $count = count($tokens);

        for (; $index < $count; $index++) {
            $token = $tokens[$index];
            if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }
            if ($depth === 0 && ($token->is(';') || $token->is(T_CLOSE_TAG))) {
                break;
            }
            if ($token->is(self::OPENERS)) {
                $depth++;
            } elseif ($token->is(self::CLOSERS)) {
                $depth--;
            } elseif ($depth === 0 && $token->is('=')) {
                $chained = true;
            }
            $raw[] = $token;
        }

        return [$raw, $index, $chained];
    }

    /**
     * Record a right-hand side: expand array literals, classify everything else.
     *
     * @param list<string|int> $path
     * @param list<PhpToken> $raw Expression tokens without comments
     * @param list<Assignment> $assignments
     */
    private function recordValue(array $path, array $raw, int $depth, array &$assignments): void
    {
        $significant = $this->significant($raw);
        if ($significant === []) {
            return;
        }
        if (!$this->isArrayLiteral($significant)) {
            $assignments[] = [
                'path' => $path,
                'code' => $this->sourceText($raw),
                'literal' => $this->isLiteralExpression($significant),
                'depth' => $depth,
            ];
            return;
        }

        $assignments[] = $this->nonLiteral($path, $depth);
        $this->recordArrayEntries($path, $raw, $significant, $depth, $assignments);
    }

    /**
     * @param list<PhpToken> $significant
     */
    private function isArrayLiteral(array $significant): bool
    {
        return $significant[0]->is('[') || $significant[0]->is(T_ARRAY);
    }

    /**
     * @param list<string|int> $path
     * @param list<PhpToken> $raw Tokens of the whole array literal, including the delimiters
     * @param list<PhpToken> $significant Same tokens without whitespace
     * @param list<Assignment> $assignments
     */
    private function recordArrayEntries(array $path, array $raw, array $significant, int $depth, array &$assignments): void
    {
        // Drop `[` ... `]` or `array(` ... `)` around the entries.
        $open = $significant[0]->is(T_ARRAY) ? 2 : 1;
        $inner = $this->strip($raw, $open, 1);

        $nextIndex = 0;
        foreach ($this->splitEntries($inner) as $entry) {
            [$keyTokens, $valueTokens] = $this->splitKeyValue($entry);
            $valueSignificant = $this->significant($valueTokens);
            if ($valueSignificant === [] || $valueSignificant[0]->is(T_ELLIPSIS)) {
                // Empty entry or spread: nothing static to record.
                continue;
            }
            if ($keyTokens === null) {
                $key = $nextIndex;
            } else {
                $key = $this->staticKey($this->significant($keyTokens));
                if ($key === null) {
                    continue;
                }
            }
            if (is_int($key)) {
                $nextIndex = max($nextIndex, $key + 1);
            }
            $entryPath = [...$path, $key];
            if ($this->isArrayLiteral($valueSignificant)) {
                $assignments[] = $this->nonLiteral($entryPath, $depth);
                $this->recordArrayEntries($entryPath, $valueTokens, $valueSignificant, $depth, $assignments);
                continue;
            }
            $assignments[] = [
                'path' => $entryPath,
                'code' => $this->sourceText($valueTokens),
                'literal' => $this->isLiteralExpression($valueSignificant),
                'depth' => $depth,
            ];
        }
    }

    /**
     * Remove $open significant tokens from the front and $close from the back.
     *
     * @param list<PhpToken> $raw
     * @return list<PhpToken>
     */
    private function strip(array $raw, int $open, int $close): array
    {
        $start = 0;
        $seen = 0;
        $count = count($raw);
        while ($start < $count && $seen < $open) {
            if (!$raw[$start]->isIgnorable()) {
                $seen++;
            }
            $start++;
        }
        $end = $count;
        $seen = 0;
        while ($end > $start && $seen < $close) {
            $end--;
            if (!$raw[$end]->isIgnorable()) {
                $seen++;
            }
        }

        return array_slice($raw, $start, $end - $start);
    }

    /**
     * Split tokens at depth-0 commas.
     *
     * @param list<PhpToken> $tokens
     * @return list<list<PhpToken>>
     */
    private function splitEntries(array $tokens): array
    {
        $entries = [];
        $current = [];
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token->is(self::OPENERS)) {
                $depth++;
            } elseif ($token->is(self::CLOSERS)) {
                $depth--;
            } elseif ($depth === 0 && $token->is(',')) {
                $entries[] = $current;
                $current = [];
                continue;
            }
            $current[] = $token;
        }
        $entries[] = $current;

        return $entries;
    }

    /**
     * @param list<PhpToken> $entry
     * @return array{0: list<PhpToken>|null, 1: list<PhpToken>} Key tokens (null when the entry has no key) and value tokens
     */
    private function splitKeyValue(array $entry): array
    {
        $depth = 0;
        foreach ($entry as $index => $token) {
            if ($token->is(self::OPENERS)) {
                $depth++;
            } elseif ($token->is(self::CLOSERS)) {
                $depth--;
            } elseif ($depth === 0 && $token->is(T_DOUBLE_ARROW)) {
                return [array_slice($entry, 0, $index), array_slice($entry, $index + 1)];
            }
        }

        return [null, $entry];
    }

    /**
     * Resolve a static array key from its significant tokens.
     *
     * @param list<PhpToken> $tokens
     */
    private function staticKey(array $tokens): string|int|null
    {
        if (count($tokens) === 1 && $tokens[0]->is(T_CONSTANT_ENCAPSED_STRING)) {
            return $this->decodeString($tokens[0]->text);
        }
        if (count($tokens) === 1 && $tokens[0]->is(T_LNUMBER)) {
            return $this->decimalInt($tokens[0]->text);
        }
        if (count($tokens) === 2 && $tokens[0]->is('-') && $tokens[1]->is(T_LNUMBER)) {
            $value = $this->decimalInt($tokens[1]->text);
            return $value === null ? null : -$value;
        }

        return null;
    }

    private function decimalInt(string $text): ?int
    {
        return preg_match('/^(?:0|[1-9]\d*)$/', $text) ? (int) $text : null;
    }

    /**
     * Decode a T_CONSTANT_ENCAPSED_STRING token text to its string value.
     */
    private function decodeString(string $text): string
    {
        if (str_starts_with($text, 'b') || str_starts_with($text, 'B')) {
            $text = substr($text, 1);
        }
        $quote = $text[0];
        $body = substr($text, 1, -1);
        if ($quote === "'") {
            // Single quotes: only `\\` and `\'` are escape sequences.
            return (string) preg_replace_callback(
                '/\\\\([\\\\\'])/',
                static fn(array $match): string => $match[1],
                $body
            );
        }

        return stripcslashes($body);
    }

    /**
     * Decide whether an expression is worth keeping as source code.
     *
     * Plain scalars (a quoted string, a canonical decimal integer or float,
     * `true`, `false`, `null`) are not literal code: the evaluated value
     * represents them exactly. Everything else is.
     *
     * @param list<PhpToken> $significant
     */
    private function isLiteralExpression(array $significant): bool
    {
        $count = count($significant);
        $offset = 0;
        if ($count === 2 && $significant[0]->is(['+', '-'])) {
            $offset = 1;
        }
        if ($count - $offset !== 1) {
            return true;
        }
        $token = $significant[$offset];
        if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
            return $offset !== 0;
        }
        if ($token->is(T_STRING)) {
            return $offset !== 0 || !in_array(strtolower($token->text), ['true', 'false', 'null'], true);
        }
        if ($token->is(T_LNUMBER)) {
            return $this->decimalInt($token->text) === null;
        }
        if ($token->is(T_DNUMBER)) {
            return var_export((float) $token->text, true) !== $token->text;
        }

        return true;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function sourceText(array $tokens): string
    {
        $code = '';
        foreach ($tokens as $token) {
            $code .= $token->text;
        }

        return trim($code);
    }

    /**
     * @param list<PhpToken> $tokens
     * @return list<PhpToken>
     */
    private function significant(array $tokens): array
    {
        return array_values(array_filter($tokens, static fn(PhpToken $token): bool => !$token->isIgnorable()));
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function skipIgnorable(array $tokens, int $index): int
    {
        $count = count($tokens);
        while ($index < $count && $tokens[$index]->isIgnorable()) {
            $index++;
        }

        return $index;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function previousSignificant(array $tokens, int $index): ?PhpToken
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i];
            }
        }

        return null;
    }

    /**
     * @param list<string|int> $path
     * @return Assignment
     */
    private function nonLiteral(array $path, int $depth): array
    {
        return ['path' => $path, 'code' => '', 'literal' => false, 'depth' => $depth];
    }

    /**
     * Whether two key paths describe the same node or one is an ancestor of the other.
     *
     * @param list<string|int> $left
     * @param list<string|int> $right
     */
    public static function pathsOverlap(array $left, array $right): bool
    {
        $length = min(count($left), count($right));
        for ($index = 0; $index < $length; $index++) {
            if ($left[$index] !== $right[$index]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a later record writes to the same path, an ancestor or a descendant.
     *
     * @param list<Assignment> $assignments
     */
    public static function overwrittenLater(array $assignments, int $current): bool
    {
        $last = array_key_last($assignments);
        if ($last === null) {
            return false;
        }
        $path = $assignments[$current]['path'];
        for ($index = $current + 1; $index <= $last; $index++) {
            if (self::pathsOverlap($path, $assignments[$index]['path'])) {
                return true;
            }
        }

        return false;
    }
}
