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
     * @param string $variable Which PHP variable name to be read in LiteralCode mode.
     * @return array<mixed> The parsed content as an array
     * @throws InvalidArgumentException If the area is invalid
     */
    public function parseContent(
        string $area = 'content',
        ReadMode $mode = ReadMode::EffectiveValue,
        string $variable = 'conf'
    ): array
    {
        if (!in_array($area, ['contentBetweenHeaderAndFooter', 'contentBeforeHeader', 'contentAfterFooter', 'content'])) {
            throw new InvalidArgumentException("Invalid area to parse from: $area");
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $variable)) {
            throw new InvalidArgumentException("Invalid variable name: $variable");
        }

        $content = $this->{$area};
        $parsed = $this->evaluateContent($content);
        if ($mode === ReadMode::LiteralCode) {
            $parsed = $this->applyLiteralCode($parsed, $content, $variable);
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
    private function applyLiteralCode(array $parsed, string $content, string $variable): array
    {
        $target =& $parsed;
        if (array_key_exists($variable, $parsed) && is_array($parsed[$variable])) {
            $target =& $parsed[$variable];
        }

        $assignments = $this->literalAssignments($content, $variable);
        foreach ($assignments as $index => $assignment) {
            if (!$assignment['literal']
                || !$this->hasPath($target, $assignment['path'])
                || $this->pathIsAssignedElsewhere($assignments, $index)
            ) {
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
    private function literalAssignments(string $content, string $variable): array
    {
        $tokens = token_get_all('<?php ' . $content);
        $assignments = [];
        $count = count($tokens);
        $variableToken = '$' . $variable;

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE || $tokens[$i][1] !== $variableToken) {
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

            $cursor = $this->skipWhitespace($tokens, $cursor);
            if (($tokens[$cursor] ?? null) !== '=') {
                continue;
            }

            [$expression, $cursor] = $this->readExpression($tokens, $cursor + 1);
            if ($expression === '') {
                continue;
            }
            if ($path === []) {
                foreach ($this->literalArrayAssignments($expression) as $assignment) {
                    $assignments[] = $assignment;
                }
                $i = $cursor;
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
     * @return list<array{path: list<string|int>, code: string, literal: bool}>
     */
    private function literalArrayAssignments(string $expression, array $prefix = []): array
    {
        $expression = trim($expression);
        if (!str_starts_with($expression, '[') || !str_ends_with($expression, ']')) {
            return [];
        }

        $assignments = [];
        foreach ($this->splitArrayEntries(substr($expression, 1, -1)) as $entry) {
            $arrow = $this->findTopLevelArrow($entry);
            if ($arrow === null) {
                continue;
            }
            $key = $this->parseArrayKey(substr($entry, 0, $arrow));
            if ($key === null) {
                continue;
            }
            $value = trim(substr($entry, $arrow + 2));
            $path = [...$prefix, $key];
            if (str_starts_with($value, '[')) {
                $assignments = [
                    ...$assignments,
                    ...$this->literalArrayAssignments($value, $path),
                ];
                continue;
            }
            $assignments[] = [
                'path' => $path,
                'code' => $value,
                'literal' => $this->isLiteralExpression($value),
            ];
        }

        return $assignments;
    }

    /**
     * @return list<string>
     */
    private function splitArrayEntries(string $value): array
    {
        $entries = [];
        $start = 0;
        $depth = 0;
        $quote = null;
        $escaped = false;
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === "'" || $character === '"') {
                $quote = $character;
            } elseif (in_array($character, ['[', '(', '{'], true)) {
                $depth++;
            } elseif (in_array($character, [']', ')', '}'], true)) {
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                $entries[] = trim(substr($value, $start, $index - $start));
                $start = $index + 1;
            }
        }
        $entries[] = trim(substr($value, $start));

        return array_values(array_filter($entries, static fn (string $entry): bool => $entry !== ''));
    }

    private function findTopLevelArrow(string $value): ?int
    {
        $depth = 0;
        $quote = null;
        $escaped = false;
        $length = strlen($value);
        for ($index = 0; $index < $length - 1; $index++) {
            $character = $value[$index];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === "'" || $character === '"') {
                $quote = $character;
            } elseif (in_array($character, ['[', '(', '{'], true)) {
                $depth++;
            } elseif (in_array($character, [']', ')', '}'], true)) {
                $depth--;
            } elseif ($character === '=' && $value[$index + 1] === '>' && $depth === 0) {
                return $index;
            }
        }

        return null;
    }

    private function parseArrayKey(string $key): string|int|null
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        if (($key[0] === "'" && substr($key, -1) === "'")
            || ($key[0] === '"' && substr($key, -1) === '"')) {
            return stripcslashes(substr($key, 1, -1));
        }
        if (preg_match('/^-?\d+$/', $key)) {
            return (int) $key;
        }

        return null;
    }

    /**
     * Handle multiple assignments to the same key
     *
     * TODO: This is probably naive/incomplete. Needs proper coverage with many scenarios to find out what we are missing.
     *
     * @param list<array{path: list<string|int>, code: string, literal: bool}> $assignments
     */
    private function pathIsAssignedElsewhere(array $assignments, int $current): bool
    {
        $path = $assignments[$current]['path'];
        foreach ($assignments as $index => $assignment) {
            if ($index === $current) {
                continue;
            }
            if ($this->pathsOverlap($path, $assignment['path'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string|int> $left
     * @param list<string|int> $right
     */
    private function pathsOverlap(array $left, array $right): bool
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
            if (is_array($token)
                && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
            ) {
                continue;
            }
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
        if (preg_match('/^(?:\[\s*.*\s*\]|array\s*\(.*\))$/is', $expression)) {
            return false;
        }
        if (preg_match('/^(true|false|null)$/i', $expression)) {
            return false;
        }
        if (preg_match('/^[+-]?(?:\d+|\d*\.\d+)$/', $expression)
            && !preg_match('/^0\d+$/', ltrim($expression, '+-'))) {
            return false;
        }
        if (str_starts_with($expression, "'") || str_starts_with($expression, '"')) {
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
        $sections = ['<?php'];
        if (trim($this->contentBeforeHeader) !== '') {
            $sections[] = rtrim($this->contentBeforeHeader, "\r\n");
        }
        $sections[] = (string) $this->header;
        $sections[] = rtrim($activeFormatter->format($config), "\r\n");
        $sections[] = (string) $this->footer;
        if (trim($this->contentAfterFooter) !== '') {
            $sections[] = ltrim($this->contentAfterFooter, "\r\n");
        }
        $configContent = implode("\n", $sections) . "\n";

        // Write the content back to the file
        file_put_contents((string) $this->configFilePath, $configContent);
        return $this;
    }
}
