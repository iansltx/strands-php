<?php

declare(strict_types=1);

namespace Strands\Session;

/**
 * Controls how often an orchestrator's `snapshot_latest` is saved automatically.
 *
 * Mirrors upstream `MultiAgentSaveLatestStrategy`:
 *
 * - `node` (default): after every node completes, and again when the invocation ends, so a
 *   mid-run crash resumes at the last node.
 * - `invocation`: only after the whole orchestrator invocation completes (lower I/O; a crash
 *   loses the in-flight run). A large Graph on a remote store can opt down to this.
 *
 * Orchestrators are latest-only — no immutable history and no snapshot trigger.
 */
enum MultiAgentSaveLatestStrategy: string
{
    case Node = 'node';
    case Invocation = 'invocation';
}
