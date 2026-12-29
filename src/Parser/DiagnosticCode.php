<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

enum DiagnosticCode: string
{
    case UnexpectedClosingDelimiter = 'unexpected-closing-delimiter';
    case UnclosedDelimiter = 'unclosed-delimiter';
}
