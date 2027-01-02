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

use InvalidArgumentException;

/**
 * Build schema objects from array data
 *
 * A schema can be dumped to a wire format such as JSON or YAML.
 * After unserializinging these transport formats to array, this hydrator
 * converts them back to a static schema.
 * This process eliminates custom validation rules and turns runtime options into unconditional options.
 *
 * The hydrator allows client-side php code to validate input before sending it over the wire
 * or to provide context help on legal values.
 */
final class SchemaHydrator
{
    /** @param array<mixed> $data */
    public function schema(array $data): ConfigSchema
    {
        return new ConfigSchema(
            $this->name($data),
            $data['description'] ?? '',
            array_map($this->section(...), array_values($data['sections'] ?? [])),
            $this->fields($data['fields'] ?? []),
        );
    }

    /** @param array<mixed> $data */
    public function section(array $data): ConfigSection
    {
        return new ConfigSection(
            $this->name($data),
            $data['description'] ?? '',
            $this->fields($data['fields'] ?? []),
        );
    }

    /** @param array<mixed> $data */
    public function field(array $data): PropertyMetadata
    {
        $type = FieldType::tryFrom((string) ($data['type'] ?? ''))
            ?? throw new InvalidArgumentException('Unknown field type in schema data.');

        return new PropertyMetadata(
            name: $this->name($data),
            type: $type,
            description: $data['description'] ?? '',
            required: $data['required'] ?? false,
            default: $data['default'] ?? null,
            options: $data['options'] ?? [],
            conditionalFields: isset($data['conditionalFields'])
                ? new ConditionalFields(
                    array_map($this->fields(...), $data['conditionalFields']),
                    [],
                    $this->fields($data['unsetConditionalFields'] ?? []),
                )
                : null,
            objectFields: $this->fields($data['fields'] ?? []),
            aliases: $data['aliases'] ?? [],
            optionsSource: $data['optionsSource'] ?? null,
            strictOptions: $data['strict'] ?? true,
            optionsResolved: $data['optionsResolved'] ?? false,
            unavailable: $data['unavailable'] ?? [],
            allowUnset: $data['allowUnset'] ?? false,
            nativeBooleans: $data['nativeBooleans'] ?? false,
        );
    }

    /**
     * @param array<mixed> $data
     * @return list<PropertyMetadata>
     */
    private function fields(array $data): array
    {
        return array_map($this->field(...), array_values($data));
    }

    /** @param array<mixed> $data */
    private function name(array $data): string
    {
        if (!is_string($data['name'] ?? null)) {
            throw new InvalidArgumentException('Schema data lacks a name.');
        }
        return $data['name'];
    }
}
