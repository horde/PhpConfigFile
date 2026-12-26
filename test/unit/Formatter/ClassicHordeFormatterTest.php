<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Formatter;

use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;
use Horde\PhpConfigFile\LiteralCode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

use function strpos;

#[CoversClass(ClassicHordeFormatter::class)]
class ClassicHordeFormatterTest extends TestCase
{
    public function testFormatSimpleString(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['key' => 'value']]);
        $this->assertStringContainsString("\$conf['key'] = 'value';", $result);
    }

    public function testFormatNestedArray(): void
    {
        $formatter = new ClassicHordeFormatter();
        $config = ['conf' => ['sql' => ['host' => 'localhost']]];
        $result = $formatter->format($config);
        $this->assertStringContainsString("\$conf['sql']['host'] = 'localhost';", $result);
    }

    public function testFormatBoolean(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['enabled' => true, 'disabled' => false]]);
        $this->assertStringContainsString("\$conf['enabled'] = true;", $result);
        $this->assertStringContainsString("\$conf['disabled'] = false;", $result);
    }

    public function testFormatInteger(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['port' => 3306]]);
        $this->assertStringContainsString("\$conf['port'] = 3306;", $result);
    }

    public function testFormatFloat(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['ratio' => 1.5]]);
        $this->assertStringContainsString("\$conf['ratio'] = 1.5;", $result);
    }

    public function testFormatNull(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['nullable' => null]]);
        $this->assertStringContainsString("\$conf['nullable'] = null;", $result);
    }

    public function testFormatLiteralCode(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['log_level' => new LiteralCode('Horde_Log::DEBUG')]]);
        $this->assertStringContainsString("\$conf['log_level'] = Horde_Log::DEBUG;", $result);
    }

    public function testFormatLiteralCodeExpression(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['timeout' => new LiteralCode('60 * 60')]]);
        $this->assertStringContainsString("\$conf['timeout'] = 60 * 60;", $result);
    }

    public function testFormatLiteralCodeAfterItsConfigDependency(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format([
            'conf' => [
                'b' => new LiteralCode("\$conf['z'] . '/x'"),
                'z' => '/var',
            ],
        ]);

        $this->assertLessThan(
            strpos($result, "\$conf['b']"),
            strpos($result, "\$conf['z']")
        );
    }

    public function testNumericKeysUnquoted(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['items' => [0 => 'first', 1 => 'second']]);
        $this->assertStringContainsString("\$items[0] = 'first';", $result);
        $this->assertStringContainsString("\$items[1] = 'second';", $result);
        $this->assertStringNotContainsString("['0']", $result);
        $this->assertStringNotContainsString("['1']", $result);
    }

    public function testEscapesQuotesInKeys(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ["key'with'quotes" => 'value']]);
        $this->assertStringContainsString("key\\'with\\'quotes", $result);
    }

    public function testEscapesQuotesInValues(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['key' => "val'ue"]]);
        $this->assertStringContainsString("val\\'ue", $result);
    }

    public function testEscapesBackslashesInValues(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['path' => 'C:\\Windows\\System']]);
        $this->assertStringContainsString("C:\\\\Windows\\\\System", $result);
    }

    public function testAlphabeticalKeyOrdering(): void
    {
        $formatter = new ClassicHordeFormatter();
        $config = ['conf' => ['z' => 'last', 'a' => 'first', 'm' => 'middle']];
        $result = $formatter->format($config);

        // Extract line positions
        $posA = strpos($result, "\$conf['a']");
        $posM = strpos($result, "\$conf['m']");
        $posZ = strpos($result, "\$conf['z']");

        $this->assertLessThan($posM, $posA, 'Key "a" should come before "m"');
        $this->assertLessThan($posZ, $posM, 'Key "m" should come before "z"');
    }

    public function testAlphabeticalKeyOrderingNested(): void
    {
        $formatter = new ClassicHordeFormatter();
        $config = ['conf' => ['section' => ['z' => 'last', 'a' => 'first']]];
        $result = $formatter->format($config);

        $posA = strpos($result, "\$conf['section']['a']");
        $posZ = strpos($result, "\$conf['section']['z']");

        $this->assertLessThan($posZ, $posA, 'Nested key "a" should come before "z"');
    }

    public function testEmptyArrayIsEmitted(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['empty' => []]]);
        $this->assertSame("\$conf['empty'] = [];\n", $result);
    }

    public function testNestedEmptyArraysAreEmitted(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['section' => ['subsection' => []]]]);
        $this->assertSame("\$conf['section']['subsection'] = [];\n", $result);
    }

    public function testEmptyRootArrayProducesNoOutput(): void
    {
        $formatter = new ClassicHordeFormatter();
        $this->assertSame('', $formatter->format(['conf' => []]));
        $this->assertSame("\$other['a'] = 1;\n", $formatter->format(['conf' => [], 'other' => ['a' => 1]]));
    }

    public function testOrdersDependenciesForCustomRootVariable(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format([
            'config' => [
                'b' => new LiteralCode("\$config['z'] . '/x'"),
                'z' => '/var',
            ],
        ]);

        $this->assertSame(
            "\$config['z'] = '/var';\n\$config['b'] = \$config['z'] . '/x';\n",
            $result
        );
    }

    public function testOrdersDependenciesAcrossLevels(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format([
            'conf' => [
                'a' => ['b' => new LiteralCode("\$conf['z']['y'] . '/x'")],
                'c' => new LiteralCode("\$conf['a']"),
                'z' => ['y' => '/var', 'w' => 1],
            ],
        ]);

        $this->assertSame(
            "\$conf['z']['y'] = '/var';\n"
            . "\$conf['a']['b'] = \$conf['z']['y'] . '/x';\n"
            . "\$conf['c'] = \$conf['a'];\n"
            . "\$conf['z']['w'] = 1;\n",
            $result
        );
    }

    public function testDependencyCycleStillEmitsEveryLeaf(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format([
            'conf' => [
                'a' => new LiteralCode("\$conf['b'] ?? 1"),
                'b' => new LiteralCode("\$conf['a'] ?? 2"),
            ],
        ]);

        $this->assertStringContainsString("\$conf['a'] = ", $result);
        $this->assertStringContainsString("\$conf['b'] = ", $result);
    }

    public function testThrowsExceptionForNonScalarLeafValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only scalar values and LiteralCode are supported');

        $formatter = new ClassicHordeFormatter();
        $formatter->format(['conf' => ['object' => new stdClass()]]);
    }

    public function testDeepNesting(): void
    {
        $formatter = new ClassicHordeFormatter();
        $config = ['conf' => ['l1' => ['l2' => ['l3' => ['l4' => 'deep']]]]];
        $result = $formatter->format($config);
        $this->assertStringContainsString("\$conf['l1']['l2']['l3']['l4'] = 'deep';", $result);
    }

    public function testMixedNumericAndStringKeys(): void
    {
        $formatter = new ClassicHordeFormatter();
        $config = ['conf' => ['items' => [0 => 'zero', 'name' => 'value', 1 => 'one']]];
        $result = $formatter->format($config);

        // Numeric keys come first when sorted (0, 1, then 'name')
        $this->assertStringContainsString("\$conf['items'][0] = 'zero';", $result);
        $this->assertStringContainsString("\$conf['items'][1] = 'one';", $result);
        $this->assertStringContainsString("\$conf['items']['name'] = 'value';", $result);
    }

    public function testRealWorldHordeConfig(): void
    {
        $formatter = new ClassicHordeFormatter();
        $config = [
            'conf' => [
                'sql' => [
                    'hostspec' => 'localhost',
                    'username' => 'horde',
                    'password' => 'secret',
                    'port' => 3306,
                ],
                'readwritesplit' => true,
                'log_level' => new LiteralCode('Horde_Log::DEBUG'),
            ],
        ];

        $result = $formatter->format($config);

        $this->assertStringContainsString("\$conf['log_level'] = Horde_Log::DEBUG;", $result);
        $this->assertStringContainsString("\$conf['readwritesplit'] = true;", $result);
        $this->assertStringContainsString("\$conf['sql']['hostspec'] = 'localhost';", $result);
        $this->assertStringContainsString("\$conf['sql']['password'] = 'secret';", $result);
        $this->assertStringContainsString("\$conf['sql']['port'] = 3306;", $result);
        $this->assertStringContainsString("\$conf['sql']['username'] = 'horde';", $result);
    }

    public function testEmptyStringValue(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['empty' => '']]);
        $this->assertStringContainsString("\$conf['empty'] = '';", $result);
    }

    public function testZeroIntegerValue(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['zero' => 0]]);
        $this->assertStringContainsString("\$conf['zero'] = 0;", $result);
    }

    public function testZeroFloatValue(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['zero' => 0.0]]);
        $this->assertStringContainsString("\$conf['zero'] = 0.0;", $result);
    }

    public function testNegativeNumbers(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['int' => -42, 'float' => -3.14]]);
        $this->assertStringContainsString("\$conf['float'] = -3.14;", $result);
        $this->assertStringContainsString("\$conf['int'] = -42;", $result);
    }

    public function testUnicodeInKeys(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['key_with_émojis_🎉' => 'value']]);
        $this->assertStringContainsString('key_with_émojis_🎉', $result);
    }

    public function testUnicodeInValues(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['key' => 'Héllo Wörld 🌍']]);
        $this->assertStringContainsString('Héllo Wörld 🌍', $result);
    }

    public function testDoubleQuotesInValue(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['key' => 'value "quoted"']]);
        $this->assertStringContainsString('value "quoted"', $result);
    }

    public function testNewlineInValue(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['key' => "line1\nline2"]]);
        // addslashes() does NOT escape newlines - they remain literal
        $this->assertStringContainsString("line1\nline2", $result);
    }

    public function testTabInValue(): void
    {
        $formatter = new ClassicHordeFormatter();
        $result = $formatter->format(['conf' => ['key' => "col1\tcol2"]]);
        // addslashes() does NOT escape tabs - they remain literal
        $this->assertStringContainsString("col1\tcol2", $result);
    }
}
