<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit\Parser;

use Horde\PhpConfigFile\Parser\ExpressionParser;
use Horde\PhpConfigFile\Parser\TokenBuffer;
use ParseError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpressionParser::class)]
final class ExpressionParserTest extends TestCase
{
    public function testMissingOperandRaisesParseError(): void
    {
        $this->expectException(ParseError::class);
        (new ExpressionParser())->parse(TokenBuffer::tokenize('<?php E_ALL &')->all());
    }

    public function testShorthandTernaryStillParses(): void
    {
        $expression = (new ExpressionParser())->parse(TokenBuffer::tokenize("<?php \$value ?: 'default'")->all());
        self::assertSame('ternary', $expression->kind);
        self::assertSame($expression->children[0], $expression->children[1]);
    }
}
