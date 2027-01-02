<?php


/**
 * Copyright 2025-2026 The Horde Project (https://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL-2.1-only). If you
 * did not receive this file, see https://www.horde.org/licenses/lgpl21.
 *
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  https://www.horde.org/licenses/lgpl21 LGPL-2.1-only
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile;

use Horde\PhpConfigFile\Formatter\ModernArrayFormatter;
use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;
use Horde\PhpConfigFile\Parser\MarkerRegions;
use Horde\PhpConfigFile\Parser\PhpParser;
use Horde\PhpConfigFile\Parser\SourceText;
use Horde\PhpConfigFile\Parser\SourceEditor;
use Horde\PhpConfigFile\Parser\SyntaxTree;
use Horde\PhpConfigFile\Parser\Semantic\AssignmentIndex;
use Horde\PhpConfigFile\Parser\TokenBuffer;
use Horde\PhpConfigFile\Parser\TextEdit;
use Stringable;
use RuntimeException;
use InvalidArgumentException;

use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function strpos;
use function substr;
use function str_starts_with;
use function trim;
use function ltrim;
use function get_defined_vars;
use function in_array;

/**
 * Read and write a horde style config file.
 * One or multiple deep arrays between header and footer comments.
 * The original content before the header and after the footer will be preserved.
 * Values usually are anchored below a single top level variable name.
 */
class PhpConfigFile
{
    private string $contentBeforeHeader = '';
    private string $contentAfterFooter = '';
    private string $contentBetweenHeaderAndFooter = '';
    private string $content = '';
    private string $untrustedContent = '';
    private ?ConfigFormatterInterface $defaultFormatter = null;
    private ?SyntaxTree $syntaxTree = null;
    private ?MarkerRegions $markerRegions = null;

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

    public function getSyntaxTree(): ?SyntaxTree
    {
        return $this->syntaxTree;
    }

    public function getMarkerRegions(): ?MarkerRegions
    {
        return $this->markerRegions;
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
        $this->content = $configContent;
        $this->syntaxTree = (new PhpParser())->parse($configContent);
        $this->markerRegions = MarkerRegions::locate(
            new SourceText($configContent),
            (string) $this->header,
            (string) $this->footer,
        );
        $source = $this->syntaxTree->source;
        $this->contentBeforeHeader = $this->markerRegions->get('contentBeforeHeader')->text($source);
        $this->contentBetweenHeaderAndFooter = $this->markerRegions->get('contentBetweenHeaderAndFooter')->text($source);
        $this->contentAfterFooter = $this->markerRegions->get('contentAfterFooter')->text($source);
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
        $this->untrustedContent = $this->executableContent($content);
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

    private function executableContent(string $content): string
    {
        $edits = [];
        foreach (TokenBuffer::tokenize($content)->all() as $token) {
            if (!in_array($token->id, [T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_INLINE_HTML], true)) {
                continue;
            }
            $edits[] = TextEdit::delete($token->span());
        }

        return (new SourceEditor())->apply(new SourceText($content), $edits)->value();
    }

    /**
     * Replace PHP expression assignments with their source representation.
     *
     * @param array<mixed> $parsed
     * @return array<mixed>
     */
    private function applyLiteralCode(array $parsed, string $content, string $variable): array
    {
        $target = & $parsed;
        if (array_key_exists($variable, $parsed) && is_array($parsed[$variable])) {
            $target = & $parsed[$variable];
        }

        $tree = (new PhpParser())->parse($content);
        $assignments = (new AssignmentIndex())->literalAssignments($tree, $variable);
        foreach ($assignments as $index => $assignment) {
            if (!$assignment['literal']
                || !$this->hasPath($target, $assignment['path'])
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
     * @param list<list<string|int>> $removedPaths Paths to remove from a php configuration
     * @return self
     */
    public function writeConfigFile(
        array $config,
        ?ConfigFormatterInterface $formatter = null,
        array $removedPaths = [],
    ): self {
        // Determine which formatter to use (priority: parameter > constructor > default)
        $activeFormatter = $formatter
            ?? $this->defaultFormatter
            ?? new ModernArrayFormatter();

        $formattedContent = null;
        $sourcePreservingWholeFile = false;
        if ($activeFormatter instanceof ClassicHordeFormatter && $this->markerRegions !== null) {
            $hasMarkers = strpos($this->content, (string) $this->header) !== false
                || strpos($this->content, (string) $this->footer) !== false;
            $managedContent = $hasMarkers ? $this->contentBetweenHeaderAndFooter : $this->content;
            $managedTree = (new PhpParser())->parse($managedContent);
            $formattedContent = $activeFormatter->formatSource($managedTree, $config, removedPaths: $removedPaths);
            $sourcePreservingWholeFile = !$hasMarkers;
        }
        if ($sourcePreservingWholeFile) {
            file_put_contents((string) $this->configFilePath, $formattedContent);
            return $this;
        }

        // Convert the array back to a string
        $beforeHeader = rtrim($this->contentBeforeHeader, "\r\n");
        $hasOpeningTag = preg_match('/^\s*<\?(?:php\b|=)?/i', $beforeHeader) === 1;
        $sections = $hasOpeningTag ? [$beforeHeader] : ['<?php'];
        if (!$hasOpeningTag && trim($beforeHeader) !== '') {
            $sections[] = $beforeHeader;
        }
        $sections[] = (string) $this->header;
        $formatted = $formattedContent ?? $activeFormatter->format($config);
        if ($formattedContent !== null) {
            $formatted = str_starts_with($formatted, "\r\n")
                ? substr($formatted, 2)
                : (str_starts_with($formatted, "\n") ? substr($formatted, 1) : $formatted);
        }
        $sections[] = rtrim($formatted, "\r\n");
        $sections[] = (string) $this->footer;
        if (trim($this->contentAfterFooter) !== '') {
            $sections[] = rtrim(ltrim($this->contentAfterFooter, "\r\n"), "\r\n");
        }
        $configContent = implode("\n", $sections) . "\n";

        // Write the content back to the file
        file_put_contents((string) $this->configFilePath, $configContent);
        return $this;
    }
}
