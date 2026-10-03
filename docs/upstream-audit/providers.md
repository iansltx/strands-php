> Historical audit notes captured during the 3 October 2026 catch-up. Some gaps described below have since been implemented. Use `CATCH_UP_PROGRESS.md` and the commit ledger in `docs/upstream-sync.md` for current status. History lists can include later or branch-only commits; check ancestry against each pinned language release before treating a change as required.

# Provider/model/message upstream audit

Pinned Python python/v1.57.2 (c73253db); TypeScript typescript/v1.19.0. Baseline python/v1.41.0 and typescript/v1.3.0. Commit ranges below include preserved monorepo rename history; provider-dependent SDK versions are intentionally not adopted into PHP.

## Concrete gaps / work units

1. Messages: audio content bytes/location source is missing (7f9a0b89, a1e880a2); durable tracking_id/id missing (a1915b6c). Add immutable payload, factory/hydration, appended optional trackingId. Agent assigns/preserves tracking IDs independently.
2. Usage: OpenAI Responses input_tokens_details.cached_tokens/cache_write_tokens and Chat prompt_tokens_details.cache_write_tokens missing (d858c343, 73a6fc2c, 15399af0, 59fa7495, b660f0e5). Anthropic excludes cached tokens from input token total (21b314f0). Gemini thinking and tool-use prompt tokens missing (aac15db5); basic cache reads already supported.
3. OpenAI Responses: assistant text output_text history is invalid and should be string content (6d1eda96). Function call/output items incorrectly nested inside message content; image/document request blocks encoded as JSON instead of provider media (ff73bd91, 20ecff5e); location documents should be skipped (ec2d4108). Stream failures currently only set StopReason.Error rather than raising provider errors (e03f8644, 3c234b2f); incomplete max_output_tokens with tool call currently wins ToolUse (4bddde64). Nonstream failures aren't mapped. Request params already merged; schema/tool lists aren't mutated. Missing tool call IDs have fallback.
4. OpenAI-compatible: tool results already emitted before text (5f636bbc). Document filename lacks format suffix (83211400), media tool results currently stringified (20ecff5e). cachePoint currently converted to JSON text rather than skipped (36289b8d). Nonstream supported (d39b1d6a), Unicode serialization requires Support\Json verification (e57bd444), reasoning vLLM delta handling requires inspection (5c22068c).
5. Cache: CacheConfig missing cache_key string/False optout, system_prompt_ttl bool/string, tools_ttl bool/string/None semantics (f34de8c0, 697c833d, 8e403d78); current toolsTtl supports strings only and injects tool cache point whenever cacheConfig exists. OpenAI/Responses/LiteLLM/Mistral prompt_cache_key and retention mapping absent; session default derives strands-<session_id> (7462908f). Ollama/Writer/SageMaker/llama.cpp accept config via array but routing semantics require parity verification (42aedfc0, 9be952fd). Explicit provider params override derived fields. Anthropic cache-control TTL currently dropped (d2d1cd20). Cache strategy resolution/gating legacy cacheTools required (55803bc7). Bedrock hand placed last-user point/non-PDF positioning/injected-content ordering require updates (d69941a0,beddc3f7,d2567ce5).
6. Gemini: request ReasoningBlock falls back to JSON text and toolUse reasoningSignature is dropped; thought signature deltas and thought text not represented (9a020b71,5b7e5867). Tool results use toolUseId as name instead of name resolved from history; display names/media semantics need parity (02568f8c). Tool choice already present (0ab31d7c); safety blocked metadata needs review (8bccf57f); Vertex SDK mode not currently exposed by PHP.
7. Bedrock: API key auth missing (01a5aadb), region/auth/environment semantics to validate (81bccd84). Nova tool-result JSON coercion missing (5204f764), tool input normalization missing (226a0f24). Shared audio forwarding missing. Empty content blocks handled by generic aggregation but converter requires review (e3e277f5); reasoning missing reasoningText/signature-only handling needs review (26ee1a11,589c395c). Redaction guardrail trace disabled, guard wrappers format allowlist/qualifiers and 3gp normalization need verification (cab36d0a,527ad68a,6ab71c61,7bf43932). Mantle routing runtime endpoint and nested prefixes currently absent in OpenAI constructors (23997288,7766a239,056f325b,9a8349db,21b27d40). TS requestTimeout is newer than pinned TS1.19? Verify release ancestry before port (153c4230).
8. Anthropic: unsupported image/document formats currently fallback JSON or empty rather than reject (651f771b,a2ac1180), URL images/media native requests need verification (8c3b2102,ba300783). Server tools seam missing: native tools should append rather than clobber Strands tools; web_search results adapter must not invent client tool use (a0cbf29f). Cache reads/writes emitted already (0da9ba62).
9. Model API: context_window_limit and estimateUtilization missing (c84b618a); published Claude/GPT families limits missing (dc10b50d,c93666c6,0ab57b24). ModelRouter and classifier routing missing (26770e17,90e05868,f861b339,f2f15f46). countTokens JSON already accounted (8f4a8ebe); common overflow patterns need Mantle input_tokens + max_tokens error additions (333885bb,6c01deef).
10. SageMaker/llama.cpp: payload parts with multiple SSE events and vLLM reasoning keys/top-level sampler/trailing usage require inspection (f51718eb,4ca81da5,9c077c43,08d71e5f). PHP uses HTTP transport rather than vendor SDK compatibility versions. Mistral inherits OpenAI image support already (8423dd30). LlamaAPI deprecation should be documented, retain BC (36c9e410).
11. Crosscutting cancellation and injected content require coordinated Agent/context integration (726b71a5,24094c11,2c6c5317,d2567ce5). TS-only Vercel provider not in PHP; implementing generic native dependency-backed TS adapters is not direct PHP parity.

## Exhaustive Python provider/model history

ec2d4108 fix(models): skip location-source documents in OpenAIResponsesModel message formatting (#4706)
0ab57b24 fix(models): add context window limits for Sonnet 5.5, Opus 5.5, Fable 5.1 (py + ts) (#4694)
226a0f24 fix(bedrock): normalize tool inputs before replay (#4625)
15399af0 fix(openai-responses): map cache_write_tokens to cacheWriteInputTokens (#4193)
21b314f0 fix(anthropic): include cache tokens in totalTokens (#4219)
43b15b72 fix: simplify and clarify CLI UX; fix bugs (#4548)
59fa7495 fix(openai): surface prompt-cache write tokens on Chat Completions (#4361)
9a8349db feat(models): select the bedrock-runtime endpoint from bedrock_mantle_config (#4360)
a9361c54 feat(bidi): accept shared content blocks as input (#4331)
a0cbf29f feat(anthropic): non-clobbering seam for Anthropic-direct server-side tools (web search) (#3568)
8423dd30 fix(mistral): preserve image blocks in requests (#4200)
08ed4cfd feat(context-py): port strategy presets and agent rewire (#4282)
7462908f feat: automatically use openAI prompt-cache keys from session id (#4083)
056f325b fix(models): route Bedrock Mantle openai.gpt-6-* to /openai/v1 (#4267)
21b27d40 fix(models): resolve nested Bedrock model prefixes (#4221)
42aedfc0 feat: accept cache_config on Ollama, Writer, and SageMaker (#4232)
55803bc7 fix: gate the deprecated cache_tools point on the resolved cache strategy (#4186)
4bddde64 fix(openai): report max_tokens when a Responses function call is cut off (#4139)
9be952fd feat: add cache config to llama.cpp (#4127)
26ee1a11 fix(bedrock): handle missing reasoningText in non-streaming conversion (#4124)
8e403d78 feat(models): add tools_ttl to CacheConfig and deprecate cache_tools (#3893) (#3985)
f51718eb fix(sagemaker): parse each SSE event within a PayloadPart (#4036)
36c9e410 chore(python): deprecate LlamaAPI model provider (#4011)
eabcb137 feat(models): add cache_config to Mistral (#3986)
01a5aadb feat(bedrock): support API key authentication (#3601)
726b71a5 feat(python): inject an external cancellation signal into agent invocations (#3999)
90e05868 feat(routing): add configurable classifier strategy (#3846)
6c01deef fix(bedrock): detect Mantle context overflow errors (#3973)
83211400 fix(openai): append the format to message document filenames (#3912)
08d71e5f fix(llamacpp): yield trailing usage metadata chunk after finish_reason (#3902) (#3955)
f34de8c0 feat(models): add cache_key to CacheConfig for key-routed cache providers (#3949)
5204f764 fix: convert JSON content blocks to text for Amazon Nova models in tool results (#1985)
cab36d0a fix(models/bedrock): redact blocked content when guardrail trace is disabled (#3772)
36289b8d fix(models): warn and skip cachePoint message blocks instead of raising (#3947)
aac15db5 fix: count Gemini tool-use tokens as input and thinking tokens as output (#3892)
697c833d fix(bedrock)!: cache system prompt in auto mode (#3681)
7f9a0b89 feat(python): add audio content blocks (#3862)
2a4fc5d3 style(python): apply ruff formatting (#3866)
651f771b fix(anthropic): raise on unsupported document and image formats instead of sending undeliverable requests (#3790)
8bd807df fix(bedrock): inherit cache_config ttl on an untimed tools cache point (#3858)
d2567ce5 feat: add injected content behind cache points (#3704)
333885bb fix(openai): classify Bedrock Mantle context-overflow errors (#3722)
27fccbfd fix(bedrock): omit falsy cache point TTLs (#3799)
d2d1cd20 feat(anthropic): enable prompt caching via cache_config and cache_tools (#3571)
26770e17 feat(model-routing): add ModelRouter and accept it via Agent(model=) (#3474)
1114e8b0 fix(bedrock/py): retry incompatible tool-result turns (#3622)
9a020b71 fix(models/gemini): emit thought signature as its own reasoning delta (#3306)
20ecff5e fix(openai): send tool-result documents as file_data, not file_url (#3674)
d69941a0 fix(bedrock): honor a cache point placed in the last user message (#3677)
ff73bd91 fix(openai): send document content as file_data on the Responses API (#3576)
7766a239 fix(mantel):mantle base path routing (#3691)
c84b618a feat(model): add estimateUtilization method to Model base class (#3641)
0ab31d7c feat: support Tool Choice for Gemini in Python (#3551)
c93666c6 feat: add context window limits for Claude 5 and GPT-5.6 families (#3629)
527ad68a fix(bedrock): skip guardContent wrap for unsupported image formats (#3607)
e03f8644 fix(python): surface Responses stream failures (#3427)
9c077c43 fix(models/llamacpp): send llama.cpp sampler params at the top level, not under extra_body (#3423)
81bccd84 fix: verify aws region (#3412)
6d1eda96 fix(openai): replay assistant text history as valid string-content input in Responses adapters (#3399)
7fb9a306 docs(py): document Bedrock strict_tools schema constraints (#3261)
beddc3f7 fix(bedrock): place cache point before non-PDF document blocks (#2001)
4c517857 fix(models/gemini): detect throttling via ClientError status attribute (#3228)
4ca81da5 fix(sagemaker): support vLLM v0.16.0+ reasoning field in streaming and non-streaming paths (#3252)
5b7e5867 fix(gemini): handle tool usage after reasoning content (#1647)
a1915b6c feat: add durable identifiers to messages (#2836)
23997288 fix(openai): route gpt-5 mantle traffic through /openai/v1 base path (#3032)
0da9ba62 fix(py-anthropic): surface cache_read/write input tokens in metadata chunk (#2302)
6ab71c61 fix(bedrock): treat guardContent qualifiers as optional (#3027)
4809e9db fix: update outdated document url of exception note (#2049)
6960e81b fix(models): raise ContextWindowOverflowException for ollama/llama/mistral/writer (#2958)
ba300783 fix(anthropic): map webp images explicitly (#2304)
7bf43932 fix(bedrock): normalize 3gp video format (#2306)
4b42bc0a fix(gemini): update GeminiModel to handle empty tools in Vertex AI mode (#1040)
c5f72ca7 fix(anthropic): bypass model_dump on content_block_stop (#2953)
3de8f0ac fix(litellm): generate toolUseId when missing from provider (#2949)
ffe4f5d4 fix: forward structured output request params for OpenAI Chat Completions (#2944)
57cb09cc feat(models)!: support mistralai 2.x in Mistral provider (#2917)
8029b255 fix(openai-responses): prevent tool list mutation across API calls (#2551)
47307ec1 fix(ollama): avoid UnboundLocalError on empty model stream (#2823)
6dd78a08 fix: consume orphaned task exception on stream cancellation (#2916)
e57bd444 fix: preserve non-ASCII text in provider tool-result and tool-call serialization (#2661)
e955e450 fix: pass structured output request params (#2396)
e6b5fd75 fix(bedrock): fix on-demand throughput doc URL to preserve anchor fragment (#2228)
d39b1d6a fix: support non-streaming OpenAI chat completions (#2400)
e3e277f5 fix: handle empty Bedrock content blocks (#2656)
5c1247e2 feat: make BedrockModel.format_request public
d858c343 fix: report OpenAI Responses cached tokens (#2663)
2eafc765 feat: add internal middleware system for InvokeModelStage (#2760)
dc10b50d feat: add claude-opus-4-8 to context window limits (#2676)
8f4a8ebe fix: include json blocks in counting tokens (#2639)
ff37eb0a chore: update repository references to harness-sdk (#2618)
9c17f2e9 feat: add Limits and support it during invoke/stream (#2360)
5c22068c fix(openai): read vllm reasoning deltas (#2354)
8bccf57f fix(gemini): handle safety-blocked metadata (#2353)
155239dc feat(gemini): plumb through cache tokens in metadata events (#2287)
babc25c4 chore: prepare directory layout for monorepo convergence (#2317)

## Exhaustive TypeScript provider/model history

9248cab3 fix(context-ts): accept a ContextManager instance in Agent contextManager (#4459)
153c4230 feat(bedrock): requestTimeout option on BedrockModel (#4408)
3bbfb60a fix(agent): reject unrecognized limits keys instead of silently applying no cap (#4356)
a0cbf29f feat(anthropic): non-clobbering seam for Anthropic-direct server-side tools (web search) (#3568)
a8b1b90a feat(context-ts): add context strategy presets + rewire defaults to use class (#4256)
7462908f feat: automatically use openAI prompt-cache keys from session id (#4083)
056f325b fix(models): route Bedrock Mantle openai.gpt-6-* to /openai/v1 (#4267)
5f636bbc fix(openai): emit tool results before user text to preserve tool_use/tool_result adjacency (#4234)
3b4ca85d fix(vercel): emit tool results before user text to preserve tool_use/tool_result adjacency (#4138)
3f2ee2fe feat(context-manager): add session support for L1 (#4118)
a02c1db8 feat: support caching for vercel provider (#4055)
f2f15f46 feat(ts): porting classifier routing strategy from python (#3987)
a6c2e5e8 fix: count cached tokens in context-size and compaction baseline (#3886)
f861b339 feat(ts): add model routing (#3903)
130633fc feat(typescript): add sessionId getter to Agent (#4000)
24094c11 fix: forward cancellation signal to OpenAI (#3936)
5cadef43 fix(telemetry): emit semconv-compliant cache usage attributes (#3964)
f34de8c0 feat(models): add cache_key to CacheConfig for key-routed cache providers (#3949)
cab36d0a fix(models/bedrock): redact blocked content when guardrail trace is disabled (#3772)
aac15db5 fix: count Gemini tool-use tokens as input and thinking tokens as output (#3892)
697c833d fix(bedrock)!: cache system prompt in auto mode (#3681)
a1e880a2 feat(typescript): add audio content blocks (#3865)
2b2d9bd4 fix: read prompt_tokens_details cache reads in TS OpenAI Chat (#3885)
0ca278c4 feat(ts): add execution-scoped cancellation to ToolContext (#3807)
d2567ce5 feat: add injected content behind cache points (#3704)
27fccbfd fix(bedrock): omit falsy cache point TTLs (#3799)
8c3b2102 fix(anthropic): deliver url-source images instead of silently dropping them (#3792)
a2ac1180 fix(anthropic): throw on undeliverable document blocks instead of silently dropping them (#3786)
d2d1cd20 feat(anthropic): enable prompt caching via cache_config and cache_tools (#3571)
2c6c5317 fix(ts): abort in-flight Bedrock requests on cancellation (#3337)
d69941a0 fix(bedrock): honor a cache point placed in the last user message (#3677)
7766a239 fix(mantel):mantle base path routing (#3691)
dcf09bb9 feat(storage-ts): accept storage as optional top-level Agent parameter (#3660)
c84b618a feat(model): add estimateUtilization method to Model base class (#3641)
c93666c6 feat: add context window limits for Claude 5 and GPT-5.6 families (#3629)
81bccd84 fix: verify aws region (#3412)
6d1eda96 fix(openai): replay assistant text history as valid string-content input in Responses adapters (#3399)
3c234b2f fix(openai): surface Responses stream failures (#3290)
d2fc5080 fix(vercel): detect tool use from streamed content when finish_reason is non-tool (#3206)
d1fbd75b fix(models/openai): use /openai/v1 Mantle base URL for the Responses API (#3280)
beddc3f7 fix(bedrock): place cache point before non-PDF document blocks (#2001)
60fc4433 feat: add unified storage interface (#3099)
32b8a092 feat(checkpoint): port durable-execution checkpoints to TypeScript (#3103)
a1915b6c feat: add durable identifiers to messages (#2836)
22419176 feat(ts-metrics): expose metrics getter on LocalAgent (#3116)
b07fadb0 feat(ts): preserve MCP output schemas (#3109)
f9fe1dc1 fix(model): drop blank text content blocks before send (#3029)
06bafa05 ci(typescript): bump the development-dependencies group across 1 directory with 10 updates
4173b73d ci(typescript): bump dev-dependency majors (#2935)
02568f8c fix(google): disambiguate Gemini tool-result part displayNames (#2881)
0bed4851 fix(openai): handle non-string error code in classifyOpenAIError (#2850)
73a6fc2c fix(openai): report Responses prompt-cache tokens (TypeScript) (#2782)
ee4e69e2 feat!: copy middleware context inputs to prevent accidental mutation (#2742)
efa837af feat: integrate Sandbox with Agent (#2563)
ca9569db feat: add middleware system for wrapping agent stages (#2681)
589c395c fix(bedrock): preserve signature-only reasoning blocks across turns (#2704)
43cc86e8 feat(context): add message pinning to conversation managers (#2644)
dc10b50d feat: add claude-opus-4-8 to context window limits (#2676)
a2f1425c fix: surface MaxTokensError when max_tokens truncates tool input JSON (#2620)
f53293df fix: update package-lock.json file to resolve wasm dependencies (#2564)
dd7b41de fix: realign provider context-overflow patterns and drop MIT dual-license (#2394)
840874e1 feat: add per-invocation limits (turns / outputTokens / totalTokens) (#1106)
117ce4e9 feat(steering): add vended-interventions/steering module (#1084)
4dd13ca3 feat(bedrock): add TTL support for prompt caching (#1089)

## Completed implementations / evidence

- c8eda08: audio+trackingId messages, OpenAI prompt/Responses cache-write/read aliases. Upstream 7f9a0b89/a1e880a2/a1915b6c/d858c343/15399af0/59fa7495. UpstreamProviderMessageTest 6/16 focused assertions; all repo gates passed after integration.
- dc2367f: valid Responses history/tool items/native input+tool media/location skip, failed/error events and HTTP error mapping, max token stop precedence + deferred malformed-input aggregation, document extension. Upstream 6d1eda96/ff73bd91/20ecff5e/ec2d4108/e03f8644/3c234b2f/4bddde64/83211400. UpstreamProviderResponsesTest 8 tests; regression focused34/124, full320/1965.
- db7bec9: Gemini thoughts/signatures/native function IDs/tool history signatures/names, cache marker skip, split input/output token buckets. Upstream 9a020b71/5b7e5867/aac15db5, baseline signature contract. UpstreamProviderGeminiTest3, focused16/78, full342/2067.
- Pending Unit4: exact published context-window metadata table + contextWindowLimit + estimateUtilization input-token ratio; nested prefixes, explicit config overrides, deployment models excluded, fallback200k. Upstream c84b618a/dc10b50d/c93666c6/0ab57b24/21b27d40. UpstreamProviderMetadataTest4/15.

## Confirmed preexisting equivalence / language adaptation

- Nonstream OpenAI Chat and native Gemini tool choice already supported before changes (d39b1d6a/0ab31d7c).
- OpenAI-compatible toolResult placement already occurs before text; preserved and Responses updated (5f636bbc).
- Tool-use fallback IDs already present in OpenAI-compatible/LiteLLM (3de8f0ac), Gemini now uses native IDs or unique fallback.
- Tool schema/request arrays freshly constructed so Responses mutation issue does not occur (8029b255).
- Generic JSON token estimation already counts JsonBlock (8f4a8ebe).
- Provider-native SDK compatibility migrations (Mistral 2.x57cb09cc, Anthropic model_dump c5f72ca7, vLLM client object APIs) map to mocked Guzzle request/response contracts; PHP does not depend on those language clients.
- Gemini Vertex AI credential/sdk options need explicit PHP API design rather than vendor-client configuration copy; existing API key mode sends tools only when nonempty (4b42bc0a).
- Python asyncio orphan-task exception/cancellation scheduling fixes (6dd78a08) are not direct changes to synchronous PHP iteration; cancellation contract coordinates core.
- Upstream repo reference/style/docs-only commits ff37eb0a/2a4fc5d3/4809e9db/7fb9a306/e6b5fd75 do not change PHP public behavior; PHP architecture/docs reference pinned upstream project.
