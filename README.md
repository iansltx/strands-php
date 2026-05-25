# Strands PHP SDK

A PHP 8.5 SDK for building model-driven Strands agents. The API mirrors the Python and TypeScript SDKs: agents hold conversation state, stream model events, execute tools, and continue the loop until the model finishes.

## Installation

```sh
composer require iansltx/strands-sdk
```

## Quick start

```php
<?php

use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Models\OpenAIModel;
use Strands\Tools\FunctionTool;

$calculator = new FunctionTool(
    name: 'calculator',
    description: 'Adds two numbers.',
    inputSchema: [
        'type' => 'object',
        'required' => ['a', 'b'],
        'properties' => [
            'a' => ['type' => 'number'],
            'b' => ['type' => 'number'],
        ],
    ],
    handler: static fn (array $input): string => (string) ($input['a'] + $input['b']),
);

$agent = new Agent(new AgentConfig(
    model: new OpenAIModel(apiKey: getenv('OPENAI_API_KEY') ?: null),
    tools: [$calculator],
    systemPrompt: 'You are a concise assistant.',
));

$result = $agent->invoke('What is 2 + 2?');
echo $result->text();
```

## Quality gates

```sh
composer install
composer cs
composer analyse
composer test
```

The CI workflow runs the same gates on PHP 8.5.
