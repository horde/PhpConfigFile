<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Formatter;

use Horde\PhpConfigFile\Formatter\ModernArrayFormatter;
use Horde\PhpConfigFile\LiteralCode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ModernArrayFormatter::class)]
class ModernArrayFormatterTest extends TestCase
{
    public function testFormatSimpleArray(): void
    {
        $formatter = new ModernArrayFormatter();
        $result = $formatter->format(['key' => 'value']);
        $this->assertStringContainsString("\$key = 'value';", $result);
    }

    public function testFormatNestedArray(): void
    {
        $formatter = new ModernArrayFormatter();
        $config = ['outer' => ['inner' => 'value']];
        $result = $formatter->format($config);
        $this->assertStringContainsString("'inner' => 'value'", $result);
        $this->assertStringContainsString('$outer = ', $result);
    }

    public function testFormatMultipleKeys(): void
    {
        $formatter = new ModernArrayFormatter();
        $config = ['key1' => 'value1', 'key2' => 'value2'];
        $result = $formatter->format($config);
        $this->assertStringContainsString("\$key1 = 'value1';", $result);
        $this->assertStringContainsString("\$key2 = 'value2';", $result);
    }

    public function testFormatArrayWithVarExport(): void
    {
        $formatter = new ModernArrayFormatter();
        $config = ['config' => ['key' => 'value', 'num' => 42]];
        $result = $formatter->format($config);
        $this->assertStringContainsString('array (', $result);
        $this->assertStringContainsString("'key' => 'value'", $result);
    }

    public function testFormatPreservesScalarBehavior(): void
    {
        $formatter = new ModernArrayFormatter();
        $result = $formatter->format(['simple' => 'test']);
        $this->assertEquals("\$simple = 'test';\n", $result);
    }

    public function testFormatLiteralCodeInsideNestedArray(): void
    {
        $formatter = new ModernArrayFormatter();
        $result = $formatter->format([
            'config' => [
                'server' => new LiteralCode("\$_SERVER['SERVER_NAME']"),
            ],
        ]);

        $this->assertStringContainsString(
            "'server' => \$_SERVER['SERVER_NAME']",
            $result
        );
    }

    public function testFormatTypedRootScalars(): void
    {
        $formatter = new ModernArrayFormatter();
        $result = $formatter->format(['n' => 5, 'b' => true, 'x' => null, 's' => "it's"]);

        $this->assertSame("\$n = 5;\n\$b = true;\n\$x = NULL;\n\$s = 'it\\'s';\n", $result);
    }

    public function testRejectsLiteralCodeReferencingItsOwnRootInsideArray(): void
    {
        $formatter = new ModernArrayFormatter();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reads from $conf');
        $formatter->format([
            'conf' => [
                'z' => '/var',
                'nested' => ['b' => new LiteralCode("\$conf['z'] . '/x'")],
            ],
        ]);
    }

    public function testAllowsRootLevelLiteralCodeReferencingItself(): void
    {
        $formatter = new ModernArrayFormatter();
        $result = $formatter->format(['conf' => new LiteralCode("\$conf ?? []")]);

        $this->assertSame("\$conf = \$conf ?? [];\n", $result);
    }
}
