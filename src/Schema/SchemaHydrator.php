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
 * Rebuilds schema objects from their JSON representation as decoded into arrays.
 *
 * Custom validation rules are not part of that representation.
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
                ? new ConditionalFields(array_map($this->fields(...), $data['conditionalFields']))
                : null,
            objectFields: $this->fields($data['fields'] ?? []),
            aliases: $data['aliases'] ?? [],
            optionsSource: $data['optionsSource'] ?? null,
            strictOptions: $data['strict'] ?? true,
            unavailable: $data['unavailable'] ?? [],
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
