<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Cedar;

final readonly class CedarDecision
{
    /**
     * @param list<string> $policies Determining policy identifiers.
     * @param list<string> $errors Diagnostic strings from the evaluator.
     */
    public function __construct(
        public bool $allowed,
        public array $policies = [],
        public array $errors = [],
        public bool $evaluated = true,
    ) {
    }
}
