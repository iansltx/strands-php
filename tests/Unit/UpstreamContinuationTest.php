<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\Continuation;
use Strands\Agent\ContinuationInput;
use Strands\Exceptions\ConfigurationException;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class UpstreamContinuationTest extends TestCase
{
    public function testFollowUpsMergeWithResumeAndAbandonIncompleteInput(): void
    {
        $model = new ScriptedModel([Events::text('initial'), Events::text('final')]);
        $agent = new Agent(new AgentConfig($model));
        $appended = [];
        $abandoned = [];
        $resumed = false;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (
            &$appended,
            &$abandoned,
            &$resumed,
        ): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if ($resumed || $event->result?->stopReason !== StopReason::EndTurn) {
                return;
            }
            $resumed = true;
            foreach (['first', 'second'] as $text) {
                $event->addContinuation(new ContinuationInput(
                    $text,
                    onAppended: static function () use (&$appended, $text): void {
                        $appended[] = $text;
                        throw new \RuntimeException('append callback failed');
                    },
                ));
            }
            $event->addContinuation(new ContinuationInput(
                [Message::assistant('invalid')],
                onAbandoned: static function (\Throwable $error) use (&$abandoned): void {
                    $abandoned[] = $error->getMessage();
                    throw new \RuntimeException('abandon callback failed');
                },
            ));
            $event->resume = 'public';
        });

        $result = $agent->invoke('start');

        self::assertSame('final', $result->text());
        self::assertSame(['first', 'second'], $appended);
        self::assertSame(
            ['Continuation input must contain a complete message sequence'],
            $abandoned,
        );
        self::assertSame(
            ['start', 'initial', 'firstsecondpublic', 'final'],
            array_map(static fn (Message $message): string => $message->text(), $agent->messages()),
        );
        self::assertSame(2, $model->calls);
    }

    public function testDeferredInputSurvivesARejectedResume(): void
    {
        $model = new ScriptedModel([
            Events::toolUse('lookup', 'tool-1', '{}'),
            Events::text('resumed'),
            Events::text('continued'),
        ]);
        $agent = new Agent(new AgentConfig($model));
        $appended = 0;
        $abandoned = 0;
        $added = false;
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeToolCallEvent::class, $event);
            if ($event->agent->interrupts() === []) {
                throw new InterruptException(new Interrupt('confirm', 'approval'));
            }
        });
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (
            &$added,
            &$appended,
            &$abandoned,
        ): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if ($added) {
                return;
            }
            $added = true;
            $event->addContinuation(new ContinuationInput(
                'pending',
                onAppended: static function () use (&$appended): void {
                    $appended++;
                },
                onAbandoned: static function () use (&$abandoned): void {
                    $abandoned++;
                },
            ));
        });

        $interrupted = $agent->invoke('start');
        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertSame(0, $appended);
        self::assertSame(0, $abandoned);

        try {
            $agent->invoke('invalid resume');
            self::fail('A waiting agent should reject a fresh invoke.');
        } catch (ConfigurationException) {
            self::assertSame(0, $appended);
            self::assertSame(0, $abandoned);
        }

        $continued = $agent->resume(['confirm' => true]);

        self::assertSame('continued', $continued->text());
        self::assertSame(1, $appended);
        self::assertSame(0, $abandoned);
        self::assertSame(3, $model->calls);
        self::assertSame(
            'pending',
            $agent->messages()[count($agent->messages()) - 2]->text(),
        );
    }

    public function testCheckpointStopAbandonsContinuationInput(): void
    {
        $runs = 0;
        $model = new ScriptedModel([
            Events::toolUse('lookup', 'tool-1', '{}'),
            Events::text('unreachable'),
        ]);
        $agent = new Agent(new AgentConfig($model, checkpointing: true));
        $abandoned = [];
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$abandoned): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if ($event->result?->stopReason !== StopReason::Checkpoint) {
                return;
            }
            $event->addContinuation(new ContinuationInput(
                'pending',
                onAbandoned: static function (\Throwable $error) use (&$abandoned): void {
                    $abandoned[] = $error->getMessage();
                },
            ));
        });

        $result = $agent->invoke('start');

        self::assertSame(StopReason::Checkpoint, $result->stopReason);
        self::assertSame(['Continuation abandoned after checkpoint'], $abandoned);
        self::assertSame(1, $model->calls);
        self::assertSame(0, $runs);
        self::assertSame(
            ['start', ''],
            array_map(static fn (Message $message): string => $message->text(), $agent->messages()),
        );
    }

    public function testBeforeModelCallAppendsGuidanceAndACompleteToolExchange(): void
    {
        $model = new ScriptedModel([Events::text('final')]);
        $agent = new Agent(new AgentConfig($model));
        $appended = 0;
        $agent->addHook(BeforeModelCallEvent::class, static function (object $event) use (&$appended, $agent): void {
            self::assertInstanceOf(BeforeModelCallEvent::class, $event);
            $event->addContinuation(new ContinuationInput('guidance'));
            $event->addContinuation(new ContinuationInput(
                [
                    new Message(Role::Assistant, [
                        new ToolUseBlock('background_result', 'delivery-1', []),
                    ]),
                    new Message(Role::User, [
                        new ToolResultBlock('delivery-1', 'success', [new TextBlock('complete')]),
                    ]),
                ],
                onAppended: static function () use (&$appended, $agent): void {
                    $appended++;
                    self::assertCount(3, $agent->messages());
                },
            ));
        });

        $result = $agent->invoke('start');

        self::assertSame('final', $result->text());
        self::assertSame(1, $appended);
        self::assertSame(1, $model->calls);
        self::assertSame('startguidance', $agent->messages()[0]->text());
        self::assertNotNull($agent->messages()[0]->trackingId);
        self::assertSame('complete', $agent->messages()[2]->content[0]->toArray()['toolResult']['content'][0]['text']);
        self::assertSame('final', $agent->messages()[3]->text());
    }

    public function testClosingTheStreamAbandonsUnappendedInput(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('initial'), Events::text('unreachable')])));
        $abandoned = 0;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$abandoned): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            $event->addContinuation(new ContinuationInput(
                'pending',
                onAbandoned: static function () use (&$abandoned): void {
                    $abandoned++;
                },
            ));
        });

        $stream = $agent->stream('start');
        foreach ($stream as $_) {
            break;
        }
        unset($stream);

        self::assertSame(1, $abandoned);
        self::assertSame(['start'], array_map(
            static fn (Message $message): string => $message->text(),
            $agent->messages(),
        ));
    }

    public function testCompleteMessageSequences(): void
    {
        $user = Message::user('done');
        $toolUse = new Message(Role::Assistant, [new ToolUseBlock('tool', 'tool-1', [])]);
        $toolResult = new Message(Role::User, [
            new ToolResultBlock('tool-1', 'success', [new TextBlock('done')]),
        ]);

        self::assertTrue(Continuation::isComplete([$user]));
        self::assertTrue(Continuation::isComplete([$toolUse, $toolResult, $user]));
        self::assertFalse(Continuation::isComplete([$toolUse, Message::assistant('invalid'), $user]));
        self::assertFalse(Continuation::isComplete([new Message(Role::User, [new ToolUseBlock('tool', 'tool-1', [])])]));
        self::assertFalse(Continuation::isComplete([$toolResult]));
        self::assertFalse(Continuation::isComplete([$toolUse, $user]));
    }
}
