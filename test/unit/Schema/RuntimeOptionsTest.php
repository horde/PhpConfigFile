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

namespace Horde\PhpConfigFile\Test\Unit\Schema;

use Horde\PhpConfigFile\Schema\ConditionalFields;
use Horde\PhpConfigFile\Schema\ConfigSchema;
use Horde\PhpConfigFile\Schema\ConfigSection;
use Horde\PhpConfigFile\Schema\FieldType;
use Horde\PhpConfigFile\Schema\OptionProvider;
use Horde\PhpConfigFile\Schema\PropertyMetadata;
use Horde\PhpConfigFile\Schema\SchemaHydrator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PropertyMetadata::class)]
#[CoversClass(SchemaHydrator::class)]
final class RuntimeOptionsTest extends TestCase
{
    public function testRuntimeOptionsAreResolvedBelowSwitchesAndObjects(): void
    {
        $resolved = $this->schema()->withOptions($this->provider(['imp' => 'Mail']));

        $this->assertSame(['imp' => 'Mail'], $resolved->getField('auth.driver.params.app')?->options);
        $this->assertTrue($resolved->validate($this->config('imp'))->isValid());
        $this->assertFalse($resolved->validate($this->config('nope'))->isValid());
    }

    public function testUnresolvedSourceDoesNotRestrictValues(): void
    {
        $resolved = $this->schema()->withOptions($this->provider(null));

        $this->assertTrue($resolved->validate($this->config('anything'))->isValid());
    }

    public function testSuggestionsDoNotRestrictValues(): void
    {
        $field = new PropertyMetadata('blocks', FieldType::MULTI_ENUM, optionsSource: 'x', strictOptions: false);

        $this->assertTrue($field->withOptions($this->provider(['a' => 'A']))->validate(['b'])->isValid());
    }

    public function testSchemaSurvivesTheWireFormat(): void
    {
        $schema = $this->schema()->withOptions($this->provider(['imp' => 'Mail']));
        $wire = json_encode($schema);

        $rebuilt = (new SchemaHydrator())->schema(json_decode($wire, true));

        $this->assertSame($wire, json_encode($rebuilt));
        $this->assertFalse($rebuilt->validate($this->config('nope'))->isValid());
    }

    private function schema(): ConfigSchema
    {
        return new ConfigSchema('test', '', [
            new ConfigSection('auth', '', [
                new PropertyMetadata(
                    name: 'driver',
                    type: FieldType::SWITCH,
                    options: ['application' => 'Application'],
                    conditionalFields: new ConditionalFields([
                        'application' => [
                            new PropertyMetadata('params', FieldType::OBJECT, objectFields: [
                                new PropertyMetadata('app', FieldType::ENUM, required: true, optionsSource: 'apps'),
                            ]),
                        ],
                    ]),
                    aliases: ['app' => 'application'],
                ),
            ]),
        ]);
    }

    private function config(string $app): array
    {
        return ['auth' => ['driver' => 'application', 'params' => ['app' => $app]]];
    }

    private function provider(?array $options): OptionProvider
    {
        return new class ($options) implements OptionProvider {
            public function __construct(private readonly ?array $options) {}

            public function getOptions(string $source): ?array
            {
                return $this->options;
            }
        };
    }
}
