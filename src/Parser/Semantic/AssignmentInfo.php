<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser\Semantic;

use Horde\PhpConfigFile\Parser\AssignmentNode;

final readonly class AssignmentInfo
{
    /**
     * @param list<string|int>|null $literalPath
     */
    public function __construct(
        public AssignmentNode $node,
        public ?array $literalPath,
    ) {}
}
