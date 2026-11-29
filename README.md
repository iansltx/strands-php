# Strands PHP SDK

A PHP 8.5 SDK for building Strands agents. It includes the agent loop, provider models, tools, bidirectional streaming, and the assembled harness. The compatibility audit records the shared Python and TypeScript revision and the PHP runtime requirements. [Upstream compatibility](docs/upstream-audit/current-head.md)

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

`OpenAIModel`, `OpenAIResponsesModel`, and `AnthropicModel` accept a configured Guzzle client via `client:`. The supplied client handles authentication when `apiKey:` is omitted. With the default client, `OPENAI_BASE_URL` sets the OpenAI API base, including `/v1` where required, and `ANTHROPIC_BASE_URL` sets the Anthropic service base. The harness uses the main model for web-fetch summaries through these custom endpoints unless you configure a separate model.

Agent tool batches run concurrently by default. Run them in sequence by passing `new SequentialToolExecutor()` from `Strands\Agent` as `AgentConfig::toolExecutor`. The model receives completed tool results in its original request order.

For Gemini on Vertex AI, set `GOOGLE_GENAI_USE_VERTEXAI=true` and `GOOGLE_CLOUD_PROJECT`, and configure Google Application Default Credentials. Set `GOOGLE_CLOUD_LOCATION` to use a regional endpoint. `GeminiVertexConfig` also accepts an explicit access token or credentials. Set `GOOGLE_API_KEY` or `GEMINI_API_KEY` for the Gemini Developer API. [Google Application Default Credentials](https://cloud.google.com/docs/authentication/application-default-credentials)

Amazon Bedrock models use the AWS credential chain when you omit explicit credentials. This includes shared profiles, temporary session credentials, and IAM role credentials. Set `AWS_REGION` or configure a region in your profile. The same credentials and regional endpoint resolution apply to SageMaker, S3, and Bedrock Knowledge Bases. [AWS SDK for PHP credential chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_default_chain.html)

## Assembled harness

Use the harness when you want tool selection, context management, sessions, and memory configured together. This example uses `OPENAI_API_KEY` and opts out of persistent sessions and memory.

```php
<?php

declare(strict_types=1);

use Strands\Harness\Config;
use Strands\Harness\Harness;

require __DIR__ . '/vendor/autoload.php';

$config = Config::define([
    'model' => 'openai/gpt-5.4',
    'instructions' => 'Answer questions about this project.',
    'builtinTools' => ['read'],
    'session' => false,
    'memory' => false,
]);

$agent = Harness::create($config, baseDir: __DIR__);
try {
    echo $agent->invoke('Summarize the README at ' . __DIR__ . '/README.md')->text();
} finally {
    $agent->shutdown();
}
```

The default harness uses Claude Opus 5.5 through Bedrock InvokeModel, chooses an appropriate context manager, and saves sessions and memory under `.agent/`. Set `session` to `['id' => 'my-session']` to resume that session on a later run. Pass a `Sandbox` to `Harness::create()` to run file and shell tools in Docker or over SSH.

`Config::fromJson()` parses portable harness settings. For trusted configurations with executable module references, pass `Config::toRuntimeOptions()` to the factory. A local `.php` file can return an SDK object or an array of named exports. Pass `moduleResolver:` to map Python or TypeScript module references to SDK objects available to PHP.

Use `OTEL_TRACES_EXPORTER=otlp` or `console` to enable harness tracing. The OTLP exporter supports HTTP JSON, HTTP Protobuf, and gzip. Set `OTEL_EXPORTER_OTLP_ENDPOINT` for a collector or `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT` for a full trace endpoint. An existing tracer provider retains control of its exporters. [OTLP exporter configuration](https://opentelemetry.io/docs/specs/otel/protocol/exporter/)

When using the SDK `ContextOffloader` plugin, models can call `retrieve_offloaded_content` with a `pattern`, a `line_range`, or both. Omit selectors for the original content, including binary media.

The SDK can also attach external tools through MCP. [MCP guide](docs/mcp.md)

## Vercel AI SDK models

Install Node and a provider that implements Vercel's `LanguageModelV3`, such as `@ai-sdk/openai@3`. Create a trusted local module that exports the configured model. The Node provider inherits the application's environment for credentials.

```js
// model.mjs
import { openai } from '@ai-sdk/openai';

export default openai.responses('gpt-5.4');
```

```php
use Strands\Models\NodeVercelLanguageModel;
use Strands\Models\VercelModel;

$model = new VercelModel(new NodeVercelLanguageModel(
    modulePath: __DIR__ . '/model.mjs',
    modelId: 'gpt-5.4',
    provider: 'openai.responses',
));
```

Pass `$model` to `AgentConfig`. Configure an AI SDK provider with its package's options in `model.mjs`. Set per-call defaults such as `maxTokens`, `temperature`, or `providerOptions` in the `VercelModel` configuration array.

## Harness programmatic tools

`Strands\Harness\Harness::create()` includes `programmatic_tool_caller`. To use it, install `pydantic-monty==0.0.23` in a Python environment and set `STRANDS_MONTY_PYTHON` to that environment’s interpreter. The tool otherwise uses `python3` from `PATH`. The interpreter runs the program in Monty and sends tool calls back through the PHP agent’s hooks and middleware.

## Cedar authorization

Pass a `.cedar` policy path to the harness `interventions` option, or create `Strands\VendedInterventions\Cedar\CedarAuthorization` and add it to `AgentConfig::interventions`. Install `cedarpy==4.12.2` in a Python environment. Install `cedar-policy-mcp-schema-generator==0.7.0` there too if you want Cedar to generate schemas from tool specs. Set `STRANDS_CEDAR_PYTHON` to the interpreter path when it differs from `python3`.

For temporal policies, pass `Strands\VendedInterventions\Dogwood\DogwoodAuthorization` to `AgentConfig::interventions`. Install `dogwood-aws==1.2.0` in a Python environment. Set `STRANDS_DOGWOOD_PYTHON` to the interpreter path when it differs from `python3`. The handler records tool requests and outcomes in the Dogwood engine for subsequent policy decisions.

## Bidi terminal and audio

Pass console streams to a configured `Strands\Bidi\Agent\BidiAgent` to type messages and see streamed responses.

```php
$console = new \Strands\Bidi\IO\ConsoleIO();
$agent->run([$console->input()], [$console->output()]);
```

For microphone and speaker streams, install the PortAudio system library and `PyAudio>=0.2,<0.3` in a Python environment. Set `STRANDS_AUDIO_PYTHON` to its interpreter path when it differs from `python3`. The streams use the configured model's PCM rates and clear queued playback when the user interrupts.

```php
$audio = new \Strands\Bidi\IO\AudioIO();
$agent->run([$audio->input()], [$audio->output()]);
```

To enable echo cancellation, noise suppression, and automatic gain control, install `numpy>=2,<3` and `pywebrtc-audio>=0.2,<0.3` in the same environment and pass `new AudioIOConfig(audioProcessor: true)` to `AudioIO`.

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
