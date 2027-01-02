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
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author    Ralf Lang <ralf.lang@ralf-lang.de>
 * @category  Horde
 * @copyright 2026 The Horde Project
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 * @package   Core
 */

namespace Horde\PhpConfigFile\Schema;

use JsonSerializable;

/**
 * Metadata for a single configuration property.
 *
 * Describes the type, validation rules, defaults and documentation
 * for a configuration field.
 *
 * @author    Ralf Lang <ralf.lang@ralf-lang.de>
 * @category  Horde
 * @copyright 2026 The Horde Project
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 * @package   Core
 */
class PropertyMetadata implements JsonSerializable
{
    public readonly ?ConditionalFields $conditionalFields;

    /**
     * @param array<string, mixed> $options Available options for ENUM/MULTI_ENUM types
     * @param array<ValidationRule> $validationRules Custom validation rules
     * @param array<PropertyMetadata> $objectFields Fields for OBJECT values
     * @param array<string, string> $aliases Alternative values mapped to canonical values
     * @param string|null $optionsSource Name of runtime options, see OptionProvider
     * @param bool $strictOptions True: Values outside the runtime options are rejected
     * @param bool $optionsResolved True: Runtime option source was resolved
     * @param array<string, string> $unavailable Options which cannot work here with the reason
     * @param bool $allowUnset True: A null selection is a valid explicit choice
     * @param bool $nativeBooleans Convert the strings "true" and "false" to booleans
     */
    public function __construct(
        public readonly string $name,
        public readonly FieldType $type,
        public readonly string $description = '',
        public readonly bool $required = false,
        public readonly mixed $default = null,
        public readonly array $options = [],
        ?ConditionalFields $conditionalFields = null,
        public readonly array $validationRules = [],
        public readonly array $objectFields = [],
        public readonly array $aliases = [],
        public readonly ?string $optionsSource = null,
        public readonly bool $strictOptions = true,
        public readonly bool $optionsResolved = false,
        public readonly array $unavailable = [],
        public readonly bool $allowUnset = false,
        public readonly bool $nativeBooleans = false,
    ) {
        $this->conditionalFields = $conditionalFields?->withAliases($aliases);
    }

    /**
     * Copy of this field and all fields below it with runtime options added.
     */
    public function withOptions(OptionProvider $provider): self
    {
        $options = $this->options;
        $optionsResolved = $this->optionsResolved;
        if ($this->optionsSource !== null) {
            $providedOptions = $provider->getOptions($this->optionsSource);
            if ($providedOptions !== null) {
                $options += $providedOptions;
                $optionsResolved = true;
            }
        }

        return new self(
            $this->name,
            $this->type,
            $this->description,
            $this->required,
            $this->default,
            $options,
            $this->conditionalFields?->withOptions($provider),
            $this->validationRules,
            array_map(static fn(self $field): self => $field->withOptions($provider), $this->objectFields),
            $this->aliases,
            $this->optionsSource,
            $this->strictOptions,
            $optionsResolved,
            $this->unavailable,
            $this->allowUnset,
            $this->nativeBooleans,
        );
    }

    public function withFallback(self $fallback): self
    {
        $conditionalFields = match (true) {
            $this->conditionalFields !== null && $fallback->conditionalFields !== null
                => $this->conditionalFields->withFallback($fallback->conditionalFields),
            $this->conditionalFields !== null => $this->conditionalFields,
            default => $fallback->conditionalFields,
        };
        $objectFields = (new ConfigSection('', '', $this->objectFields))
            ->withFallback(new ConfigSection('', '', $fallback->objectFields))
            ->getFields();

        return new self(
            $this->name,
            $this->type,
            $this->description !== '' ? $this->description : $fallback->description,
            $this->required,
            $this->default ?? $fallback->default,
            $fallback->options + $this->options,
            $conditionalFields,
            [...$fallback->validationRules, ...$this->validationRules],
            $objectFields,
            $this->aliases + $fallback->aliases,
            $this->optionsSource ?? $fallback->optionsSource,
            $this->strictOptions,
            $this->optionsResolved || $fallback->optionsResolved,
            $this->unavailable + $fallback->unavailable,
            $this->allowUnset || $fallback->allowUnset,
            $this->nativeBooleans,
        );
    }

    public function normalizeValue(mixed $value): mixed
    {
        if ($this->type === FieldType::MULTI_ENUM && is_array($value)) {
            return array_map(fn($item) => is_string($item) ? ($this->aliases[$item] ?? $item) : $item, $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        $value = $this->aliases[$value] ?? $value;
        if ($this->type === FieldType::INTEGER && $this->options !== []
            && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1
            && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }
        if ($this->nativeBooleans) {
            return match ($value) {
                'true' => true,
                'false' => false,
                default => $value,
            };
        }
        return $value;
    }

    /**
     * Validate a value against this property's metadata.
     */
    public function validate(mixed $value): ValidationResult
    {
        $value = $this->normalizeValue($value);
        $errors = [];

        // Check if required field is missing
        $emptyOptionAllowed = $value === ''
            && in_array($this->type, [FieldType::ENUM, FieldType::SWITCH], true)
            && array_key_exists('', $this->options)
            && !array_key_exists('', $this->unavailable);
        if ($this->required
            && ($value === null || $value === '')
            && !($value === null && $this->allowUnset)
            && !$emptyOptionAllowed) {
            $errors[] = "Property '{$this->name}' is required but not provided";
            return new ValidationResult($errors);
        }

        // A missing object is validated like an empty one, so that required
        // fields inside it are still reported.
        if ($this->type === FieldType::OBJECT && $value === null) {
            $value = [];
        }

        // Skip further validation if value is null and not required
        if ($value === null || ($value === '' && $this->type !== FieldType::OBJECT)) {
            return new ValidationResult([]);
        }

        // Type validation
        $typeResult = $this->validateType($value);
        if (!$typeResult->isValid()) {
            $errors = array_merge($errors, $typeResult->getErrors());
        }

        // Custom validation rules
        foreach ($this->validationRules as $rule) {
            $ruleResult = $rule->validate($value);
            if (!$ruleResult->isValid()) {
                $errors = array_merge($errors, $ruleResult->getErrors());
            }
        }

        return new ValidationResult($errors);
    }

    /**
     * Validate value against the field type.
     */
    private function validateType(mixed $value): ValidationResult
    {
        $errors = [];

        match ($this->type) {
            FieldType::INTEGER => $this->validateInteger($value, $errors),
            FieldType::BOOLEAN => $this->validateBoolean($value, $errors),
            FieldType::ENUM => $this->validateEnum($value, $errors),
            FieldType::MULTI_ENUM => $this->validateMultiEnum($value, $errors),
            FieldType::OBJECT => $this->validateObject($value, $errors),
            default => null,
        };

        return new ValidationResult($errors);
    }

    /** @param array<string> $errors */
    private function validateObject(mixed $value, array &$errors): void
    {
        if (!is_array($value)) {
            $errors[] = "Property '{$this->name}' must be an object";
            return;
        }
        $errors = array_merge($errors, self::validateObjectFields($this->objectFields, $value));
    }

    /**
     * Validate fields of an object.
     *
     * @param array<PropertyMetadata> $fields
     * @param array<mixed> $values
     * @return array<string>
     */
    private static function validateObjectFields(array $fields, array $values): array
    {
        $errors = [];
        foreach ($fields as $field) {
            $value = array_key_exists($field->name, $values) ? $values[$field->name] : $field->default;
            $errors = array_merge($errors, $field->validate($value)->getErrors());
            if ($field->conditionalFields === null || $value === null || is_array($value)) {
                continue;
            }
            $case = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $errors = array_merge(
                $errors,
                self::validateObjectFields($field->conditionalFields->getFieldsForCase($case), $values),
            );
        }
        return $errors;
    }

    /**
     * Validate integer type.
     *
     * @param array<string> $errors
     */
    private function validateInteger(mixed $value, array &$errors): void
    {
        if (!is_int($value) && !is_numeric($value)) {
            $errors[] = "Property '{$this->name}' must be an integer, got: " . gettype($value);
        } elseif ($this->options !== [] && (!is_int($value) || !$this->acceptsOption($value))) {
            $errors[] = "Property '{$this->name}' must be one of: " . implode(', ', array_keys($this->options));
        }
    }

    /**
     * Validate boolean type.
     *
     * @param array<string> $errors
     */
    private function validateBoolean(mixed $value, array &$errors): void
    {
        if (!is_bool($value) && !in_array($value, [0, 1, '0', '1', 'true', 'false'], true)) {
            $errors[] = "Property '{$this->name}' must be a boolean, got: " . gettype($value);
        }
    }

    /**
     * Validate enum type.
     *
     * @param array<string> $errors
     */
    private function validateEnum(mixed $value, array &$errors): void
    {
        // conf.xml writes the enum values "true" and "false" as booleans.
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        if ((!is_string($value) && !is_int($value)) || !$this->acceptsOption($value)) {
            $errors[] = "Property '{$this->name}' must be one of: " . implode(', ', array_keys($this->options));
        }
    }

    /**
     * Validate MultiEnum type.
     *
     * @param array<string> $errors
     */
    private function validateMultiEnum(mixed $value, array &$errors): void
    {
        if (!is_array($value)) {
            $errors[] = "Property '{$this->name}' must be an array";
            return;
        }

        foreach ($value as $item) {
            if (!is_string($item) && !is_int($item) || !$this->acceptsOption($item)) {
                $errors[] = "Property '{$this->name}' contains invalid value: {$item}";
            }
        }
    }

    private function acceptsOption(int|string $value): bool
    {
        // Runtime options which are only suggestions or unresolved do not restrict.
        if ($this->optionsSource !== null && !$this->strictOptions) {
            return true;
        }
        if ($this->optionsSource !== null && !$this->optionsResolved && $this->options === []) {
            return true;
        }
        return array_key_exists($value, $this->options) && !array_key_exists($value, $this->unavailable);
    }

    /**
     * Export metadata as array for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = [
            'name' => $this->name,
            'type' => $this->type->value,
            'description' => $this->description,
            'required' => $this->required,
        ];

        if ($this->default !== null) {
            $data['default'] = $this->default;
        }

        if (!empty($this->options)) {
            $data['options'] = $this->options;
        }

        if ($this->conditionalFields !== null) {
            $data['conditionalFields'] = $this->conditionalFields;
            if ($this->conditionalFields->hasUnsetFields()) {
                $data['unsetConditionalFields'] = $this->conditionalFields->getUnsetFields();
            }
        }
        if ($this->aliases !== []) {
            $data['aliases'] = $this->aliases;
        }
        if ($this->objectFields !== []) {
            $data['fields'] = $this->objectFields;
        }
        if ($this->optionsSource !== null) {
            $data['optionsSource'] = $this->optionsSource;
            $data['strict'] = $this->strictOptions;
            $data['optionsResolved'] = $this->optionsResolved;
        }
        if ($this->unavailable !== []) {
            $data['unavailable'] = $this->unavailable;
        }
        if ($this->allowUnset) {
            $data['allowUnset'] = true;
        }
        if ($this->nativeBooleans) {
            $data['nativeBooleans'] = true;
        }

        return $data;
    }
}
