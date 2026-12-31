<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile;

/**
 * A leaf element which must hold an integer value.
 * 
 * @deprecated use Schema namespace. Will be removed in FW 7.0
 */
class IntegerElement implements LeafElement
{
    use LeafElementTrait;
    private int $value;

    public function __construct(ParentElement $parent, string $name, int $value)
    {
        $this->value = $value;
        $this->name = $name;
        $this->parent = $parent;
    }

    public function getValue(): int
    {
        return $this->value;
    }

    public function setValue(?int $value): void
    {
        $this->value = $value;
    }

    public function toPhpValue(): int
    {
        return $this->value;
    }

    public function isSerializable(): bool
    {
        return true; // Integer elements can always be serialized.
    }
}
