<?php

declare(strict_types=1);

namespace Strands\ContextManager\Agentic;

/**
 * Filter selecting which messages a compression operation targets.
 *
 * Ports the upstream `MessageType` literal:
 * - "tools": only messages containing a toolUse or toolResult block.
 * - "messages": only messages without any toolUse or toolResult block.
 * - "all": every message.
 */
enum MessageType: string
{
    case All = 'all';
    case Tools = 'tools';
    case Messages = 'messages';
}
