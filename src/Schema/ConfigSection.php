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

use JsonSerializable;

/**
 * A section structure inside a Config Schema.
 *
 * Sections are logical groupings, invisible in the rendered PHP file.
 */
final class ConfigSection implements JsonSerializable
{
    /**
     * @param array<PropertyMetadata> $fields
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description = '',
        private readonly array $fields = [],
    ) {}

    /** @return array<PropertyMetadata> */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function withOptions(OptionProvider $provider): self
    {
        return new self(
            $this->name,
            $this->description,
            array_map(
                static fn(PropertyMetadata $field): PropertyMetadata => $field->withOptions($provider),
                $this->fields
            ),
        );
    }

    public function withFallback(self $fallback): self
    {
        $fallbackFields = [];
        foreach ($fallback->fields as $field) {
            $fallbackFields[$field->name] = $field;
        }

        $fields = [];
        foreach ($this->fields as $field) {
            if (isset($fallbackFields[$field->name])) {
                $field = $field->withFallback($fallbackFields[$field->name]);
                unset($fallbackFields[$field->name]);
            }
            $fields[] = $field;
        }

        return new self(
            $this->name,
            $this->description !== '' ? $this->description : $fallback->description,
            [...$fields, ...array_values($fallbackFields)],
        );
    }

    public function getField(string $name): ?PropertyMetadata
    {
        return $this->getFieldPath(explode('.', $name));
    }

    /** @param array<string> $parts */
    private function getFieldPath(array $parts): ?PropertyMetadata
    {
        $name = array_shift($parts);
        foreach ($this->fields as $field) {
            if ($field->name !== $name) {
                continue;
            }
            if ($parts === []) {
                return $field;
            }
            if ($field->objectFields !== []) {
                $nested = (new self($this->name, $this->description, $field->objectFields))
                    ->getFieldPath($parts);
                if ($nested !== null) {
                    return $nested;
                }
            }
            if ($field->conditionalFields === null) {
                return null;
            }
            $unset = (new self($this->name, $this->description, $field->conditionalFields->getFieldsForCase(null)))
                ->getFieldPath($parts);
            if ($unset !== null) {
                return $unset;
            }
            foreach ($field->conditionalFields->getCases() as $case) {
                $nested = (new self($this->name, $this->description, $field->conditionalFields->getFieldsForCase($case)))
                    ->getFieldPath($parts);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }
        return null;
    }

    /** @param array<string, mixed> $values */
    public function validate(array $values): ValidationResult
    {
        $errors = [];
        foreach ($this->fields as $field) {
            $value = array_key_exists($field->name, $values) ? $values[$field->name] : $field->default;
            $errors = array_merge($errors, $field->validate($value)->getErrors());
            $errors = array_merge($errors, $this->validateConditional($field, $values));
        }
        return new ValidationResult($errors);
    }

    private function validateConditional(PropertyMetadata $field, array $values): array
    {
        if ($field->conditionalFields === null) {
            return [];
        }
        $value = array_key_exists($field->name, $values) ? $values[$field->name] : $field->default;
        if ($value === null) {
            return [];
        }
        $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        $section = new self($this->name, $this->description, $field->conditionalFields->getFieldsForCase($value));
        return $section->validate($values)->getErrors();
    }

    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'fields' => array_map(
                static fn(PropertyMetadata $field): array => $field->jsonSerialize(),
                $this->fields
            ),
        ];
    }
}
