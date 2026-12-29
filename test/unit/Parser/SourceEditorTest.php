<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Parser;

use Horde\PhpConfigFile\Parser\SourceEditor;
use Horde\PhpConfigFile\Parser\SourcePrinter;
use Horde\PhpConfigFile\Parser\SourceSpan;
use Horde\PhpConfigFile\Parser\SourceText;
use Horde\PhpConfigFile\Parser\TextEdit;
use Horde\PhpConfigFile\Parser\PhpParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SourceEditor::class)]
#[CoversClass(SourcePrinter::class)]
#[CoversClass(TextEdit::class)]
final class SourceEditorTest extends TestCase
{
    public function testAppliesMultipleEditsWithoutChangingUntouchedText(): void
    {
        $source = new SourceText('before: old; after: old;');
        $edited = (new SourceEditor())->apply($source, [
            new TextEdit(new SourceSpan(8, 11), 'new'),
            new TextEdit(new SourceSpan(20, 23), 'new'),
        ]);

        $this->assertSame('before: new; after: new;', $edited->value());
    }

    public function testRejectsOverlappingEdits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SourceEditor())->apply(new SourceText('abcdef'), [
            new TextEdit(new SourceSpan(1, 4), 'x'),
            new TextEdit(new SourceSpan(3, 5), 'y'),
        ]);
    }

    public function testProvidesImmutableEditFactories(): void
    {
        $source = new SourceText('abc');
        $edited = (new SourceEditor())->apply($source, [
            TextEdit::insert(0, '['),
            TextEdit::replace(new SourceSpan(1, 2), 'B'),
            TextEdit::delete(new SourceSpan(2, 3)),
        ]);

        $this->assertSame('[aB', $edited->value());
        $this->assertSame('abc', $source->value());
    }

    public function testPrinterPreservesUntouchedCommentsAndBytes(): void
    {
        $source = "<?php\r\n// keep\r\n\$conf['first'] = 1;\r\n/* retain */\r\n\$conf['second'] = 2;\r\n";
        $tree = (new PhpParser())->parse($source);
        $printer = new SourcePrinter();

        $printed = $printer->printNode(
            $tree,
            $tree->statements[0]->assignment->expression,
            '10',
        );

        $this->assertSame(
            "<?php\r\n// keep\r\n\$conf['first'] = 10;\r\n/* retain */\r\n\$conf['second'] = 2;\r\n",
            $printed,
        );
    }

    public function testPrinterComposesMultipleUnchangedAndReplacedSpans(): void
    {
        $tree = (new PhpParser())->parse("<?php\n\$conf['a'] = 1;\n\$conf['b'] = 2;\n");
        $printer = new SourcePrinter();

        $printed = $printer->printNodes($tree, [
            [$tree->statements[0]->assignment->expression, '11'],
            [$tree->statements[1]->assignment->expression, '22'],
        ]);

        $this->assertSame("<?php\n\$conf['a'] = 11;\n\$conf['b'] = 22;\n", $printed);
    }
}
