<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Messages\ContentBlock;

final readonly class SwarmContext implements \JsonSerializable
{
    public SharedContext $shared;

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $originalInput
     * @param list<string> $availableMemberIds
     * @param list<SwarmMemberResult> $history
     * @param array<string, string> $sharedContext
     */
    public function __construct(
        public string|ContentBlock|array $originalInput,
        public string $currentMemberId,
        public array $availableMemberIds,
        public array $history,
        public array $sharedContext,
        public ?SwarmHandoff $previousHandoff = null,
        ?SharedContext $shared = null,
    ) {
        if ($currentMemberId === "") {
            throw new \InvalidArgumentException(
                "Swarm context current member id must be a non-empty string.",
            );
        }

        $this->shared = $shared ?? new SharedContext($sharedContext);
    }

    public function lastResult(): ?SwarmMemberResult
    {
        if ($this->history === []) {
            return null;
        }

        return $this->history[count($this->history) - 1];
    }

    /** @return list<string> */
    public function visitedMemberIds(): array
    {
        return array_map(
            static fn(SwarmMemberResult $result): string => $result->memberId,
            $this->history,
        );
    }

    /** @return array<string, string> */
    public function texts(): array
    {
        $texts = [];
        foreach ($this->history as $result) {
            $texts[$result->memberId] = $result->text();
        }

        return $texts;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            "currentMemberId" => $this->currentMemberId,
            "availableMemberIds" => $this->availableMemberIds,
            "history" => $this->history,
            "sharedContext" => $this->sharedContext,
            "shared" => $this->shared,
            "previousHandoff" => $this->previousHandoff,
        ];
    }
}
