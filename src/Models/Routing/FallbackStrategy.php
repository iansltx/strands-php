<?php

declare(strict_types=1);

namespace Strands\Models\Routing;

final class FallbackStrategy implements RoutingStrategy
{
    public function select(RoutingContext $context): ?RoutingCandidate
    {
        $failures = [];
        foreach ($context->attempts as $attempt) {
            $id = spl_object_id($attempt->candidate);
            if ($attempt->exception === null) {
                unset($failures[$id]);
                continue;
            }
            $failures[$id] = ($failures[$id] ?? 0) + 1;
        }

        $tried = [];
        foreach ($this->attemptsSinceSuccess($context->attempts) as $attempt) {
            $tried[spl_object_id($attempt->candidate)] = true;
        }

        $selected = null;
        $selectedFailures = null;
        foreach ($context->candidates as $candidate) {
            if (isset($tried[spl_object_id($candidate)])) {
                continue;
            }
            $count = $failures[spl_object_id($candidate)] ?? 0;
            if ($selected === null || $count < $selectedFailures) {
                $selected = $candidate;
                $selectedFailures = $count;
            }
        }

        return $selected;
    }

    /**
     * @param list<RoutingAttempt> $attempts
     * @return list<RoutingAttempt>
     */
    private function attemptsSinceSuccess(array $attempts): array
    {
        for ($index = count($attempts) - 1; $index >= 0; $index--) {
            if ($attempts[$index]->exception === null) {
                return array_values(array_slice($attempts, $index + 1));
            }
        }

        return $attempts;
    }
}
