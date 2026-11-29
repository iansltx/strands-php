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

## Harness programmatic tools

`Strands\Harness\Harness::create()` includes `programmatic_tool_caller`. To use it, install `pydantic-monty==0.0.23` in a Python environment and set `STRANDS_MONTY_PYTHON` to that environment’s interpreter. The tool otherwise uses `python3` from `PATH`. The interpreter runs the program in Monty and sends tool calls back through the PHP agent’s hooks and middleware.

## Quality gates

```sh
composer install
composer cs
composer analyse
composer test
```

Automatic fixes for code style issues can be applied via the PHP_CodeSniffer `phpcbf` utility:

```sh
composer cbf
```

The CI workflow runs the same gates on PHP 8.5.

## Contributing

### Docker Development Image

This repository ships a standardized Dockerfile for a development image, based on the official `composer:latest` image (Alpine), which provides:

- PHP 8.5 with Xdebug (required for test code coverage)
- Composer
- Prettier (for non-PHP code formatting)

Build the Docker image, tagging with `strands-php`:

```sh
docker buildx build --pull --load --tag strands-php .
```

By default, the container entrypoint is `composer`. Install vendor dependencies with

```sh
docker run --rm -it -v $(pwd):/app strands-php install
```

The quality gate scripts can also be run directly:

```sh
docker run --rm -it -v $(pwd):/app strands-php test
docker run --rm -it -v $(pwd):/app strands-php cs
docker run --rm -it -v $(pwd):/app strands-php analyse
```

The entrypoint supports pass-through functionality to run other executables:

```sh
docker run --rm -it -v $(pwd):/app strands-php php -v
docker run --rm -it -v $(pwd):/app strands-php prettier check .
docker run --rm -it -v $(pwd):/app strands-php bash
```

### Code Coverage

1. Run the test suite, creating an HTML code coverage report in the "coverage/" directory:

```shell
docker run --rm --volume $(pwd):/app strands-php test-coverage
```

2. Serve the HTML code coverage report locally from http://localhost:8000.

```shell
docker run --rm --volume $(pwd):/app --publish 8000:80 strands-php php -S 0.0.0.0:80 -t coverage
```
