<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Torben Dannhauer <torben@dannhauer.de>
 */

namespace Horde\PhpConfigFile\Test\Unit;

use Horde\PhpConfigFile\LiteralAssignmentScanner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(LiteralAssignmentScanner::class)]
class LiteralAssignmentScannerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function classifications(): iterable
    {
        yield 'single-quoted string' => ["'text'", false];
        yield 'double-quoted string' => ['"text"', false];
        yield 'interpolated string' => ['"a {$x} b"', true];
        yield 'concatenation' => ["'a' . 'b'", true];
        yield 'integer' => ['42', false];
        yield 'zero' => ['0', false];
        yield 'negative integer' => ['-5', false];
        yield 'octal' => ['077', true];
        yield 'negative octal' => ['-077', true];
        yield 'hex' => ['0x1F', true];
        yield 'underscore separator' => ['1_000', true];
        yield 'float' => ['1.25', false];
        yield 'float without leading digit' => ['.5', true];
        yield 'exponent' => ['1e3', true];
        yield 'true' => ['true', false];
        yield 'FALSE' => ['FALSE', false];
        yield 'null' => ['null', false];
        yield 'constant' => ['E_ALL', true];
        yield 'qualified constant' => ['\E_ALL', true];
        yield 'class constant' => ['Horde_Log::DEBUG', true];
        yield 'variable' => ["\$_SERVER['SERVER_NAME']", true];
        yield 'coalesce' => ["\$_SERVER['SERVER_NAME'] ?? 'localhost'", true];
        yield 'negated constant' => ['-E_ALL', true];
    }

    #[DataProvider('classifications')]
    public function testClassifiesRightHandSides(string $expression, bool $literal): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan("\$conf['k'] = {$expression};", 'conf');

        $this->assertCount(1, $assignments);
        $this->assertSame(['k'], $assignments[0]['path']);
        $this->assertSame($expression, $assignments[0]['code']);
        $this->assertSame($literal, $assignments[0]['literal']);
        $this->assertSame(0, $assignments[0]['depth']);
    }

    public function testRecordsCompoundWritesAsNonLiteral(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(<<<'PHP'
            $conf['a'] .= 'x';
            $conf['b'] += 1;
            $conf['c'] ??= 1;
            $conf['d']++;
            ++$conf['e'];
            $conf['f'][] = 1;
            $conf['g']['h'][]['i'] = 1;
            unset($conf['j'], $conf['k']['l']);
            PHP, 'conf');

        $paths = array_map(static fn(array $assignment): array => $assignment['path'], $assignments);
        $this->assertSame(
            [['a'], ['b'], ['c'], ['d'], ['e'], ['f'], ['g', 'h'], ['j'], ['k', 'l']],
            $paths
        );
        foreach ($assignments as $assignment) {
            $this->assertFalse($assignment['literal']);
        }
    }

    public function testDynamicKeyIsRecordedAsItsStaticPrefix(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(
            "\$conf['a'][\$key]['x'] = E_ALL;\n\$conf[\$key] = 1;",
            'conf'
        );

        $this->assertSame([['a'], []], array_column($assignments, 'path'));
        $this->assertFalse($assignments[0]['literal']);
        $this->assertFalse($assignments[1]['literal']);
    }

    public function testExpandsArrayLiterals(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(
            "\$conf['x'] = ['a' => E_ALL, 'n' => ['m' => 1], 5 => LOG_USER, LOG_MAIL, \"q\" => 'v', -1 => 2];",
            'conf'
        );

        $expected = [
            [['x'], '', false],
            [['x', 'a'], 'E_ALL', true],
            [['x', 'n'], '', false],
            [['x', 'n', 'm'], '1', false],
            [['x', 5], 'LOG_USER', true],
            [['x', 6], 'LOG_MAIL', true],
            [['x', 'q'], "'v'", false],
            [['x', -1], '2', false],
        ];
        $this->assertSame(
            $expected,
            array_map(
                static fn(array $assignment): array => [$assignment['path'], $assignment['code'], $assignment['literal']],
                $assignments
            )
        );
    }

    public function testExpandsLegacyArraySyntaxAndSkipsSpreadAndDynamicKeys(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(
            "\$conf = array('a' => E_ALL, ...\$other, CONST_KEY => 1, 'b' => array());",
            'conf'
        );

        $this->assertSame([[], ['a'], ['b']], array_column($assignments, 'path'));
        $this->assertTrue($assignments[1]['literal']);
        $this->assertFalse($assignments[2]['literal']);
    }

    public function testChainedAssignmentFreezesOuterAndRecordsInner(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan("\$conf['a'] = \$conf['b'] = E_ALL;", 'conf');

        $this->assertSame([['a'], ['b']], array_column($assignments, 'path'));
        $this->assertFalse($assignments[0]['literal']);
        $this->assertTrue($assignments[1]['literal']);
        $this->assertSame('E_ALL', $assignments[1]['code']);
    }

    public function testTracksBraceDepth(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(<<<'PHP'
            $conf['a'] = E_ALL;
            if (true) {
                $conf['b'] = E_ALL;
                foreach ([] as $x) {
                    $conf['c'] = E_ALL;
                }
            }
            $other = "{$x}";
            $conf['d'] = E_ALL;
            PHP, 'conf');

        $this->assertSame([0, 1, 2, 0], array_column($assignments, 'depth'));
    }

    public function testAlternativeSyntaxReportsEverythingNested(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(
            "\$conf['a'] = E_ALL;\nif (true):\n\$conf['b'] = 1;\nendif;",
            'conf'
        );

        $this->assertSame([1, 1], array_column($assignments, 'depth'));
    }

    public function testDropsCommentsFromCodeAndStopsAtTerminator(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(
            "\$conf['a'] = LOG_USER // keep\n;\n\$conf['b'] = isset(\$x) ? 'a;b' : 'c';",
            'conf'
        );

        $this->assertSame('LOG_USER', $assignments[0]['code']);
        $this->assertSame("isset(\$x) ? 'a;b' : 'c'", $assignments[1]['code']);
    }

    public function testDecodesKeysByQuoteStyle(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(
            "\$conf['it\\'s'] = 1;\n\$conf['a\\nb'] = 1;\n\$conf[\"a\\nb\"] = 1;\n\$conf['back\\\\slash'] = 1;",
            'conf'
        );

        $this->assertSame(
            [["it's"], ['a\\nb'], ["a\nb"], ['back\\slash']],
            array_column($assignments, 'path')
        );
    }

    public function testIgnoresReadsAndOtherVariables(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(
            "\$x = \$conf['a'] ?? 1;\necho \$conf['b'];\n\$other['c'] = E_ALL;\nif (\$conf['d'] == 1) {}",
            'conf'
        );

        $this->assertSame([], $assignments);
    }

    public function testOverwrittenLaterDetectsAncestorsAndDescendants(): void
    {
        $assignments = (new LiteralAssignmentScanner())->scan(<<<'PHP'
            $conf['a']['b'] = E_ALL;
            $conf['a'] = [];
            $conf['c'] = E_ALL;
            $conf['c']['d'] = 1;
            $conf['e'] = E_ALL;
            $conf['f'] = 1;
            PHP, 'conf');

        $this->assertTrue(LiteralAssignmentScanner::overwrittenLater($assignments, 0), 'ancestor written later');
        $this->assertTrue(LiteralAssignmentScanner::overwrittenLater($assignments, 2), 'descendant written later');
        $this->assertFalse(LiteralAssignmentScanner::overwrittenLater($assignments, 4), 'unrelated sibling');
        $this->assertFalse(LiteralAssignmentScanner::overwrittenLater($assignments, 5), 'last record');
        $this->assertFalse(LiteralAssignmentScanner::overwrittenLater([], 0));
    }
}
