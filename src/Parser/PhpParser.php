<?php
/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final class PhpParser
{
    private ArrayLiteralParser $arrayLiteralParser;
    private ExpressionParser $expressionParser;

    public function __construct()
    {
        $this->arrayLiteralParser = new ArrayLiteralParser();
        $this->expressionParser = new ExpressionParser();
    }

    public function parse(string $source): SyntaxTree
    {
        $sourceText = new SourceText($source);
        $tokens = TokenBuffer::tokenize($source);

        return new SyntaxTree(
            source: $sourceText,
            tokens: $tokens,
            diagnostics: $this->findUnbalancedDelimiters($sourceText, $tokens),
            statements: $this->parseStatements($tokens),
        );
    }

    /**
     * @param list<TextEdit> $edits
     */
    public function rewrite(SyntaxTree $tree, array $edits): SyntaxTree
    {
        return $this->parse((new SourceEditor())->apply($tree->source, $edits)->value());
    }

    public function rewriteNode(SyntaxTree $tree, CstNode $node, string $replacement): SyntaxTree
    {
        return $this->rewrite($tree, [
            TextEdit::replace($node->span(), $replacement),
        ]);
    }

    public function rewriteSpan(SyntaxTree $tree, SourceSpan $span, string $replacement): SyntaxTree
    {
        return $this->rewrite($tree, [
            TextEdit::replace($span, $replacement),
        ]);
    }

    /**
     * @return list<StatementNode>
     */
    private function parseStatements(TokenBuffer $tokens): array
    {
        $statements = [];
        $current = [];
        $pendingTrivia = [];
        $delimiterStack = [];

        foreach ($tokens->all() as $index => $token) {
            if ($current === [] && $token->isTrivia()) {
                if ($token->id === T_OPEN_TAG || $token->id === T_CLOSE_TAG) {
                    continue;
                }
                $pendingTrivia[] = $token;
                continue;
            }

            if ($current === []) {
                $current = $pendingTrivia;
                $pendingTrivia = [];
            }
            $current[] = $token;
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $delimiterStack[] = $token->text;
                continue;
            }

            if (in_array($token->text, [')', ']', '}'], true)) {
                array_pop($delimiterStack);
                if ($token->text !== '}' || $delimiterStack !== []) {
                    continue;
                }

                $next = $this->nextSignificantToken($tokens, $index + 1);
                if ($next?->text === ';') {
                    continue;
                }

                $statements[] = $this->statement($current, false);
                $current = [];
                continue;
            }

            if ($token->text === ';' && $delimiterStack === []) {
                $statements[] = $this->statement($current, true);
                $current = [];
            }
        }

        if ($current !== []) {
            $statements[] = $this->statement($current, false);
        }

        return $statements;
    }

    /**
     * @param list<Token> $tokens
     */
    private function statement(array $tokens, bool $terminated): StatementNode
    {
        $significant = array_values(array_filter(
            $tokens,
            static fn (Token $token): bool => !$token->isTrivia(),
        ));
        $first = $significant[0] ?? $tokens[0];
        $last = $tokens[count($tokens) - 1];
        $span = new SourceSpan(
            $first->start,
            $last->span()->end,
        );

        return new StatementNode(
            span: $span,
            fullSpan: new SourceSpan($tokens[0]->start, $last->span()->end),
            tokens: $tokens,
            terminated: $terminated,
            assignment: $this->parseAssignment($tokens, $span),
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseAssignment(array $tokens, SourceSpan $statementSpan): ?AssignmentNode
    {
        $significant = array_values(array_filter(
            $tokens,
            static fn (Token $token): bool => !$token->isTrivia() && $token->text !== ';',
        ));
        $first = $significant[0] ?? null;
        if ($first === null || $first->id !== T_VARIABLE) {
            return null;
        }

        $depth = 0;
        $operators = ['=', '+=', '-=', '*=', '/=', '%=', '.=', '??=', '&=', '|=', '^='];
        foreach (array_slice($significant, 1) as $index => $token) {
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $depth++;
                continue;
            }
            if (in_array($token->text, [')', ']', '}'], true)) {
                $depth--;
                continue;
            }
            if (!in_array($token->text, $operators, true) || $depth !== 0) {
                continue;
            }

            $operatorIndex = $index + 1;
            $operator = $significant[$operatorIndex] ?? null;
            $target = $significant[$operatorIndex - 1] ?? null;
            $expression = $significant[$operatorIndex + 1] ?? null;
            $last = $significant[count($significant) - 1] ?? null;
            if ($operator === null || $target === null || $expression === null || $last === null) {
                return null;
            }

            return new AssignmentNode(
                span: $statementSpan,
                variable: substr($first->text, 1),
                operator: $operator->text,
                targetSpan: new SourceSpan($first->start, $target->span()->end),
                expressionSpan: new SourceSpan($expression->start, $last->span()->end),
                target: $this->parseTargetPath(
                    array_slice($significant, 0, $operatorIndex),
                    $first,
                    $target,
                ),
                arrayLiteral: $this->arrayLiteralParser->parse(
                    array_slice($significant, $operatorIndex + 1)
                ),
                expression: $this->expressionParser->parse(
                    array_slice($significant, $operatorIndex + 1)
                ),
            );
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseTargetPath(array $tokens, Token $variable, Token $last): TargetPathNode
    {
        $subscripts = [];
        $count = count($tokens);

        for ($index = 1; $index < $count; $index++) {
            if ($tokens[$index]->text !== '[') {
                continue;
            }

            $closing = $index + 1;
            $depth = 1;
            for (; $closing < $count; $closing++) {
                if ($tokens[$closing]->text === '[') {
                    $depth++;
                } elseif ($tokens[$closing]->text === ']') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
            }

            $keyTokens = array_slice($tokens, $index + 1, $closing - $index - 1);
            $expressionSpan = null;
            $literalKey = null;
            $append = $keyTokens === [];
            if (!$append) {
                $first = $keyTokens[0];
                $lastKey = $keyTokens[count($keyTokens) - 1];
                $expressionSpan = new SourceSpan($first->start, $lastKey->span()->end);
                $literalKey = $this->literalArrayKey($keyTokens);
            }

            $subscripts[] = new TargetSubscriptNode(
                span: new SourceSpan(
                    $tokens[$index]->start,
                    ($tokens[$closing] ?? $last)->span()->end,
                ),
                expressionSpan: $expressionSpan,
                literalKey: $literalKey,
                append: $append,
            );
            $index = $closing;
        }

        return new TargetPathNode(
            span: new SourceSpan($variable->start, $last->span()->end),
            variable: substr($variable->text, 1),
            subscripts: $subscripts,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function literalArrayKey(array $tokens): string|int|null
    {
        if (count($tokens) !== 1) {
            return null;
        }

        $token = $tokens[0];
        if ($token->id === T_LNUMBER && preg_match('/^-?\d+$/', $token->text) === 1) {
            return (int) $token->text;
        }
        if ($token->id !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }

        return stripcslashes(substr($token->text, 1, -1));
    }

    private function nextSignificantToken(TokenBuffer $tokens, int $index): ?Token
    {
        while (($token = $tokens->get($index)) !== null) {
            if (!$token->isTrivia()) {
                return $token;
            }
            $index++;
        }

        return null;
    }

    /**
     * @return list<Diagnostic>
     */
    private function findUnbalancedDelimiters(SourceText $source, TokenBuffer $tokens): array
    {
        $opening = ['(' => ')', '[' => ']', '{' => '}'];
        $closing = array_flip($opening);
        $stack = [];
        $diagnostics = [];

        foreach ($tokens->all() as $token) {
            if ($token->isTrivia()) {
                continue;
            }

            if (isset($opening[$token->text])) {
                $stack[] = $token;
                continue;
            }

            if (!isset($closing[$token->text])) {
                continue;
            }

            $top = $stack[count($stack) - 1] ?? null;
            $expected = $top === null ? null : $opening[$top->text];
            if ($expected === $token->text) {
                array_pop($stack);
                continue;
            }

            $diagnostics[] = new Diagnostic(
                code: DiagnosticCode::UnexpectedClosingDelimiter,
                severity: DiagnosticSeverity::Error,
                message: 'Unexpected closing delimiter.',
                span: $token->span(),
            );
        }

        foreach (array_reverse($stack) as $token) {
            $diagnostics[] = new Diagnostic(
                code: DiagnosticCode::UnclosedDelimiter,
                severity: DiagnosticSeverity::Error,
                message: 'Unclosed delimiter.',
                span: new SourceSpan($token->start, $source->length()),
            );
        }

        return $diagnostics;
    }
}
