<?php


/**
 * Copyright 2026 The Horde Project (https://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL-2.1-only). If you
 * did not receive this file, see https://www.horde.org/licenses/lgpl21.
 *
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  https://www.horde.org/licenses/lgpl21 LGPL-2.1-only
 */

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
