<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use ArrayObject;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Interrupt\InterruptState;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Support\Uuid5;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\VendedTools\HandoffToUser;
use Strands\VendedTools\HtmlToMarkdown;
use Strands\VendedTools\WebFetch;
use Strands\VendedTools\WebFetchException;

final class UpstreamVendedToolsRound1Test extends TestCase
{
    // ---- ToolContext::interrupt -------------------------------------------------

    public function testInterruptRegistersAndThrowsWithTheUpstreamIdShape(): void
    {
        $interruptState = new InterruptState();
        $context = $this->unitToolContext($interruptState);

        try {
            $context->interrupt('approval', 'need a decision');
            self::fail('Expected InterruptException on the first call.');
        } catch (InterruptException $exception) {
            self::assertSame(
                'v1:tool_call:ctx-tool-1:225d3982-9eb3-5ce9-93ca-f09a444307f7',
                $exception->interrupt->id,
            );
            self::assertSame('approval', $exception->interrupt->name);
            self::assertSame('need a decision', $exception->interrupt->reason);
            self::assertNull($exception->interrupt->response);
            self::assertSame([$exception->interrupt], $interruptState->all());
        }
    }

    public function testInterruptReturnsTheStoredResponseOnceTheAgentResumed(): void
    {
        $interruptState = new InterruptState();
        $interruptState->activate([new Interrupt(
            id: 'v1:tool_call:ctx-tool-1:225d3982-9eb3-5ce9-93ca-f09a444307f7',
            name: 'approval',
            reason: 'need a decision',
            response: 'approved-by-user',
        )]);
        $context = $this->unitToolContext($interruptState);

        self::assertSame('approved-by-user', $context->interrupt('approval', 'need a decision'));
        self::assertCount(1, $interruptState->all());
    }

    public function testInterruptRegistersAndReturnsAPreemptiveResponse(): void
    {
        $interruptState = new InterruptState();
        $context = $this->unitToolContext($interruptState);

        self::assertSame('early-answer', $context->interrupt('approval', 'need a decision', 'early-answer'));
        $registered = $interruptState->all();
        self::assertCount(1, $registered);
        self::assertSame(
            'v1:tool_call:ctx-tool-1:225d3982-9eb3-5ce9-93ca-f09a444307f7',
            $registered[0]->id,
        );
        self::assertSame('early-answer', $registered[0]->response);
    }

    public function testInterruptReRaisesAnUnansweredInterruptEvenWithAPreemptiveResponse(): void
    {
        $pending = new Interrupt(
            id: 'v1:tool_call:ctx-tool-1:225d3982-9eb3-5ce9-93ca-f09a444307f7',
            name: 'approval',
        );
        $interruptState = new InterruptState();
        $interruptState->activate([$pending]);
        $context = $this->unitToolContext($interruptState);

        try {
            $context->interrupt('approval', 'again', 'ignored-answer');
            self::fail('Expected InterruptException while no response is stored.');
        } catch (InterruptException $exception) {
            self::assertSame($pending, $exception->interrupt);
            self::assertNull($exception->interrupt->response);
        }
    }

    public function testInterruptThrowsWithTheLiveInterruptWhileWaitingForAResponse(): void
    {
        $pending = new Interrupt(
            id: 'v1:tool_call:ctx-tool-1:225d3982-9eb3-5ce9-93ca-f09a444307f7',
            name: 'approval',
        );
        $interruptState = new InterruptState();
        $interruptState->activate([$pending]);
        $context = $this->unitToolContext($interruptState);

        try {
            $context->interrupt('approval', 'again');
            self::fail('Expected InterruptException while no response is stored.');
        } catch (InterruptException $exception) {
            self::assertSame($pending, $exception->interrupt);
            self::assertCount(1, $interruptState->all());
        }
    }

    public function testInterruptWithoutInterruptStateThrowsLogicException(): void
    {
        $context = $this->unitToolContext();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('agent instance attribute not set');
        $context->interrupt('approval', 'need a decision');
    }

    // ---- Uuid5 -------------------------------------------------------------------

    public function testUuid5MatchesUpstreamOidNamespaceValues(): void
    {
        self::assertSame('b45a3dba-1c06-5494-8ee2-2516f7e45307', Uuid5::of('strands:handoff-to-user'));
        self::assertSame('225d3982-9eb3-5ce9-93ca-f09a444307f7', Uuid5::of('approval'));
        self::assertSame(Uuid5::of('approval'), Uuid5::with(Uuid5::NAMESPACE_OID, 'approval'));
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
            Uuid5::of(''),
        );
    }

    public function testUuid5RejectsMalformedNamespaces(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Uuid5::with('nope', 'name');
    }

    // ---- HandoffToUser ----------------------------------------------------------

    public function testHandoffToolInterruptsTheLoopAndReturnsTheHumanResponse(): void
    {
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse('handoff_to_user', 'pause-1', '{"message":"Approve the release?"}'),
                Events::text('resumed and finished'),
            ]),
            tools: [HandoffToUser::make()],
        ));

        $interrupted = $agent->invoke('please continue');

        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertCount(1, $interrupted->interrupts);
        self::assertSame('strands:handoff-to-user', $interrupted->interrupts[0]->name);
        self::assertSame('Approve the release?', $interrupted->interrupts[0]->reason);
        self::assertSame(
            'v1:tool_call:pause-1:b45a3dba-1c06-5494-8ee2-2516f7e45307',
            $interrupted->interrupts[0]->id,
        );
        self::assertCount(2, $agent->messages());

        $interrupt = $interrupted->interrupts[0];
        $resumed = $agent->resume([$interrupt->id => 'approved by user']);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertSame('resumed and finished', $resumed->text());
        self::assertCount(4, $agent->messages());
        $toolResult = $agent->messages()[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertSame('pause-1', $toolResult->toolUseId);
        self::assertSame('success', $toolResult->status);
        $resultText = $toolResult->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame('approved by user', $resultText->text);
    }

    public function testRenamedHandoffToolKeepsTheInterruptNameConstant(): void
    {
        $tool = HandoffToUser::make(name: 'pause_and_ask');

        self::assertSame('pause_and_ask', $tool->name());
        self::assertSame(HandoffToUser::DEFAULT_DESCRIPTION, $tool->description());
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse('pause_and_ask', 'pause-2', '{"message":"Continue?"}'),
                Events::text('done after answer'),
            ]),
            tools: [$tool],
        ));

        $interrupted = $agent->invoke('go');

        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertCount(1, $interrupted->interrupts);
        self::assertSame('strands:handoff-to-user', $interrupted->interrupts[0]->name);
        self::assertSame(
            'v1:tool_call:pause-2:b45a3dba-1c06-5494-8ee2-2516f7e45307',
            $interrupted->interrupts[0]->id,
        );
    }

    public function testHandoffToolRejectsBlankMessageWithAnErrorToolResult(): void
    {
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse('handoff_to_user', 'blank-1', '{"message":"   "}'),
                Events::text('cannot proceed'),
            ]),
            tools: [HandoffToUser::default()],
        ));

        $result = $agent->invoke('go');

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        $toolResult = $agent->messages()[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertSame('blank-1', $toolResult->toolUseId);
        self::assertSame('error', $toolResult->status);
        $resultText = $toolResult->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame('Error: `message` must not be empty', $resultText->text);
        self::assertSame('cannot proceed', $result->text());
    }

    // ---- WebFetch: markdown mode ---------------------------------------------------

    public function testWebFetchMarkdownModeConvertsHtmlToStrippedMarkdown(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(200, ['content-type' => 'text/html; charset=utf-8'], self::RELEASE_NOTES_HTML),
        ], $history);
        $tool = WebFetch::make(mode: 'markdown', client: $client);

        $result = $this->runTool($tool, ['url' => 'https://page.test/release']);

        self::assertSame('success', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame(
            "# Release notes\n\n# Notes\n\n- alpha\n- beta\n\n"
            . 'Read the [details](https://docs.test/a). Also `run()`.',
            $resultText->text,
        );
        self::assertCount(1, $history);
        self::assertSame('strands-agents-web-fetch/1.0', $this->historyRequest($history, 0)->getHeaderLine('User-Agent'));
        self::assertSame('text/html,application/xhtml+xml;q=0.9,*/*;q=0.8', $this->historyRequest($history, 0)->getHeaderLine('Accept'));
        self::assertSame(WebFetch::DESCRIPTION_MARKDOWN, $tool->description());
    }

    public function testWebFetchMarkdownModeReturnsNonHtmlBodiesAsIs(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"key": "value"}'),
        ], $history);
        $tool = WebFetch::make(mode: 'markdown', client: $client);

        $result = $this->runTool($tool, ['url' => 'https://api.test/data']);

        self::assertSame('success', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame('{"key": "value"}', $resultText->text);
    }

    public function testWebFetchDecodesDeclaredCharsets(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(200, ['Content-Type' => 'text/plain; charset=latin-1'], "caf\xe9"),
        ], $history);
        $tool = WebFetch::make(mode: 'markdown', client: $client);

        $result = $this->runTool($tool, ['url' => 'https://page.test/cafe']);

        self::assertSame('success', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame('café', $resultText->text);
    }

    public function testWebFetchRejectsBodiesBeyondTheByteBudget(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(200, ['Content-Type' => 'text/plain'], str_repeat('x', 12)),
        ], $history);
        $tool = WebFetch::make(mode: 'markdown', maxBytes: 8, client: $client);

        $result = $this->runTool($tool, ['url' => 'https://page.test/big']);

        self::assertSame('error', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame(
            'Error: Response body exceeded 8 bytes. Refusing to buffer more.',
            $resultText->text,
        );
        self::assertInstanceOf(WebFetchException::class, $result->error);
    }

    public function testWebFetchTruncatesContentAtTheCharacterBudget(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(200, ['Content-Type' => 'text/plain'], str_repeat('0123456789', 5)),
        ], $history);
        $tool = WebFetch::make(mode: 'markdown', maxContentChars: 10, client: $client);

        $result = $this->runTool($tool, ['url' => 'https://page.test/long']);

        self::assertSame('success', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame("0123456789\n\n[content truncated]", $resultText->text);
    }

    public function testWebFetchSurfacesHttpErrorStatuses(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(503, [], 'unavailable'),
        ], $history);
        $tool = WebFetch::make(mode: 'markdown', client: $client);

        $result = $this->runTool($tool, ['url' => 'https://page.test/down']);

        self::assertSame('error', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame('Error: HTTP 503 Service Unavailable', $resultText->text);
        self::assertInstanceOf(WebFetchException::class, $result->error);
    }

    public function testWebFetchRejectsNonHttpSchemesWithoutRequesting(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([], $history);
        $tool = WebFetch::make(mode: 'markdown', client: $client);

        $result = $this->runTool($tool, ['url' => 'ftp://files.test/archive']);

        self::assertSame('error', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame(
            "Error: Fetch failed: Request URL is missing an 'http://' or 'https://' scheme.",
            $resultText->text,
        );
        self::assertCount(0, $history);
    }

    public function testWebFetchSurfacesTransportTimeouts(): void
    {
        $history = $this->newHistory();
        $mock = new MockHandler([
            new ConnectException(
                'cURL error 28: Operation timed out after 5004 milliseconds',
                new Request('GET', 'https://page.test/slow'),
            ),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $tool = WebFetch::make(mode: 'markdown', client: new Client(['handler' => $stack]));

        $result = $this->runTool($tool, ['url' => 'https://page.test/slow']);

        self::assertSame('error', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame("Error: Fetch timed out: 'https://page.test/slow'", $resultText->text);
    }

    // ---- WebFetch: agentic mode -------------------------------------------------

    public function testWebFetchAgenticModeAnswersThroughTheAnalystModel(): void
    {
        $analyst = new class ([Events::text('The answer.')]) extends Model {
            /** @var list<array{messages: list<Message>, options: StreamOptions|null}> */
            private array $callLog = [];

            /** @param list<list<ModelStreamEvent>> $scripts */
            public function __construct(private readonly array $scripts)
            {
                parent::__construct(['modelId' => 'recorded-analyst']);
            }

            /** @param list<Message> $messages */
            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                $this->callLog[] = ['messages' => $messages, 'options' => $options];
                $script = $this->scripts[count($this->callLog) - 1] ?? [];
                foreach ($script as $event) {
                    yield $event;
                }
            }

            /** @return list<array{messages: list<Message>, options: StreamOptions|null}> */
            public function calls(): array
            {
                return $this->callLog;
            }
        };
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(
                200,
                ['Content-Type' => 'text/html; charset=utf-8'],
                '<html><body><h1>Price</h1><p>The kit costs 49 dollars.</p></body></html>',
            ),
        ], $history);
        $tool = WebFetch::make(client: $client, model: $analyst);
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse(
                    'web_fetch',
                    'fetch-1',
                    '{"url":"https://shop.test/kits/1","prompt":"What is the price?"}',
                ),
                Events::text('final word'),
            ]),
            tools: [$tool],
        ));

        $result = $agent->invoke('go');

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('final word', $result->text());
        $toolResult = $agent->messages()[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertSame('fetch-1', $toolResult->toolUseId);
        self::assertSame('success', $toolResult->status);
        $resultText = $toolResult->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        // The analyst's answer is the whole result: the fetched page never leaks in.
        self::assertSame("The answer.\n", $resultText->text);
        self::assertStringNotContainsString('<h1>', $resultText->text);
        self::assertSame(1, count($history));

        $calls = $analyst->calls();
        self::assertCount(1, $calls);
        $analystMessages = $calls[0]['messages'];
        self::assertCount(1, $analystMessages);
        self::assertInstanceOf(Message::class, $analystMessages[0]);
        self::assertSame(Role::User, $analystMessages[0]->role);
        $analystInput = $analystMessages[0]->content[0];
        self::assertInstanceOf(TextBlock::class, $analystInput);
        self::assertSame(
            "URL: https://shop.test/kits/1\n\nRequest: What is the price?\n\n"
            . '--- Content ---' . "\n" . "# Price\n\nThe kit costs 49 dollars.",
            $analystInput->text,
        );
        $options = $calls[0]['options'];
        self::assertInstanceOf(StreamOptions::class, $options);
        self::assertSame(WebFetch::ANALYST_PROMPT, $options->systemPrompt);
    }

    public function testWebFetchAgenticModeFallsBackToTheHostAgentsModel(): void
    {
        $history = $this->newHistory();
        $client = $this->mockClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"price": "49"}'),
        ], $history);
        $tool = WebFetch::make(mode: 'agentic', client: $client);
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse('web_fetch', 'fetch-2', '{"url":"https://shop.test/kits/2","prompt":"What?"}'),
                Events::text('analyst answer'),
                Events::text('final'),
            ]),
            tools: [$tool],
        ));

        $result = $agent->invoke('go');

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        $toolResult = $agent->messages()[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        $resultText = $toolResult->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame("analyst answer\n", $resultText->text);
        self::assertSame('final', $result->text());
    }

    public function testWebFetchAgenticModeRequiresANonEmptyPrompt(): void
    {
        $analyst = new class ([Events::text('never')]) extends Model {
            /** @var list<array{messages: list<Message>, options: StreamOptions|null}> */
            private array $callLog = [];

            /** @param list<list<ModelStreamEvent>> $scripts */
            public function __construct(private readonly array $scripts)
            {
                parent::__construct(['modelId' => 'recorded-analyst']);
            }

            /** @param list<Message> $messages */
            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                $this->callLog[] = ['messages' => $messages, 'options' => $options];
                $script = $this->scripts[count($this->callLog) - 1] ?? [];
                foreach ($script as $event) {
                    yield $event;
                }
            }

            /** @return list<array{messages: list<Message>, options: StreamOptions|null}> */
            public function calls(): array
            {
                return $this->callLog;
            }
        };
        $history = $this->newHistory();
        $client = $this->mockClient([], $history);
        $tool = WebFetch::make(client: $client, model: $analyst);

        $result = $this->runTool($tool, ['url' => 'https://page.test/x', 'prompt' => '   ']);

        self::assertSame('error', $result->status);
        $resultText = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $resultText);
        self::assertSame(
            'Error: web_fetch: agentic mode requires a non-empty prompt.',
            $resultText->text,
        );
        self::assertCount(0, $history);
        self::assertSame([], $analyst->calls());
    }

    public function testWebFetchDefaultsAndSchemas(): void
    {
        $agentic = WebFetch::make();
        self::assertSame('web_fetch', $agentic->name());
        self::assertSame(WebFetch::DESCRIPTION_AGENTIC, $agentic->description());
        $agenticSchema = $agentic->spec()->toArray()['inputSchema'];
        self::assertSame(['url', 'prompt'], $agenticSchema['required']);

        $markdown = WebFetch::make(mode: 'markdown');
        self::assertSame(WebFetch::DESCRIPTION_MARKDOWN, $markdown->description());
        $markdownSchema = $markdown->spec()->toArray()['inputSchema'];
        self::assertSame(['url'], $markdownSchema['required']);

        self::assertSame(
            'custom description',
            WebFetch::make(description: 'custom description')->description(),
        );
    }

    public function testWebFetchFactoryRejectsNonPositiveMaxBytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_bytes must be positive, got 0');
        WebFetch::make(mode: 'markdown', maxBytes: 0);
    }

    public function testWebFetchFactoryRejectsNonPositiveMaxContentChars(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_content_chars must be positive, got 0');
        WebFetch::make(mode: 'markdown', maxContentChars: 0);
    }

    public function testWebFetchFactoryRejectsAnUnknownMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("mode must be 'markdown' or 'agentic', got 'bogus'");
        WebFetch::make(mode: 'bogus');
    }

    // ---- HtmlToMarkdown -------------------------------------------------------------

    public function testHtmlToMarkdownPortsTheUpstreamConversions(): void
    {
        self::assertSame(self::BASIC_MARKDOWN, HtmlToMarkdown::convert(self::BASIC_HTML));
    }

    public function testHtmlToMarkdownFallsBackToDegradedTextForEmptyInput(): void
    {
        self::assertSame('', HtmlToMarkdown::convert(''));
    }

    public function testHtmlToMarkdownStripsCommentsAndUnwrapsScriptLinks(): void
    {
        $html = '<body><!-- hidden --><p>visible <a href="javascript:evil()">danger</a> tail';
        self::assertSame('visible danger tail', HtmlToMarkdown::convert($html));
    }

    // ---- fixtures --------------------------------------------------------------------

    private const BASIC_HTML = "<html><head><title>Docs &amp; Guides</title></head>\n"
        . "<body><h1>Main title</h1><p>First para with <b>bold</b> and <i>italic</i>.</p>\n"
        . "<p>Second para with <code>inline_code</code> and a <a href=\"https://example.com/page\">link text</a>.</p>\n"
        . "<script>console.log('evil')</script><style>.a { color: red; }</style>\n"
        . "<ul><li>one</li><li>two with <a href=\"https://x.test/click\">click</a></li><li>three</li></ul>\n"
        . "<ol><li>first</li><li>second</li></ol>\n"
        . "<blockquote><p>Quoted text.</p></blockquote>\n"
        . "<pre><code class=\"language-python\">print('hi')</code></pre>\n"
        . "<pre>plain pre block</pre>\n"
        . "<noscript><p>noscript junk</p></noscript>\n"
        . "<form><input type=\"text\"><button>Send</button></form><nav>menu</nav><iframe></iframe>\n"
        . '<h2>Sub heading</h2><p>after</p>' . "\n"
        . '<a href="javascript:void(0)">script link</a>' . "\n"
        . '<img src="data:image/png;base64,AAAB" alt="inline blob"/>' . "\n"
        . '<img src="javascript:x" alt="bad"/>' . "\n"
        . '<img src="https://cdn.test/pic.png" alt="outside"/>' . "\n"
        . '</body></html>';

    private const BASIC_MARKDOWN = "# Docs & Guides\n\n# Main title\n\n"
        . "First para with **bold** and *italic*.\n\n"
        . "Second para with `inline_code` and a [link text](https://example.com/page).\n\n"
        . "- one\n- two with [click](https://x.test/click)\n- three\n\n"
        . "1. first\n2. second\n\n"
        . "> Quoted text.\n\n"
        . "```\nprint('hi')\n```\n\n"
        . "```\nplain pre block\n```\n\n\n\n"
        . "## Sub heading\n\nafter\n\n"
        . "script link\ninline blob\n\n"
        . '![outside](https://cdn.test/pic.png)';

    private const RELEASE_NOTES_HTML = "<html><head><title>Release notes</title></head><body>\n"
        . '<h1>Notes</h1><script>evil()</script><style>.x{}</style>' . "\n"
        . '<ul><li>alpha</li><li>beta</li></ul>' . "\n"
        . '<p>Read the <a href="https://docs.test/a">details</a>. Also <code>run()</code>.</p>' . "\n"
        . '</body></html>';

    /** @param array<string, mixed> $input */
    private function runTool(Tool $tool, array $input): ToolResultBlock
    {
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));
        $toolUse = new ToolUseBlock($tool->name(), 'direct-1', $input);
        $context = new ToolContext($toolUse, $agent, new StateStore());
        $generator = $tool->stream($context);
        foreach ($generator as $toolEvent) {
        }

        $result = $generator->getReturn();
        self::assertInstanceOf(ToolResultBlock::class, $result);

        return $result;
    }

    private function unitToolContext(?InterruptState $interruptState = null): ToolContext
    {
        return new ToolContext(
            new ToolUseBlock('sample_tool', 'ctx-tool-1', []),
            new Agent(new AgentConfig(model: new ScriptedModel([]))),
            new StateStore(),
            null,
            $interruptState,
        );
    }

    /**
     * @param list<Response> $responses
     * @param ArrayObject<int, array<array-key, mixed>> $history
     */
    private function mockClient(array $responses, ArrayObject $history): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack]);
    }

    /** Fetch the recorded request at an index, asserting the history shape.
     *
     * @param ArrayObject<int, array<array-key, mixed>> $history
     */
    private static function historyRequest(ArrayObject $history, int $index): RequestInterface
    {
        $entry = $history[$index];
        self::assertIsArray($entry);
        $request = $entry['request'] ?? null;
        self::assertInstanceOf(RequestInterface::class, $request);

        return $request;
    }

    /** @return ArrayObject<int, array<array-key, mixed>> */
    private static function newHistory(): ArrayObject
    {
        /** @var ArrayObject<int, array<array-key, mixed>> */
        return new ArrayObject();
    }
}
