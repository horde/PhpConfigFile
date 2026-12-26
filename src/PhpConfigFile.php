<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile;

use Horde\PhpConfigFile\Formatter\ModernArrayFormatter;
use Stringable;
use RuntimeException;
use InvalidArgumentException;

use function array_key_exists;
use function array_shift;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function get_defined_vars;
use function implode;
use function in_array;
use function is_array;
use function ltrim;
use function preg_match;
use function rtrim;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;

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
     * Parse the content of an area into an array of the variables it defines.
     *
     * In `ReadMode::EffectiveValue` (default) the content is evaluated and the
     * resulting values are returned, exactly as PHP sees them at runtime.
     *
     * In `ReadMode::LiteralCode` the values are evaluated the same way, then
     * every top-level assignment to `$variable` whose right-hand side is an
     * expression (a constant, a `$_SERVER` lookup, an octal number, a
     * `??` chain, a concatenation, ...) is replaced by a LiteralCode object
     * holding the source text. Writing the result back with a formatter
     * reproduces the expression instead of the value it happened to have
     * when the file was read. Plain strings, decimal numbers, booleans and
     * null keep their evaluated value. Array literals are expanded into their
     * entries; the array itself is never wrapped.
     *
     * An expression is only kept when it is the last write to its key path
     * (or to an ancestor or descendant of it) in the scanned content and when
     * the statement is not nested in braces. Otherwise the effective value is
     * returned, so the written file always evaluates to the same values as
     * the original on the host it was read on.
     *
     * Only writes to `$variable` are scanned; other variables in the same
     * content are always returned with their effective values.
     *
     * @param string $area The area to parse from. Can be 'contentBetweenHeaderAndFooter', 'contentBeforeHeader', 'contentAfterFooter', or 'content'.
     * @param ReadMode $mode Whether to keep expressions as LiteralCode
     * @param string $variable Which PHP variable to scan in LiteralCode mode
     * @return array<mixed> The parsed content as an array
     * @throws InvalidArgumentException If the area or the variable name is invalid
     */
    public function parseContent(
        string $area = 'content',
        ReadMode $mode = ReadMode::EffectiveValue,
        string $variable = 'conf'
    ): array {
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
        if (!array_key_exists($variable, $parsed) || !is_array($parsed[$variable])) {
            return $parsed;
        }
        $target = &$parsed[$variable];

        $assignments = (new LiteralAssignmentScanner())->scan($content, $variable);
        foreach ($assignments as $index => $assignment) {
            if (!$assignment['literal']
                || $assignment['depth'] !== 0
                || !$this->hasPath($target, $assignment['path'])
                || LiteralAssignmentScanner::overwrittenLater($assignments, $index)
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
