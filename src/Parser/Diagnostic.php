<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

enum DiagnosticSeverity
{
    case Error;
    case Warning;
}

final readonly class Diagnostic
{
    public function __construct(
        public DiagnosticCode $code,
        public DiagnosticSeverity $severity,
        public string $message,
        public SourceSpan $span,
    ) {}
}
