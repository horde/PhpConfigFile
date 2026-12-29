<?php
/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final class ArrayLiteralParser
{
    public function parseSource(string $source): ?ArrayLiteralNode
    {
        return $this->parse(TokenBuffer::tokenize($source)->all());
    }

    /**
     * @param list<Token> $tokens
     */
    public function parse(array $tokens): ?ArrayLiteralNode
    {
        $tokens = array_values(array_filter(
            $tokens,
            static fn (Token $token): bool => !$token->isTrivia() && $token->text !== ';',
        ));
        $first = $tokens[0] ?? null;
        if ($first === null) {
            return null;
        }

        $syntax = $first->text === '[' ? 'short' : 'long';
        $openingIndex = $syntax === 'short' ? 0 : 1;
        if ($syntax === 'long' && $first->id !== T_ARRAY) {
            return null;
        }
        if (($tokens[$openingIndex]->text ?? null) !== ($syntax === 'short' ? '[' : '(')) {
            return null;
        }

        $closingIndex = $this->matchingDelimiter($tokens, $openingIndex);
        if ($closingIndex === null || $closingIndex !== count($tokens) - 1) {
            return null;
        }

        $entries = $this->parseEntries(array_slice(
            $tokens,
            $openingIndex + 1,
            $closingIndex - $openingIndex - 1,
        ));

        return new ArrayLiteralNode(
            span: new SourceSpan($first->start, $tokens[$closingIndex]->span()->end),
            syntax: $syntax,
            entries: $entries,
        );
    }

    /**
     * @param list<Token> $tokens
     * @return list<ArrayEntryNode>
     */
    private function parseEntries(array $tokens): array
    {
        $entries = [];
        foreach ($this->splitEntries($tokens) as $entryTokens) {
            $entryTokens = array_values(array_filter(
                $entryTokens,
                static fn (Token $token): bool => !$token->isTrivia(),
            ));
            if ($entryTokens === []) {
                continue;
            }

            $arrowIndex = $this->topLevelArrow($entryTokens);
            $valueStart = $arrowIndex === null ? 0 : $arrowIndex + 1;
            $keySpan = null;
            if ($arrowIndex !== null) {
                $keySpan = new SourceSpan(
                    $entryTokens[0]->start,
                    $entryTokens[$arrowIndex - 1]->span()->end,
                );
            }

            $valueSpan = null;
            if (isset($entryTokens[$valueStart])) {
                $valueSpan = new SourceSpan(
                    $entryTokens[$valueStart]->start,
                    $entryTokens[count($entryTokens) - 1]->span()->end,
                );
            }

            $entries[] = new ArrayEntryNode(
                span: new SourceSpan(
                    $entryTokens[0]->start,
                    $entryTokens[count($entryTokens) - 1]->span()->end,
                ),
                keySpan: $keySpan,
                valueSpan: $valueSpan,
            );
        }

        return $entries;
    }

    /**
     * @param list<Token> $tokens
     * @return list<list<Token>>
     */
    private function splitEntries(array $tokens): array
    {
        $entries = [];
        $current = [];
        $stack = [];
        foreach ($tokens as $token) {
            if ($token->text === ',' && $stack === []) {
                $entries[] = $current;
                $current = [];
                continue;
            }

            $current[] = $token;
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $stack[] = $token->text;
            } elseif (in_array($token->text, [')', ']', '}'], true)) {
                array_pop($stack);
            }
        }
        if ($current !== []) {
            $entries[] = $current;
        }

        return $entries;
    }

    /**
     * @param list<Token> $tokens
     */
    private function topLevelArrow(array $tokens): ?int
    {
        $stack = [];
        foreach ($tokens as $index => $token) {
            if ($token->text === '=>' && $stack === []) {
                return $index;
            }
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $stack[] = $token->text;
            } elseif (in_array($token->text, [')', ']', '}'], true)) {
                array_pop($stack);
            }
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     */
    private function matchingDelimiter(array $tokens, int $openingIndex): ?int
    {
        $opening = $tokens[$openingIndex]->text;
        $closing = ['[' => ']', '(' => ')'][$opening];
        $depth = 0;
        for ($index = $openingIndex; $index < count($tokens); $index++) {
            if ($tokens[$index]->text === $opening) {
                $depth++;
            } elseif ($tokens[$index]->text === $closing) {
                $depth--;
                if ($depth === 0) {
                    return $index;
                }
            }
        }

        return null;
    }
}
