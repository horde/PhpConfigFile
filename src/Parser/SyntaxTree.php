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
/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

namespace Horde\PhpConfigFile\Parser;

/**
 * Syntax tree representing the parsed PHP configuration file.
 *
 * This tree is deliberately incomplete and purpose-built for the config file editor.
 */
final readonly class SyntaxTree
{
    /**
     * @param list<Diagnostic> $diagnostics
     * @param list<StatementNode> $statements
     */
    public function __construct(
        public SourceText $source,
        public TokenBuffer $tokens,
        public array $diagnostics = [],
        public array $statements = [],
    ) {}

    public function text(SourceSpan $span): string
    {
        return $this->source->slice($span->start, $span->end);
    }

    /**
     * Return trivia immediately preceding a node, including comments and
     * whitespace up to the previous significant token.
     *
     * @return list<Token>
     */
    public function leadingTrivia(CstNode $node): array
    {
        $result = [];
        foreach ($this->tokens->all() as $token) {
            if ($token->span()->end <= $node->span()->start
                && $token->isTrivia()
                && !in_array($token->id, [T_OPEN_TAG, T_CLOSE_TAG], true)
            ) {
                $result[] = $token;
                continue;
            }
            if ($token->start >= $node->span()->start) {
                break;
            }
            $result = [];
        }

        return $result;
    }

    /**
     * Return trivia immediately following a node, including comments and
     * whitespace up to the next significant token.
     *
     * @return list<Token>
     */
    public function trailingTrivia(CstNode $node): array
    {
        $result = [];
        $started = false;
        foreach ($this->tokens->all() as $token) {
            if ($token->span()->end <= $node->span()->end) {
                continue;
            }
            if (!$started && $token->start < $node->span()->end) {
                continue;
            }
            $started = true;
            if (!$token->isTrivia()
                || in_array($token->id, [T_OPEN_TAG, T_CLOSE_TAG], true)
            ) {
                break;
            }
            $result[] = $token;
        }

        return $result;
    }

    /**
     * Return every trivia token contained by a node's source span.
     *
     * @return list<Token>
     */
    public function trivia(CstNode $node): array
    {
        return array_values(array_filter(
            $this->tokens->all(),
            static fn(Token $token): bool => $token->isTrivia()
                && !in_array($token->id, [T_OPEN_TAG, T_CLOSE_TAG], true)
                && $token->start >= $node->span()->start
                && $token->span()->end <= $node->span()->end,
        ));
    }

    /**
     * @return list<AssignmentNode>
     */
    public function assignments(?string $variable = null): array
    {
        $assignments = [];
        foreach ($this->statements as $statement) {
            if ($statement->assignment === null) {
                continue;
            }
            if ($variable !== null && $statement->assignment->variable !== $variable) {
                continue;
            }
            $assignments[] = $statement->assignment;
        }

        return $assignments;
    }

    public function hasErrors(): bool
    {
        foreach ($this->diagnostics as $diagnostic) {
            if ($diagnostic->severity === DiagnosticSeverity::Error) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<CstNode>
     */
    public function nodes(): array
    {
        return $this->statements;
    }
}
