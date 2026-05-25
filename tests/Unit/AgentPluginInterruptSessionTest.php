<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\StopReason;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Plugins\ModelDecorator;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Session\FileSessionManager;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\AgentSkills;
use Strands\VendedPlugins\Skill;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class AgentPluginInterruptSessionTest extends TestCase
{
    public function testAgentInitializesRuntimePluginsAndUsesDecoratedModel(): void
    {
        $plugin = new class implements Plugin, RuntimePlugin {
            public bool $initialized = false;

            public function name(): string
            {
                return "unit_plugin";
            }

            public function decorateModel(Model $model): Model
            {
                return new class ($model) extends ModelDecorator {
                    /** @param list<\Strands\Messages\Message> $messages */
                    public function stream(
                        array $messages,
                        ?StreamOptions $options = null,
                    ): iterable {
                        yield from $this->innerModel()->stream(
                            $messages,
                            $options,
                        );
                    }
                };
            }

            public function initialize(Agent $agent): void
            {
                $this->initialized = true;
                $agent
                    ->toolRegistry()
                    ->add(
                        new FunctionTool(
                            "plugin_tool",
                            "Returns plugin output.",
                            ["type" => "object"],
                            static fn(): string => "from-plugin",
                        ),
                    );
                $agent->addHook(BeforeInvocationEvent::class, static function (
                    BeforeInvocationEvent $event,
                ): void {
                    $event->agent->appState->set("plugin_initialized", true);
                });
            }
        };

        $innerModel = new ScriptedModel([
            Events::toolUse("plugin_tool", "tool-1", "{}"),
            Events::text("done"),
        ]);
        $agent = new Agent(
            new AgentConfig(model: $innerModel, plugins: [$plugin]),
        );

        $result = $agent->invoke("go");

        self::assertTrue($plugin->initialized);
        self::assertSame("done", $result->text());
        self::assertTrue($agent->appState->get("plugin_initialized"));
        self::assertNotSame($innerModel, $agent->model());
        self::assertInstanceOf(
            ToolResultBlock::class,
            $agent->messages()[2]->content[0],
        );
        self::assertSame(
            "from-plugin",
            $agent->messages()[2]->content[0]->content[0]->text,
        );
    }

    public function testAgentSkillsPluginInjectsSystemPromptAndTracksActivation(): void
    {
        $model = new class ([
            Events::toolUse("skills", "skill-1", '{"skill_name":"math"}'),
            Events::text("done"),
        ]) extends Model {
            /** @var list<list<ModelStreamEvent>> */
            private array $scripts;

            public ?StreamOptions $lastOptions = null;

            public int $calls = 0;

            /** @param list<list<ModelStreamEvent>> $scripts */
            public function __construct(array $scripts)
            {
                parent::__construct(["modelId" => "recording"]);
                $this->scripts = $scripts;
            }

            /** @param list<\Strands\Messages\Message> $messages */
            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                $this->lastOptions = $options;
                $script =
                    $this->scripts[$this->calls] ??
                    ($this->scripts[count($this->scripts) - 1] ?? []);
                $this->calls++;
                foreach ($script as $event) {
                    yield $event;
                }
            }
        };
        $plugin = new AgentSkills([
            new Skill("math", "Do arithmetic", "Always show work."),
        ]);
        $agent = new Agent(new AgentConfig(model: $model, plugins: [$plugin]));

        $result = $agent->invoke("help");

        self::assertSame("done", $result->text());
        self::assertNotNull($model->lastOptions);
        self::assertIsString($model->lastOptions?->systemPrompt);
        self::assertStringContainsString(
            "<available_skills>",
            (string) $model->lastOptions?->systemPrompt,
        );
        self::assertStringContainsString(
            "<name>math</name>",
            (string) $model->lastOptions?->systemPrompt,
        );
        self::assertSame(["math"], $plugin->activatedSkills($agent));

        $toolResult = $agent->messages()[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertInstanceOf(TextBlock::class, $toolResult->content[0]);
        self::assertStringContainsString(
            "Always show work.",
            $toolResult->content[0]->text,
        );
    }

    public function testInterruptsReturnStopReasonAndResumePendingToolCall(): void
    {
        $hookCalls = 0;
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("ping", "tool-1", "{}"),
                    Events::text("approved"),
                ]),
                tools: [
                    new FunctionTool(
                        "ping",
                        "Returns pong.",
                        ["type" => "object"],
                        static function (
                            array $_input,
                            ToolContext $context,
                        ): string {
                            self::assertSame(
                                "seed",
                                $context->invocationState->get("trace"),
                            );
                            $context->invocationState->set("approved", true);

                            return "pong";
                        },
                    ),
                ],
            ),
        );
        $agent->addHook(BeforeToolCallEvent::class, static function (
            BeforeToolCallEvent $event,
        ) use (&$hookCalls): void {
            $hookCalls++;
            $interrupts = $event->agent->interrupts();
            if ($interrupts === [] || $interrupts[0]->response === null) {
                throw new InterruptException(
                    new Interrupt("approval-1", "approval", [
                        "tool" => $event->toolUse->name,
                    ]),
                );
            }
        });

        $result = $agent->invoke(
            "go",
            new InvokeOptions(invocationState: ["trace" => "seed"]),
        );

        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertTrue($result->isInterrupted());
        self::assertTrue($agent->isInterrupted());
        self::assertCount(1, $result->interrupts);
        self::assertSame("approval-1", $result->interrupts[0]->id);
        self::assertCount(2, $agent->messages());
        self::assertSame(["trace" => "seed"], $result->invocationState);

        $resumed = $agent->resume(["approval-1" => "yes"]);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertSame("approved", $resumed->text());
        self::assertFalse($agent->isInterrupted());
        self::assertSame(2, $hookCalls);
        self::assertSame(
            ["trace" => "seed", "approved" => true],
            $resumed->invocationState,
        );
        self::assertInstanceOf(
            ToolResultBlock::class,
            $agent->messages()[2]->content[0],
        );
    }

    public function testAutoSessionLifecycleRestoresLatestConversationForNewAgentInstance(): void
    {
        $directory =
            sys_get_temp_dir() .
            "/strands-sdk-auto-" .
            bin2hex(random_bytes(4));
        $sessionManager = new FileSessionManager($directory);
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("hello")]),
                sessionManager: $sessionManager,
                id: "auto-session-agent",
            ),
        );

        $agent->invoke("hi");

        $restored = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("ignored")]),
                sessionManager: $sessionManager,
                id: "auto-session-agent",
            ),
        );

        self::assertCount(2, $restored->messages());
        self::assertSame("hi", $restored->messages()[0]->text());
        self::assertSame("hello", $restored->messages()[1]->text());
        self::assertSame([], $restored->listSnapshots());
    }
}
