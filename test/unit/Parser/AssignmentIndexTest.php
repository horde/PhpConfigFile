<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Parser;

use Horde\PhpConfigFile\Parser\PhpParser;
use Horde\PhpConfigFile\Parser\Semantic\AssignmentIndex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AssignmentIndex::class)]
final class AssignmentIndexTest extends TestCase
{
    public function testIndexesLiteralAndUnsupportedTargetsSeparately(): void
    {
        $tree = (new PhpParser())->parse(<<<'PHP'
            <?php
            $conf['literal']['key'] = 1;
            $conf[$dynamic] = 2;
            $conf['items'][] = 3;
            PHP);

        $assignments = (new AssignmentIndex())->forVariable($tree, 'conf');

        $this->assertSame(['literal', 'key'], $assignments[0]->literalPath);
        $this->assertNull($assignments[1]->literalPath);
        $this->assertNull($assignments[2]->literalPath);
    }
}
