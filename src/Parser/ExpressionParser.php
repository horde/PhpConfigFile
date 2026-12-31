<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

use ParseError;

final class ExpressionParser
{
    /**
     * @param list<Token> $tokens
     */
    public function parse(array $tokens): ?ExpressionNode
    {
        $tokens = array_values(array_filter(
            $tokens,
            static fn(Token $token): bool => !$token->isTrivia() && $token->text !== ';',
        ));
        if ($tokens === []) {
            return null;
        }

        return $this->parseTokens($tokens);
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseTokens(array $tokens): ExpressionNode
    {
        if ($tokens === []) {
            throw new ParseError('Expected an expression');
        }

        if ($this->isWrapped($tokens)) {
            $inner = array_slice($tokens, 1, -1);
            return new ExpressionNode(
                span: new SourceSpan(
                    $tokens[0]->start,
                    $tokens[count($tokens) - 1]->span()->end,
                ),
                kind: 'group',
                children: [$this->parseTokens($inner)],
            );
        }

        $ternary = $this->findTernary($tokens);
        if ($ternary !== null) {
            [$question, $colon] = $ternary;
            $condition = $this->parseTokens(array_slice($tokens, 0, $question));
            return new ExpressionNode(
                span: new SourceSpan(
                    $tokens[0]->start,
                    $tokens[count($tokens) - 1]->span()->end,
                ),
                kind: 'ternary',
                operator: '?:',
                children: [
                    $condition,
                    $colon === $question + 1
                        ? $condition
                        : $this->parseTokens(array_slice($tokens, $question + 1, $colon - $question - 1)),
                    $this->parseTokens(array_slice($tokens, $colon + 1)),
                ],
            );
        }

        $operator = $this->findLowestPrecedenceOperator($tokens);
        if ($operator !== null) {
            [$index, $text] = $operator;
            return new ExpressionNode(
                span: new SourceSpan(
                    $tokens[0]->start,
                    $tokens[count($tokens) - 1]->span()->end,
                ),
                kind: 'binary',
                operator: $text,
                children: [
                    $this->parseTokens(array_slice($tokens, 0, $index)),
                    $this->parseTokens(array_slice($tokens, $index + 1)),
                ],
            );
        }

        if (in_array($tokens[0]->text, ['!', '~', '+', '-'], true) && count($tokens) > 1) {
            return new ExpressionNode(
                span: new SourceSpan(
                    $tokens[0]->start,
                    $tokens[count($tokens) - 1]->span()->end,
                ),
                kind: 'unary',
                operator: $tokens[0]->text,
                children: [$this->parseTokens(array_slice($tokens, 1))],
            );
        }

        if ($tokens[0]->id === T_VARIABLE && ($tokens[1]->text ?? null) === '[') {
            return new ExpressionNode(
                span: new SourceSpan(
                    $tokens[0]->start,
                    $tokens[count($tokens) - 1]->span()->end,
                ),
                kind: 'access',
            );
        }
        if ($tokens[0]->id === T_STRING && ($tokens[1]->text ?? null) === '(') {
            return new ExpressionNode(
                span: new SourceSpan(
                    $tokens[0]->start,
                    $tokens[count($tokens) - 1]->span()->end,
                ),
                kind: 'call',
            );
        }

        return new ExpressionNode(
            span: new SourceSpan(
                $tokens[0]->start,
                $tokens[count($tokens) - 1]->span()->end,
            ),
            kind: $this->kind($tokens),
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function isWrapped(array $tokens): bool
    {
        return $tokens[0]->text === '('
            && $this->matchingDelimiter($tokens, 0) === count($tokens) - 1;
    }

    /**
     * @param list<Token> $tokens
     * @return array{0:int,1:int}|null
     */
    private function findTernary(array $tokens): ?array
    {
        $stack = [];
        $question = null;
        foreach ($tokens as $index => $token) {
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $stack[] = $token->text;
                continue;
            }
            if (in_array($token->text, [')', ']', '}'], true)) {
                array_pop($stack);
                continue;
            }
            if ($stack !== []) {
                continue;
            }
            if ($token->text === '?' && ($tokens[$index + 1]->text ?? null) !== '?') {
                $question ??= $index;
                continue;
            }
            if ($question !== null && $token->text === ':') {
                return [$question, $index];
            }
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     * @return array{0:int,1:string}|null
     */
    private function findLowestPrecedenceOperator(array $tokens): ?array
    {
        $best = null;
        $bestPrecedence = PHP_INT_MAX;
        $stack = [];
        foreach ($tokens as $index => $token) {
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $stack[] = $token->text;
                continue;
            }
            if (in_array($token->text, [')', ']', '}'], true)) {
                array_pop($stack);
                continue;
            }
            if ($stack !== []) {
                continue;
            }

            $precedence = $this->precedence($token->text);
            if ($precedence !== null && $precedence <= $bestPrecedence) {
                $best = [$index, $token->text];
                $bestPrecedence = $precedence;
            }
        }

        return $best;
    }

    private function precedence(string $operator): ?int
    {
        return [
            '??' => 1,
            '||' => 2,
            'or' => 2,
            '&&' => 3,
            'and' => 3,
            '|' => 4,
            '^' => 5,
            '&' => 6,
            '==' => 7,
            '===' => 7,
            '!=' => 7,
            '!==' => 7,
            '<>' => 7,
            '<' => 8,
            '<=' => 8,
            '>' => 8,
            '>=' => 8,
            '<=>' => 8,
            '+' => 9,
            '-' => 9,
            '.' => 9,
            '*' => 10,
            '/' => 10,
            '%' => 10,
        ][$operator] ?? null;
    }

    /**
     * @param list<Token> $tokens
     */
    private function kind(array $tokens): string
    {
        if (count($tokens) === 1 && $tokens[0]->id === T_CONSTANT_ENCAPSED_STRING) {
            return 'string';
        }
        if (count($tokens) === 1 && in_array($tokens[0]->text, ['true', 'false', 'null'], true)) {
            return 'literal';
        }
        if (count($tokens) === 1 && $tokens[0]->id === T_VARIABLE) {
            return 'variable';
        }

        return 'opaque';
    }

    /**
     * @param list<Token> $tokens
     */
    private function matchingDelimiter(array $tokens, int $openingIndex): ?int
    {
        $opening = $tokens[$openingIndex]->text;
        $closing = ['(' => ')', '[' => ']', '{' => '}'][$opening];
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
