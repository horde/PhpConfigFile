<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile;

use Horde\PhpConfigFile\Formatter\ModernArrayFormatter;
use Stringable;
use RuntimeException;
use InvalidArgumentException;

use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function strpos;
use function substr;
use function str_ends_with;
use function str_starts_with;
use function trim;
use function ltrim;
use function get_defined_vars;
use function in_array;

/**
 * Read and write a horde-like config file
 * One or multiple deep arrays between header and footer comments. The original content before the header and after the footer will be preserved.
 */
class PhpConfigFile
{
    private string $contentBeforeHeader = '';
    private string $contentAfterFooter = '';
    private string $contentBetweenHeaderAndFooter = '';
    private string $content = '';
    private string $untrustedContent = '';
    private ?ConfigFormatterInterface $defaultFormatter = null;

    public function __construct(
        public readonly string|Stringable $configFilePath,
        public readonly string|Stringable $header = '/* This file is auto-generated. Do not edit anything below this line! */',
        public readonly string|Stringable $footer = '/* This file is auto-generated. Do not edit anything above this line! */',
        ?ConfigFormatterInterface $formatter = null,
    ) {
        $this->defaultFormatter = $formatter;
    }

    public function getContent(): string
    {
        return $this->content;
    }
    public function getContentBeforeHeader(): string
    {
        return $this->contentBeforeHeader;
    }
    public function getContentAfterFooter(): string
    {
        return $this->contentAfterFooter;
    }
    public function getContentBetweenHeaderAndFooter(): string
    {
        return $this->contentBetweenHeaderAndFooter;
    }

    public function readConfigFile(): self
    {
        // Read the config file and parse it into an array
        if (!file_exists((string) $this->configFilePath)) {
            throw new RuntimeException("Config file does not exist: {$this->configFilePath}");
        }
        $configContent = file_get_contents((string) $this->configFilePath);
        if ($configContent === false) {
            throw new RuntimeException("Failed to read config file: {$this->configFilePath}");
        }
        // Strip leading and trailing php tags
        $configContent = trim($configContent);
        if (str_starts_with($configContent, '<?php')) {
            $configContent = substr($configContent, 5);
        }
        $configContent = ltrim($configContent);
        if (str_ends_with($configContent, '?>')) {
            $configContent = substr($configContent, 0, -2);
        }
        $this->content = $configContent;
        // Get everything before $header
        $headerStartPos = strpos($configContent, (string) $this->header);
        $headerEndPos = 0;
        $this->contentBeforeHeader = '';
        if ($headerStartPos === false) {
            $headerStartPos = 0;
        } else {
            $headerEndPos = $headerStartPos + strlen((string) $this->header);
            $this->contentBeforeHeader = substr($configContent, 0, $headerStartPos);
        }

        // Get everything after $footer
        $footerStartPos = strpos($configContent, (string) $this->footer);
        if ($footerStartPos === false) {
            $this->contentAfterFooter = '';
            $footerStartPos = strlen($configContent);
            $footerEndPos = $footerStartPos;
        } else {
            $footerEndPos = $footerStartPos + strlen((string) $this->footer);
            $this->contentAfterFooter = substr($configContent, $footerEndPos);
        }
        $this->contentBetweenHeaderAndFooter = substr($configContent, $headerEndPos, $footerStartPos - $headerEndPos);
        // Parse the content into an array (assuming it's a PHP array)
        return $this;
    }

    /**
     * Parse the content between the header and footer into an array
     * @param string $area The area to parse from. Can be 'contentBetweenHeaderAndFooter', 'contentBeforeHeader', 'contentAfterFooter', or 'content'.
     * @return array<mixed> The parsed content as an array
     * @throws InvalidArgumentException If the area is invalid
     */
    public function parseContent(string $area = 'content', ReadMode $mode = ReadMode::EffectiveValue): array
    {
        if (!in_array($area, ['contentBetweenHeaderAndFooter', 'contentBeforeHeader', 'contentAfterFooter', 'content'])) {
            throw new InvalidArgumentException("Invalid area to parse from: $area");
        }

        $content = $this->{$area};
        $parsed = $this->evaluateContent($content);
        if ($mode === ReadMode::LiteralCode) {
            $parsed = $this->applyLiteralCode($parsed, $content);
        }

        return $parsed;
    }

    /**
     * Evaluate config content using the historical effective-value behavior.
     *
     * @return array<mixed>
     */
    private function evaluateContent(string $content): array
    {
        $this->untrustedContent = $content;
        unset($content);

        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            $_SERVER['SERVER_NAME'] ??= 'localhost';
            $_SERVER['HTTP_HOST'] ??= 'localhost';
            $_SERVER['REQUEST_URI'] ??= '/';
            $_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
        }

        eval($this->untrustedContent);
        $res = get_defined_vars();
        $this->untrustedContent = '';

        return $res;
    }

    /**
     * Replace expression-backed assignments with their source representation.
     *
     * @param array<mixed> $parsed
     * @return array<mixed>
     */
    private function applyLiteralCode(array $parsed, string $content): array
    {
        $target =& $parsed;
        if (isset($parsed['conf']) && is_array($parsed['conf'])) {
            $target =& $parsed['conf'];
        }

        foreach ($this->literalAssignments($content) as $assignment) {
            if (!$assignment['literal'] || !$this->hasPath($target, $assignment['path'])) {
                continue;
            }

            $this->setPath(
                $target,
                $assignment['path'],
                new LiteralCode($assignment['code'])
            );
        }

        return $parsed;
    }

    /**
     * @return list<array{path: list<string|int>, code: string, literal: bool}>
     */
    private function literalAssignments(string $content): array
    {
        $tokens = token_get_all('<?php ' . $content);
        $assignments = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE || $tokens[$i][1] !== '$conf') {
                continue;
            }

            $path = [];
            $cursor = $i + 1;
            while ($cursor < $count) {
                $cursor = $this->skipWhitespace($tokens, $cursor);
                if (($tokens[$cursor] ?? null) !== '[') {
                    break;
                }

                [$key, $cursor] = $this->readArrayKey($tokens, $cursor + 1);
                if ($key === null) {
                    $path = [];
                    break;
                }
                $path[] = $key;
            }

            if ($path === []) {
                continue;
            }

            $cursor = $this->skipWhitespace($tokens, $cursor);
            if (($tokens[$cursor] ?? null) !== '=') {
                continue;
            }

            [$expression, $cursor] = $this->readExpression($tokens, $cursor + 1);
            if ($expression === '') {
                continue;
            }

            $assignments[] = [
                'path' => $path,
                'code' => $expression,
                'literal' => $this->isLiteralExpression($expression),
            ];
            $i = $cursor;
        }

        return $assignments;
    }

    /**
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     */
    private function skipWhitespace(array $tokens, int $index): int
    {
        while (isset($tokens[$index])
            && is_array($tokens[$index])
            && in_array($tokens[$index][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $index++;
        }

        return $index;
    }

    /**
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:string|int|null,1:int}
     */
    private function readArrayKey(array $tokens, int $index): array
    {
        $index = $this->skipWhitespace($tokens, $index);
        $key = '';
        while (isset($tokens[$index]) && $tokens[$index] !== ']') {
            $key .= is_array($tokens[$index]) ? $tokens[$index][1] : $tokens[$index];
            $index++;
        }

        if (($tokens[$index] ?? null) !== ']') {
            return [null, $index];
        }

        $key = trim($key);
        if ($key === '') {
            return [null, $index + 1];
        }
        if (($key[0] === "'" && substr($key, -1) === "'")
            || ($key[0] === '"' && substr($key, -1) === '"')) {
            return [stripcslashes(substr($key, 1, -1)), $index + 1];
        }
        if (preg_match('/^-?\d+$/', $key)) {
            return [(int) $key, $index + 1];
        }

        return [null, $index + 1];
    }

    /**
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:string,1:int}
     */
    private function readExpression(array $tokens, int $index): array
    {
        $expression = '';
        $depth = 0;
        $count = count($tokens);

        for (; $index < $count; $index++) {
            $token = $tokens[$index];
            $text = is_array($token) ? $token[1] : $token;

            if ($text === ';' && $depth === 0) {
                break;
            }
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            }
            $expression .= $text;
        }

        return [trim($expression), $index];
    }

    private function isLiteralExpression(string $expression): bool
    {
        if ($expression === '[]' || preg_match('/^array\s*\(\s*\)$/i', $expression)) {
            return false;
        }
        if (preg_match('/^(true|false|null)$/i', $expression)) {
            return false;
        }
        if (preg_match('/^[+-]?(?:\d+|\d*\.\d+)$/', $expression)
            && !preg_match('/^0\d+$/', ltrim($expression, '+-'))) {
            return false;
        }
        if (preg_match('/^(["\']).*\1$/s', $expression)) {
            return false;
        }

        return true;
    }

    /**
     * @param array<mixed> $value
     * @param list<string|int> $path
     */
    private function hasPath(array $value, array $path): bool
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return false;
            }
            $value = $value[$key];
        }

        return true;
    }

    /**
     * @param array<mixed> $value
     * @param list<string|int> $path
     */
    private function setPath(array &$value, array $path, mixed $newValue): void
    {
        $key = array_shift($path);
        if ($key === null) {
            return;
        }
        if ($path === []) {
            $value[$key] = $newValue;
            return;
        }
        if (!isset($value[$key]) || !is_array($value[$key])) {
            return;
        }
        $this->setPath($value[$key], $path, $newValue);
    }

    /**
     * Write the config file with the given array
     * @param array<mixed> $config The config array to write
     * @param ConfigFormatterInterface|null $formatter Optional formatter override
     * @return self
     */
    public function writeConfigFile(array $config, ?ConfigFormatterInterface $formatter = null): self
    {
        // Determine which formatter to use (priority: parameter > constructor > default)
        $activeFormatter = $formatter
            ?? $this->defaultFormatter
            ?? new ModernArrayFormatter();

        // Convert the array back to a string
        $configContent = "<?php\n"
        . $this->contentBeforeHeader . "\n"
        . $this->header . "\n"
        . $activeFormatter->format($config)
        . "\n"
        . $this->footer . "\n"
        . $this->contentAfterFooter;

        // Write the content back to the file
        file_put_contents((string) $this->configFilePath, $configContent);
        return $this;
    }
}
