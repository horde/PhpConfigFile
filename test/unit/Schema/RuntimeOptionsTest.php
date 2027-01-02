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

use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;
use Horde\PhpConfigFile\LiteralCode;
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

    public function testResolvedEmptyOptionsRejectValues(): void
    {
        $field = new PropertyMetadata('app', FieldType::ENUM, optionsSource: 'x');
        $resolved = $field->withOptions($this->provider([]));

        $this->assertTrue($resolved->optionsResolved);
        $this->assertFalse($resolved->validate('unknown')->isValid());
    }

    public function testEmptyStringAndUnsetSwitchValuesRemainDistinctOnTheWire(): void
    {
        $field = new PropertyMetadata(
            name: 'driver',
            type: FieldType::SWITCH,
            required: true,
            options: ['' => 'None', 'file' => 'Filesystem'],
            conditionalFields: new ConditionalFields([], [], [
                new PropertyMetadata('ignored_when_unset', FieldType::TEXT),
            ]),
            allowUnset: true,
        );
        $schema = new ConfigSchema('test', '', [new ConfigSection('storage', '', [$field])]);

        $this->assertTrue($field->validate('')->isValid());
        $this->assertTrue($field->validate(null)->isValid());
        $this->assertSame('', $field->normalizeValue(''));
        $this->assertNotNull($schema->getField('storage.driver.ignored_when_unset'));
        $this->assertArrayNotHasKey('driver', $schema->getDefaultConfig()['storage']);

        $wire = json_encode($schema);
        $rebuilt = (new SchemaHydrator())->schema(json_decode($wire, true));

        $this->assertSame($wire, json_encode($rebuilt));
        $this->assertTrue($rebuilt->getField('storage.driver')?->allowUnset);
        $this->assertArrayHasKey('', $rebuilt->getField('storage.driver')?->options ?? []);
        $this->assertTrue($rebuilt->validate(['storage' => ['driver' => '']])->isValid());
        $this->assertTrue($rebuilt->validate(['storage' => ['driver' => null]])->isValid());
    }

    public function testRootFieldsKeepTheirConfigurationShape(): void
    {
        $schema = new ConfigSchema('test', '', [], [
            new PropertyMetadata('vhosts', FieldType::BOOLEAN, default: false),
            new PropertyMetadata(
                name: 'cachecss',
                type: FieldType::SWITCH,
                options: ['false' => 'No', 'true' => 'Yes'],
                conditionalFields: new ConditionalFields([
                    'true' => [
                        new PropertyMetadata('params', FieldType::OBJECT, objectFields: [
                            new PropertyMetadata('url_version_param', FieldType::BOOLEAN),
                        ]),
                    ],
                ]),
            ),
        ]);

        $this->assertNotNull($schema->getField('vhosts'));
        $this->assertNotNull($schema->getField('cachecss.params.url_version_param'));
        $this->assertSame(['vhosts' => false], $schema->getDefaultConfig());
        $this->assertTrue($schema->validate(['vhosts' => true])->isValid());

        $wire = json_encode($schema);
        $rebuilt = (new SchemaHydrator())->schema(json_decode($wire, true));
        $this->assertSame($wire, json_encode($rebuilt));
        $this->assertSame(['vhosts' => false], $rebuilt->getDefaultConfig());
    }

    public function testPhpCodeDefaultsRemainLiteralExpressions(): void
    {
        $schema = new ConfigSchema('test', '', [
            new ConfigSection('general', '', [
                new PropertyMetadata('debug_level', FieldType::PHP_CODE, default: 'E_ALL & ~E_NOTICE'),
            ]),
        ]);

        $config = $schema->getDefaultConfig();
        $this->assertInstanceOf(LiteralCode::class, $config['general']['debug_level']);
        $this->assertSame(
            "\$conf['general']['debug_level'] = E_ALL & ~E_NOTICE;\n",
            (new ClassicHordeFormatter())->format(['conf' => $config]),
        );
    }

    public function testNativeBooleansAreOptInAndSurviveSchemaCopies(): void
    {
        $ordinary = new PropertyMetadata('ordinary', FieldType::TEXT, default: 'false');
        $native = new PropertyMetadata(
            name: 'driver',
            type: FieldType::SWITCH,
            default: 'false',
            options: ['false' => 'None', 'Sql' => 'SQL'],
            aliases: ['disabled' => 'false'],
            nativeBooleans: true,
        );
        $this->assertSame('true', $ordinary->normalizeValue('true'));
        $this->assertSame('false', $ordinary->normalizeValue('false'));
        $this->assertTrue($native->normalizeValue('true'));
        $this->assertFalse($native->normalizeValue('false'));
        $this->assertFalse($native->normalizeValue('disabled'));
        $this->assertSame('Sql', $native->normalizeValue('Sql'));
        $this->assertSame('FALSE', $native->normalizeValue('FALSE'));
        $this->assertTrue($native->withOptions($this->provider(null))->nativeBooleans);
        $this->assertTrue($native->withFallback($ordinary)->nativeBooleans);

        $schema = new ConfigSchema('test', '', [], [$ordinary, $native]);
        $wire = json_encode($schema, JSON_THROW_ON_ERROR);
        $rebuilt = (new SchemaHydrator())->schema(json_decode($wire, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($wire, json_encode($rebuilt, JSON_THROW_ON_ERROR));
        $this->assertFalse($rebuilt->getField('ordinary')->nativeBooleans);
        $this->assertTrue($rebuilt->getField('driver')->nativeBooleans);
        $this->assertSame(
            "\$conf['driver'] = false;\n\$conf['ordinary'] = 'false';\n",
            (new ClassicHordeFormatter())->format(['conf' => $rebuilt->getDefaultConfig()]),
        );
    }

    public function testDefaultConfigIncludesOnlySelectedConditionalFields(): void
    {
        $schema = new ConfigSchema('test', '', [
            new ConfigSection('storage', '', [
                new PropertyMetadata(
                    name: 'driver',
                    type: FieldType::SWITCH,
                    default: 'database',
                    aliases: ['database' => 'sql'],
                    conditionalFields: new ConditionalFields([
                        'sql' => [
                            new PropertyMetadata('params', FieldType::OBJECT, objectFields: [
                                new PropertyMetadata(
                                    name: 'enabled',
                                    type: FieldType::SWITCH,
                                    default: 'true',
                                    nativeBooleans: true,
                                    conditionalFields: new ConditionalFields([
                                        'true' => [new PropertyMetadata('port', FieldType::INTEGER, default: 5432)],
                                        'false' => [new PropertyMetadata('other', FieldType::TEXT, default: 'unused')],
                                    ]),
                                ),
                            ]),
                        ],
                        'file' => [new PropertyMetadata('path', FieldType::TEXT, default: '/unused')],
                    ]),
                ),
                new PropertyMetadata(
                    name: 'optional',
                    type: FieldType::SWITCH,
                    allowUnset: true,
                    conditionalFields: new ConditionalFields([], [], [
                        new PropertyMetadata('when_unset', FieldType::TEXT, default: 'included'),
                    ]),
                ),
            ]),
        ]);
        $expected = [
            'storage' => [
                'driver' => 'sql',
                'params' => ['enabled' => true, 'port' => 5432],
                'when_unset' => 'included',
            ],
        ];

        $this->assertSame($expected, $schema->getDefaultConfig());
        $rebuilt = (new SchemaHydrator())->schema(json_decode(
            json_encode($schema, JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        ));
        $this->assertSame($expected, $rebuilt->getDefaultConfig());
    }

    public function testConditionalAndSiblingObjectDefaultsMergeWithoutMergingLists(): void
    {
        $schema = new ConfigSchema('test', '', [
            new ConfigSection('auth', '', [
                new PropertyMetadata(
                    name: 'driver',
                    type: FieldType::SWITCH,
                    default: 'application',
                    conditionalFields: new ConditionalFields([
                        'application' => [
                            new PropertyMetadata('params', FieldType::OBJECT, objectFields: [
                                new PropertyMetadata('app', FieldType::TEXT, default: 'imp'),
                                new PropertyMetadata('list', FieldType::STRING_LIST, default: ['a', 'b']),
                            ]),
                        ],
                    ]),
                ),
                new PropertyMetadata('params', FieldType::OBJECT, objectFields: [
                    new PropertyMetadata('count_bad_logins', FieldType::BOOLEAN, default: true),
                    new PropertyMetadata('list', FieldType::STRING_LIST, default: ['c']),
                ]),
            ]),
        ]);

        $this->assertSame([
            'auth' => [
                'driver' => 'application',
                'params' => ['app' => 'imp', 'list' => ['c'], 'count_bad_logins' => true],
            ],
        ], $schema->getDefaultConfig());
    }

    public function testFallbackAddsMissingFieldsWithoutOverridingExplicitMetadata(): void
    {
        $schema = new ConfigSchema('test', '', [
            new ConfigSection('one', 'Explicit section', [
                new PropertyMetadata('kept', FieldType::TEXT, 'Explicit field'),
            ]),
        ]);
        $fallback = new ConfigSchema('test', '', [
            new ConfigSection('one', 'Fallback section', [
                new PropertyMetadata('kept', FieldType::TEXT, 'Fallback field'),
                new PropertyMetadata('added', FieldType::TEXT),
            ]),
            new ConfigSection('two'),
        ]);

        $merged = $schema->withFallback($fallback);

        $this->assertSame('Explicit field', $merged->getField('one.kept')?->description);
        $this->assertNotNull($merged->getField('one.added'));
        $this->assertNotNull($merged->getSection('two'));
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
