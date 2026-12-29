<?php
/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Parser;

use Horde\PhpConfigFile\Parser\AssignmentNode;
use Horde\PhpConfigFile\Parser\ArrayEntryNode;
use Horde\PhpConfigFile\Parser\ExpressionNode;
use Horde\PhpConfigFile\Parser\PhpParser;
use Horde\PhpConfigFile\Parser\SyntaxWalker;
use Horde\PhpConfigFile\Parser\TargetSubscriptNode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SyntaxWalker::class)]
final class SyntaxWalkerTest extends TestCase
{
    public function testFindsTypedNodesWithoutKnowingTreeStorage(): void
    {
        $tree = (new PhpParser())->parse("<?php\n\$conf['value'] = 1 + 2;");
        $assignments = (new SyntaxWalker())->find(
            $tree,
            static fn ($node): bool => $node instanceof AssignmentNode
        );

        $this->assertCount(1, $assignments);
    }

    public function testSyntaxTreeRelatesTriviaToNestedNodes(): void
    {
        $tree = (new PhpParser())->parse(
            "<?php\n// before\n\$conf['value'] /* inline */ = 1; // after\n"
        );
        $statement = $tree->statements[0];

        $this->assertSame('// before', trim($tree->leadingTrivia($statement)[0]->text));
        $trailing = array_values(array_filter(
            $tree->trailingTrivia($statement),
            static fn ($token): bool => str_starts_with($token->text, '//'),
        ));
        $this->assertSame('// after', trim($trailing[0]->text));
        $this->assertSame(
            '/* inline */',
            trim($tree->trivia($statement)[1]->text),
        );
    }

    public function testWalkVisitsAllTypedCstNodesInSourceOrder(): void
    {
        $tree = (new PhpParser())->parse(
            "<?php\n\$conf['outer']['inner'] = ['first' => 1, 2 + 3];\n"
        );
        $visited = [];

        (new SyntaxWalker())->walk(
            $tree,
            static function ($node) use (&$visited): void {
                $visited[] = $node::class;
            },
        );

        $this->assertContains(AssignmentNode::class, $visited);
        $this->assertSame(2, count(array_filter(
            $visited,
            static fn (string $class): bool => $class === TargetSubscriptNode::class,
        )));
        $this->assertContains(ArrayEntryNode::class, $visited);
        $this->assertContains(ExpressionNode::class, $visited);
    }
}
