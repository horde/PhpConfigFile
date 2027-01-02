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

namespace Horde\PhpConfigFile\Schema;

use Horde\PhpConfigFile\LiteralCode;
use InvalidArgumentException;
use JsonSerializable;

/**
 * A configuration schema outlines the legal fields, values, subsystems and drivers for a Horde 6 application.
 *
 * Sections are optional and not reflected in the generated values file.
 * External users who don't need this complexity can limit their schema use to field types they need.
 */
class ConfigSchema implements JsonSerializable
{
    /**
     * @param array<ConfigSection> $sections
     * @param array<PropertyMetadata> $rootFields
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description = '',
        private readonly array $sections = [],
        private readonly array $rootFields = [],
    ) {}

    /**
     * Get all logical sections of a form.
     *
     * @return array<ConfigSection>
     **/
    public function getSections(): array
    {
        return $this->sections;
    }

    public function getSection(string $name): ?ConfigSection
    {
        foreach ($this->sections as $section) {
            if ($section->name === $name) {
                return $section;
            }
        }
        return null;
    }

    /** @return array<PropertyMetadata> */
    public function getRootFields(): array
    {
        return $this->rootFields;
    }

    /**
     * Copy of this schema with runtime options added.
     */
    public function withOptions(OptionProvider $provider): ConfigSchema
    {
        return new ConfigSchema(
            $this->name,
            $this->description,
            array_map(
                static fn(ConfigSection $section): ConfigSection => $section->withOptions($provider),
                $this->sections
            ),
            array_map(
                static fn(PropertyMetadata $field): PropertyMetadata => $field->withOptions($provider),
                $this->rootFields
            ),
        );
    }

    /**
     * Return this schema with missing sections and fields supplied by fallback.
     */
    public function withFallback(self $fallback): self
    {
        $fallbackSections = [];
        foreach ($fallback->sections as $section) {
            $fallbackSections[$section->name] = $section;
        }

        $sections = [];
        foreach ($this->sections as $section) {
            if (isset($fallbackSections[$section->name])) {
                $section = $section->withFallback($fallbackSections[$section->name]);
                unset($fallbackSections[$section->name]);
            }
            $sections[] = $section;
        }

        $fallbackFields = [];
        foreach ($fallback->rootFields as $field) {
            $fallbackFields[$field->name] = $field;
        }
        $rootFields = [];
        foreach ($this->rootFields as $field) {
            if (isset($fallbackFields[$field->name])) {
                $field = $field->withFallback($fallbackFields[$field->name]);
                unset($fallbackFields[$field->name]);
            }
            $rootFields[] = $field;
        }

        return new self(
            $this->name,
            $this->description,
            [...$sections, ...array_values($fallbackSections)],
            [...$rootFields, ...array_values($fallbackFields)],
        );
    }

    public function getField(string $path): ?PropertyMetadata
    {
        [$sectionName, $fieldName] = array_pad(explode('.', $path, 2), 2, null);
        if ($fieldName === null) {
            foreach ($this->rootFields as $field) {
                if ($field->name === $sectionName) {
                    return $field;
                }
            }
            return null;
        }
        foreach ($this->rootFields as $field) {
            if ($field->name === $sectionName) {
                return (new ConfigSection('', '', [$field]))->getField($path);
            }
        }
        $section = $this->getSection($sectionName);
        if ($section === null || $fieldName === null) {
            return null;
        }
        return $section->getField($fieldName);
    }

    /**
     * Find the field which describes a key of the values file.
     *
     * Unlike getField(), the path is the configuration path. Which conditional
     * fields apply depends on the selections present in the configuration.
     *
     * @param list<string> $path
     * @param array<string, mixed> $config
     */
    public function getActiveField(array $path, array $config): ?PropertyMetadata
    {
        if ($path === []) {
            return null;
        }
        $field = $this->findActiveField($this->rootFields, $path, $config);
        if ($field !== null || count($path) === 1) {
            return $field;
        }
        $name = array_shift($path);
        $section = $this->getSection($name);
        $values = $config[$name] ?? [];
        return $section === null
            ? null
            : $this->findActiveField($section->getFields(), $path, is_array($values) ? $values : []);
    }

    /**
     * @param array<PropertyMetadata> $fields
     * @param non-empty-list<string> $path
     * @param array<mixed> $values Configuration at the level of the fields
     */
    private function findActiveField(array $fields, array $path, array $values): ?PropertyMetadata
    {
        $name = array_shift($path);
        foreach ($this->activeFields($fields, $values) as $field) {
            if ($field->name !== $name) {
                continue;
            }
            if ($path === []) {
                return $field;
            }
            $nested = $values[$name] ?? [];
            $found = $this->findActiveField($field->objectFields, $path, is_array($nested) ? $nested : []);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * @param array<PropertyMetadata> $fields
     * @param array<mixed> $values
     * @return list<PropertyMetadata> The fields and those of their selected cases
     */
    private function activeFields(array $fields, array $values): array
    {
        $active = [];
        foreach ($fields as $field) {
            $active[] = $field;
            if ($field->conditionalFields === null) {
                continue;
            }
            if (array_key_exists($field->name, $values)) {
                $value = $field->normalizeValue($values[$field->name]);
            } else {
                $value = $field->allowUnset ? null : $this->defaultValue($field);
            }
            if ($value === null && $field->allowUnset) {
                $case = null;
            } elseif (is_scalar($value)) {
                $case = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            } else {
                continue;
            }
            $active = [
                ...$active,
                ...$this->activeFields($field->conditionalFields->getFieldsForCase($case), $values),
            ];
        }
        return $active;
    }

    /** @return array<string, mixed> */
    public function getDefaultConfig(): array
    {
        $config = $this->defaultFields($this->rootFields);
        foreach ($this->sections as $section) {
            $config[$section->name] = $this->defaultFields($section->getFields());
        }
        return $config;
    }

    /** @param array<PropertyMetadata> $fields */
    private function defaultFields(array $fields): array
    {
        $values = [];
        $this->applyDefaultFields($fields, $values);
        return $values;
    }

    /** @param array<PropertyMetadata> $fields */
    private function applyDefaultFields(array $fields, array &$values): void
    {
        foreach ($fields as $field) {
            if ($field->type === FieldType::OBJECT && $field->default === null) {
                if (!isset($values[$field->name]) || !is_array($values[$field->name])) {
                    $values[$field->name] = [];
                }
                $this->applyDefaultFields($field->objectFields, $values[$field->name]);
                continue;
            }
            $value = $this->defaultValue($field);
            if ($value !== null || $field->default !== null || $field->type === FieldType::OBJECT) {
                $values[$field->name] = $value;
            }
            if ($field->conditionalFields === null) {
                continue;
            }
            if ($value === null && $field->allowUnset) {
                $case = null;
            } elseif (is_scalar($value)) {
                $case = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            } else {
                continue;
            }
            $this->applyDefaultFields($field->conditionalFields->getFieldsForCase($case), $values);
        }
    }

    private function defaultValue(PropertyMetadata $field): mixed
    {
        if ($field->default !== null) {
            $value = $field->normalizeValue($field->default);
            if ($field->type === FieldType::PHP_CODE && is_string($value)) {
                return new LiteralCode($value);
            }
            return $value;
        }
        if ($field->type === FieldType::OBJECT) {
            return $this->defaultFields($field->objectFields);
        }
        return null;
    }

    /** @param array<string, mixed> $config */
    public function validate(array $config): ValidationResult
    {
        $errors = [];
        foreach ($this->sections as $section) {
            $values = $config[$section->name] ?? [];
            if (!is_array($values)) {
                $errors[] = "Configuration section '{$section->name}' must be an array";
                continue;
            }
            $errors = array_merge($errors, $section->validate($values)->getErrors());
        }
        $errors = array_merge($errors, self::validateFields($this->rootFields, $config));
        return new ValidationResult($errors);
    }

    /**
     * @param array<PropertyMetadata> $fields
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private static function validateFields(array $fields, array $values): array
    {
        $errors = [];
        foreach ($fields as $field) {
            $value = array_key_exists($field->name, $values) ? $values[$field->name] : $field->default;
            $errors = [...$errors, ...$field->validate($value)->getErrors()];
            if ($field->conditionalFields === null || $value === null || is_array($value)) {
                continue;
            }
            $case = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $errors = [...$errors, ...self::validateFields(
                $field->conditionalFields->getFieldsForCase($case),
                $values,
            )];
        }
        return $errors;
    }

    public function jsonSerialize(): array
    {
        $data = [
            'name' => $this->name,
            'description' => $this->description,
            'sections' => array_map(
                static fn(ConfigSection $section): array => $section->jsonSerialize(),
                $this->sections
            ),
        ];
        if ($this->rootFields !== []) {
            $data['fields'] = array_map(
                static fn(PropertyMetadata $field): array => $field->jsonSerialize(),
                $this->rootFields,
            );
        }
        return $data;
    }
}
