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
 * Copyright 2026 The Horde Project (https://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see https://www.horde.org/licenses/lgpl21.
 *
 * @author    Ralf Lang <ralf.lang@ralf-lang.de>
 * @category  Horde
 * @copyright 2026 The Horde Project
 * @license   https://www.horde.org/licenses/lgpl21 LGPL 2.1
 * @package   Core
 */

namespace Horde\PhpConfigFile\Schema;

use JsonSerializable;

/**
 * Conditional fields based on switch/case values.
 *
 * Used when a SWITCH field type determines which additional
 * fields should be shown/validated.
 *
 * @author    Ralf Lang <ralf.lang@ralf-lang.de>
 * @category  Horde
 * @copyright 2026 The Horde Project
 * @license   https://www.horde.org/licenses/lgpl21 LGPL 2.1
 * @package   Core
 */
class ConditionalFields implements JsonSerializable
{
    /**
     * @param array<string, array<PropertyMetadata>> $cases Map of case values to field arrays
     */
    public function __construct(
        private readonly array $cases = [],
        private readonly array $aliases = [],
        private readonly array $unsetFields = [],
    ) {}

    public function withAliases(array $aliases): self
    {
        if ($aliases === []) {
            return $this;
        }
        return new self($this->cases, $aliases + $this->aliases, $this->unsetFields);
    }

    /**
     * Get fields for a specific case value.
     *
     * @return array<PropertyMetadata>
     */
    public function withOptions(OptionProvider $provider): self
    {
        return new self(
            array_map(
                static fn(array $fields): array => array_map(
                    static fn(PropertyMetadata $field): PropertyMetadata => $field->withOptions($provider),
                    $fields
                ),
                $this->cases
            ),
            $this->aliases,
            array_map(
                static fn(PropertyMetadata $field): PropertyMetadata => $field->withOptions($provider),
                $this->unsetFields,
            ),
        );
    }

    public function withFallback(self $fallback): self
    {
        $cases = $this->cases;
        foreach ($fallback->cases as $case => $fields) {
            if (isset($cases[$case])) {
                $cases[$case] = (new ConfigSection('', '', $cases[$case]))
                    ->withFallback(new ConfigSection('', '', $fields))
                    ->getFields();
            } else {
                $cases[$case] = $fields;
            }
        }
        $unsetFields = (new ConfigSection('', '', $this->unsetFields))
            ->withFallback(new ConfigSection('', '', $fallback->unsetFields))
            ->getFields();
        return new self($cases, $this->aliases + $fallback->aliases, $unsetFields);
    }

    public function getFieldsForCase(?string $caseValue): array
    {
        if ($caseValue === null) {
            return $this->unsetFields;
        }
        return $this->cases[$this->aliases[$caseValue] ?? $caseValue] ?? [];
    }

    /** 
     * Get all unset fields.
     *
     * @return array<PropertyMetadata> 
     */
    public function getUnsetFields(): array
    {
        return $this->unsetFields;
    }

    public function hasUnsetFields(): bool
    {
        return $this->unsetFields !== [];
    }

    /**
     * Get all available cases.
     *
     * @return array<string>
     */
    public function getCases(): array
    {
        return array_keys($this->cases);
    }

    /**
     * Check if a case exists.
     */
    public function hasCase(string $caseValue): bool
    {
        return isset($this->cases[$this->aliases[$caseValue] ?? $caseValue]);
    }

    /**
     * Export as array for JSON serialization.
     *
     * @return array<string, array<mixed>>
     */
    public function jsonSerialize(): array
    {
        $result = [];
        foreach ($this->cases as $caseValue => $fields) {
            $result[$caseValue] = array_map(
                fn(PropertyMetadata $field) => $field->jsonSerialize(),
                $fields
            );
        }
        return $result;
    }
}
