# AGENTS.md

## Project standards

- Target PHP 8.5 or newer.
- Keep public APIs strongly typed. Use `declare(strict_types=1);` in every PHP file.
- Follow PSR-12 formatting and the repository `phpcs.xml.dist` ruleset.
- Keep PHPStan passing at the configured level.
- Prefer immutable value objects for message, model, and tool event payloads.
- Do not hardcode API keys. Model providers read credentials from constructor arguments first, then environment variables.
- Use Guzzle/PSR HTTP abstractions for network calls.
- Add PHPUnit coverage for every public behavior change. Tests should favor fake models and Guzzle mock handlers over live external APIs.

## Architecture

- `src/Messages`: provider-neutral content blocks and messages matching Strands WIT/Python/TypeScript shapes.
- `src/Models`: model interfaces, streaming events, aggregators, and HTTP providers.
- `src/Tools`: tool declarations, validation, registry, and function tools.
- `src/Agent`: the agent loop, result types, config, state, and snapshots.
- `src/Conversation`: context-window conversation managers.

## Review checklist

1. `composer cs` passes.
2. `composer analyse` passes.
3. `composer test` passes.
4. New model providers use deterministic unit tests with mocked HTTP responses.
5. New tools validate input before executing user callbacks.
