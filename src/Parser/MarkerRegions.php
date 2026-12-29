<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

/**
 * MarkerRegions locate and manage specific regions in the source text.
 *
 * A canonical config file may have a start and end marker for the machine editable region.
 * Text above the header and below the footer must not be edited and for the purpose of UI may need to be ignored or evaluated.
 */
final readonly class MarkerRegions
{
    /**
     * @param array<string, SourceRegion> $regions
     */
    private function __construct(
        private array $regions,
    ) {}

    public static function locate(SourceText $source, string $header, string $footer): self
    {
        $content = $source->value();
        $headerStart = strpos($content, $header);
        $headerEnd = $headerStart === false ? 0 : $headerStart + strlen($header);
        $footerStart = strpos($content, $footer);
        $footerEnd = $footerStart === false ? strlen($content) : $footerStart + strlen($footer);

        return new self([
            'content' => new SourceRegion(
                'content',
                new SourceSpan(0, strlen($content)),
            ),
            'contentBeforeHeader' => new SourceRegion(
                'contentBeforeHeader',
                new SourceSpan(0, $headerStart === false ? 0 : $headerStart),
            ),
            'contentBetweenHeaderAndFooter' => new SourceRegion(
                'contentBetweenHeaderAndFooter',
                new SourceSpan($headerEnd, max($headerEnd, $footerStart === false ? strlen($content) : $footerStart)),
            ),
            'contentAfterFooter' => new SourceRegion(
                'contentAfterFooter',
                new SourceSpan($footerStart === false ? strlen($content) : $footerEnd, strlen($content)),
            ),
        ]);
    }

    public function get(string $name): SourceRegion
    {
        return $this->regions[$name];
    }

    /**
     * @return array<string, SourceRegion>
     */
    public function all(): array
    {
        return $this->regions;
    }
}
