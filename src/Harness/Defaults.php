<?php

/**
 * Derived from strands-agents/harness-sdk at 823eabffa (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Harness;

final class Defaults
{
    public const UPSTREAM_REVISION = '823eabffa8a18de92a781697eafb3c221103169e';
    public const DEFAULT_MODEL = 'bedrock/global.anthropic.claude-opus-5';
    public const DEFAULT_EFFORT = 'auto';
    public const DEFAULT_CONTEXT_MANAGER = 'auto';
    public const DEFAULT_CACHING = 'auto';
    public const DEFAULT_SESSION = true;
    public const DEFAULT_SKILLS = true;
    public const DEFAULT_MEMORY = true;
    public const DEFAULT_SESSION_DIR = './.agent/sessions';
    public const DEFAULT_SKILLS_DIR = './.agent/skills';
    public const DEFAULT_MEMORY_DIR = './.agent/memory';
    public const DEFAULT_SUBAGENT_MAX_DEPTH = 2;

    public const BUILTIN_TOOL_NAMES = [
        'shell', 'read', 'write', 'edit', 'web_fetch', 'web_search', 'programmatic_tool_caller', 'subagent',
    ];
    public const DEFAULT_BUILTIN_TOOLS = self::BUILTIN_TOOL_NAMES;
    public const BUILTIN_PLUGIN_NAMES = ['todos', 'environment'];
    public const DEFAULT_BUILTIN_PLUGINS = self::BUILTIN_PLUGIN_NAMES;
    public const EFFORT_LEVELS = ['auto', 'off', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];
    public const MODULE_KINDS = [
        'tool', 'subagent', 'plugin', 'sandbox', 'memory-store', 'model', 'intervention', 'agent-config',
    ];
    public const MODULE_LANGUAGES = ['typescript', 'python'];
    public const BUILTIN_TOOL_CONFIG_KEYS = [
        'read' => ['media'],
        'shell' => ['description'],
        'web_fetch' => ['model', 'transport'],
        'programmatic_tool_caller' => ['allowedTools', 'timeout'],
        'subagent' => ['maxDepth'],
    ];

    private function __construct()
    {
    }

    /** Fresh portable defaults: objects are stdClass, lists are arrays. */
    public static function config(): \stdClass
    {
        return (object) [
            'name' => 'Strands harness',
            'description' => '',
            'instructions' => '',
            'model' => self::DEFAULT_MODEL,
            'modelModule' => null,
            'effort' => self::DEFAULT_EFFORT,
            'tools' => [],
            'subagents' => [],
            'mcpServers' => new \stdClass(),
            'builtinTools' => self::DEFAULT_BUILTIN_TOOLS,
            'caching' => true,
            'contextManager' => self::DEFAULT_CONTEXT_MANAGER,
            'session' => self::DEFAULT_SESSION,
            'skills' => self::DEFAULT_SKILLS,
            'memory' => self::DEFAULT_MEMORY,
            'memoryStores' => [],
            'plugins' => [],
            'builtinPlugins' => self::DEFAULT_BUILTIN_PLUGINS,
            'interventions' => null,
            'interventionModules' => [],
            'sandbox' => null,
            'agentConfigModules' => new \stdClass(),
            'dependencies' => (object) ['typescript' => new \stdClass(), 'python' => []],
            'agentConfig' => new \stdClass(),
        ];
    }
}
