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

use PhpToken;

/**
 * Buffer holding PHP Tokens for the parser.
 */
final readonly class TokenBuffer
{
    /**
     * @param list<Token> $tokens
     */
    public function __construct(
        private array $tokens,
    ) {}

    /**
     * @return list<Token>
     */
    public function all(): array
    {
        return $this->tokens;
    }

    public function count(): int
    {
        return count($this->tokens);
    }

    public function get(int $index): ?Token
    {
        return $this->tokens[$index] ?? null;
    }

    public static function tokenize(string $source): self
    {
        $leading = ltrim($source);
        $prefix = str_starts_with($leading, '<?') ? '' : '<?php ';
        [$normalized, $boundaries, $shortTags] = self::normalizeShortTags($prefix . $source, strlen($prefix));
        $tokens = [];
        foreach (PhpToken::tokenize($normalized) as $token) {
            $end = $token->pos + strlen($token->text);
            if ($token->pos < strlen($prefix) && $end <= strlen($prefix)) {
                continue;
            }
            $start = $boundaries[$token->pos] ?? null;
            $tokenEnd = $boundaries[$end] ?? strlen($source);
            if ($start === null || $start < strlen($prefix)) {
                continue;
            }
            $start -= strlen($prefix);
            $tokenEnd -= strlen($prefix);
            $text = in_array($start, $shortTags, true)
                ? substr($source, $start, $tokenEnd - $start)
                : $token->text;
            $tokens[] = new Token($token->id, $text, $token->line, $start);
        }

        return new self($tokens);
    }

    /**
     * @return array{0:string,1:array<int,int|null>,2:list<int>}
     */
    private static function normalizeShortTags(string $source, int $prefixLength): array
    {
        $normalized = '';
        $boundaries = [];
        $shortTags = [];
        $normalizedOffset = 0;
        $sourceOffset = 0;
        $length = strlen($source);

        while ($sourceOffset < $length) {
            $boundaries[$normalizedOffset] = $sourceOffset;
            if ($sourceOffset >= $prefixLength
                && substr($source, $sourceOffset, 2) === '<?'
                && !str_starts_with(substr($source, $sourceOffset), '<?php')
                && !str_starts_with(substr($source, $sourceOffset), '<?=')
            ) {
                $shortTags[] = $sourceOffset - $prefixLength;
                $replacement = '<?php';
                $normalized .= $replacement;
                $normalizedOffset += strlen($replacement);
                $sourceOffset += 2;
                $boundaries[$normalizedOffset] = $sourceOffset;
                continue;
            }

            $normalized .= $source[$sourceOffset];
            $normalizedOffset++;
            $sourceOffset++;
        }
        $boundaries[$normalizedOffset] = $sourceOffset;

        return [$normalized, $boundaries, $shortTags];
    }
}
