<?php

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
        $prefix = str_starts_with(ltrim($source), '<?php') ? '' : '<?php ';
        $tokens = [];
        foreach (PhpToken::tokenize($prefix . $source) as $token) {
            if ($prefix !== '' && $token->id === T_OPEN_TAG && $token->pos === 0) {
                continue;
            }
            $start = $token->pos - strlen($prefix);
            if ($start < 0) {
                continue;
            }
            $tokens[] = Token::fromPhpToken($token, $start);
        }

        return new self($tokens);
    }
}
