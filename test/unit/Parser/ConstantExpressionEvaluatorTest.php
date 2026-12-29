<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Parser;

use Horde\PhpConfigFile\Parser\ConstantExpressionEvaluator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConstantExpressionEvaluator::class)]
final class ConstantExpressionEvaluatorTest extends TestCase
{
    public function testEvaluatesRestrictedScalarValues(): void
    {
        $evaluator = new ConstantExpressionEvaluator();

        $this->assertSame(63, $evaluator->evaluate('077')->value);
        $this->assertSame(-2.5, $evaluator->evaluate('-2.5')->value);
        $this->assertSame('value', $evaluator->evaluate("'value'")->value);
        $this->assertTrue($evaluator->evaluate('true')->value);
        $this->assertNull($evaluator->evaluate('null')->value);
    }

    public function testRejectsNonConstantExpressions(): void
    {
        $result = (new ConstantExpressionEvaluator())->evaluate('$_SERVER["HOST"]');

        $this->assertFalse($result->supported);
    }
}
