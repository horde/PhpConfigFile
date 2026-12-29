<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Parser;

use Horde\PhpConfigFile\Parser\DiagnosticCode;
use Horde\PhpConfigFile\Parser\DiagnosticSeverity;
use Horde\PhpConfigFile\Parser\PhpParser;
use Horde\PhpConfigFile\Parser\SourceSpan;
use Horde\PhpConfigFile\Parser\TextEdit;
use Horde\PhpConfigFile\Parser\TokenBuffer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpParser::class)]
final class PhpParserTest extends TestCase
{
    public function testTokenSourceAndOffsetsArePreserved(): void
    {
        $source = "<?php\n\$conf['name'] = \$_SERVER['SERVER_NAME'];";
        $tree = (new PhpParser())->parse($source);

        $this->assertSame($source, $tree->source->value());
        $this->assertSame($source, $tree->text(
            new \Horde\PhpConfigFile\Parser\SourceSpan(0, strlen($source))
        ));
        $this->assertSame([], $tree->diagnostics);
        $this->assertCount(1, $tree->statements);
        $this->assertSame(
            "\$conf['name'] = \$_SERVER['SERVER_NAME'];",
            $tree->text($tree->statements[0]->span())
        );
        $this->assertSame(
            "<?php\n\$conf['name'] = \$_SERVER['SERVER_NAME'];",
            $tree->text($tree->statements[0]->fullSpan())
        );
        $this->assertNotNull($tree->statements[0]->assignment);
        $this->assertSame('conf', $tree->statements[0]->assignment->variable);
        $this->assertSame(
            "\$conf['name']",
            $tree->text($tree->statements[0]->assignment->targetSpan)
        );
        $this->assertSame(
            "\$_SERVER['SERVER_NAME']",
            $tree->text($tree->statements[0]->assignment->expressionSpan)
        );
        $this->assertSame(['name'], array_map(
            static fn($subscript): string|int|null => $subscript->literalKey,
            $tree->statements[0]->assignment->target->subscripts,
        ));
        $this->assertSame('access', $tree->statements[0]->assignment->expression->kind);
    }

    public function testAllPhpTagFormsRemainInTokenSourceWithOriginalOffsets(): void
    {
        $source = "<?php\n\$a = 1; ?> html <?php\n\$b = 2;\n?>";
        $tokens = TokenBuffer::tokenize($source)->all();

        $this->assertSame(
            ["<?php\n", '?>', "<?php\n", '?>'],
            array_values(array_filter(
                array_map(static fn($token): string => $token->text, $tokens),
                static fn(string $text): bool => str_starts_with($text, '<?php') || $text === '?>',
            )),
        );
        $this->assertSame($source, implode('', array_map(
            static fn($token): string => $token->text,
            $tokens,
        )));
    }

    public function testShortOpenAndEchoTagsAreCstTrivia(): void
    {
        $source = "<? \$a = 1; ?> text <?= 2 ?>";
        $tree = (new PhpParser())->parse($source);

        $this->assertCount(2, $tree->statements);
        $this->assertNotNull($tree->statements[0]->assignment);
        $this->assertNull($tree->statements[1]->assignment);
        $this->assertSame($source, $tree->source->value());
    }

    public function testStatementsSplitAtTopLevelSemicolonsOnly(): void
    {
        $source = <<<'PHP'
            <?php
            $conf['one'] = ['value' => 'a;b'];
            $conf['two'] = fn (): string => 'value';
            PHP;
        $tree = (new PhpParser())->parse($source);

        $this->assertCount(2, $tree->statements);
        $this->assertTrue($tree->statements[0]->terminated);
        $this->assertTrue($tree->statements[1]->terminated);
        $this->assertSame(
            "\$conf['one'] = ['value' => 'a;b'];",
            $tree->text($tree->statements[0]->span())
        );
    }

    public function testBlockStatementIsKeptAsOneNode(): void
    {
        $source = "<?php\nif (\$enabled) {\n    \$conf['value'] = 1;\n}\n";
        $tree = (new PhpParser())->parse($source);

        $this->assertCount(1, $tree->statements);
        $this->assertFalse($tree->statements[0]->terminated);
        $this->assertNull($tree->statements[0]->assignment);
    }

    public function testAssignmentTargetPreservesLiteralDynamicAndAppendKeys(): void
    {
        $source = <<<'PHP'
            <?php
            $conf['server'][0]['name'] = 'host';
            $conf[$key] = 'dynamic';
            $conf['admins'][] = 'user';
            PHP;
        $tree = (new PhpParser())->parse($source);

        $this->assertSame(
            ['server', 0, 'name'],
            array_map(
                static fn($subscript): string|int|null => $subscript->literalKey,
                $tree->statements[0]->assignment->target->subscripts,
            )
        );
        $this->assertNull($tree->statements[1]->assignment->target->subscripts[0]->literalKey);
        $this->assertTrue($tree->statements[2]->assignment->target->subscripts[1]->append);
    }

    public function testArrayLiteralPreservesKeyedAndListEntries(): void
    {
        $source = <<<'PHP'
            <?php
            $conf = [
                'server' => ['name' => 'host'],
                'admins',
                $_SERVER['SERVER_NAME'],
            ];
            $other = array('value' => 1);
            PHP;
        $tree = (new PhpParser())->parse($source);

        $short = $tree->statements[0]->assignment->arrayLiteral;
        $this->assertNotNull($short);
        $this->assertSame('short', $short->syntax);
        $this->assertCount(3, $short->entries);
        $this->assertNotNull($short->entries[0]->keySpan);
        $this->assertNull($short->entries[1]->keySpan);
        $this->assertStringContainsString(
            "\$_SERVER['SERVER_NAME']",
            $tree->text($short->entries[2]->valueSpan)
        );

        $long = $tree->statements[1]->assignment->arrayLiteral;
        $this->assertNotNull($long);
        $this->assertSame('long', $long->syntax);
        $this->assertCount(1, $long->entries);
    }

    public function testExpressionParserBuildsPrecedenceTree(): void
    {
        $source = "<?php\n\$conf['value'] = 1 + 2 * 3;";
        $tree = (new PhpParser())->parse($source);
        $expression = $tree->statements[0]->assignment->expression;

        $this->assertSame('binary', $expression->kind);
        $this->assertSame('+', $expression->operator);
        $this->assertSame('binary', $expression->children[1]->kind);
        $this->assertSame('*', $expression->children[1]->operator);
    }

    public function testExpressionParserBuildsUnaryTernaryAndPostfixViews(): void
    {
        $source = <<<'PHP'
            <?php
            $conf['unary'] = !$flag;
            $conf['choice'] = $flag ? 1 : 2;
            $conf['host'] = $_SERVER['SERVER_NAME'];
            PHP;
        $tree = (new PhpParser())->parse($source);

        $this->assertSame('unary', $tree->statements[0]->assignment->expression->kind);
        $this->assertSame('ternary', $tree->statements[1]->assignment->expression->kind);
        $this->assertSame('access', $tree->statements[2]->assignment->expression->kind);
    }

    public function testStatementCstRetainsLeadingTriviaInFullSpan(): void
    {
        $source = "<?php\n// preserve this\n\$conf['value'] = 1;\n";
        $tree = (new PhpParser())->parse($source);

        $this->assertSame(
            "<?php\n// preserve this\n\$conf['value'] = 1;",
            $tree->text($tree->statements[0]->fullSpan())
        );
    }

    public function testRewriteReturnsAReparsedImmutableTree(): void
    {
        $parser = new PhpParser();
        $tree = $parser->parse("<?php\n\$conf['value'] = 1;");
        $rewritten = $parser->rewrite($tree, [
            new TextEdit(new SourceSpan(23, 24), '2'),
        ]);

        $this->assertSame("\$conf['value'] = 1;", $tree->text($tree->statements[0]->span()));
        $this->assertSame("\$conf['value'] = 2;", $rewritten->text($rewritten->statements[0]->span()));
        $this->assertNotSame($tree, $rewritten);
    }

    public function testRewriteNodeReplacesOnlyThatNodeAndKeepsOriginalTree(): void
    {
        $parser = new PhpParser();
        $tree = $parser->parse("<?php\n\$conf['value'] = 1;");
        $rewritten = $parser->rewriteNode(
            $tree,
            $tree->statements[0]->assignment->expression,
            '2 + 3',
        );

        $this->assertSame('1', $tree->text($tree->statements[0]->assignment->expressionSpan));
        $this->assertSame('2 + 3', $rewritten->text($rewritten->statements[0]->assignment->expressionSpan));
        $this->assertSame(
            "<?php\n\$conf['value'] = 2 + 3;",
            $rewritten->source->value(),
        );
    }

    public function testUnclosedDelimiterProducesDiagnostic(): void
    {
        $tree = (new PhpParser())->parse("<?php\n\$conf['name' = 'value';");

        $this->assertCount(1, $tree->diagnostics);
        $this->assertSame(DiagnosticCode::UnclosedDelimiter, $tree->diagnostics[0]->code);
        $this->assertSame(DiagnosticSeverity::Error, $tree->diagnostics[0]->severity);
        $this->assertSame('Unclosed delimiter.', $tree->diagnostics[0]->message);
    }
}
