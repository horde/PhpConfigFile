<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Integration;

use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;
use Horde\PhpConfigFile\Parser\PhpParser;
use Horde\PhpConfigFile\Parser\SourcePrinter;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ClassicHordeFormatter::class)]
#[CoversClass(PhpParser::class)]
#[CoversClass(SourcePrinter::class)]
final class SourcePreservationTest extends TestCase
{
    public function testPrintingWithoutEditsReturnsIdenticalBytes(): void
    {
        $source = "<?php\r\n// UTF-8: café\r\n\$conf['value']   = 1;\r\n";
        $tree = (new PhpParser())->parse($source);

        $this->assertSame($source, (new SourcePrinter())->print($tree));
    }

    public function testReplacingAValuePreservesMultibyteTriviaAndLineEndings(): void
    {
        $source = "<?php\r\n// café\r\n\$conf['first'] = 1;\r\n/* keep */\r\n\$conf['second'] = 2;\r\n";
        $tree = (new PhpParser())->parse($source);
        $expression = $tree->statements[1]->assignment->expression;

        $result = (new SourcePrinter())->printNode($tree, $expression, '20');

        $this->assertSame(
            "<?php\r\n// café\r\n\$conf['first'] = 1;\r\n/* keep */\r\n\$conf['second'] = 20;\r\n",
            $result,
        );
    }

    public function testClassicWriterPreservesCommentsAndExistingFormatting(): void
    {
        $source = "<?php\n// header comment\n\$conf['first']    = 'old';\n\n/* untouched */\n\$conf['second']=2;\n";
        $tree = (new PhpParser())->parse($source);

        $result = (new ClassicHordeFormatter())->formatSource($tree, [
            'conf' => [
                'first' => 'new',
                'second' => 2,
                'third' => true,
            ],
        ]);

        $this->assertSame(
            "<?php\n// header comment\n\$conf['first']    = 'new';\n\n/* untouched */\n\$conf['second']=2;\n\$conf['third'] = true;\n",
            $result,
        );
    }
}
