<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Memory\AddMessagesContext;
use Strands\Memory\Extraction\ExtractionBinding;
use Strands\Memory\Extraction\ExtractionConfig;
use Strands\Memory\Extraction\ExtractionCoordinator;
use Strands\Memory\Extraction\ExtractionResolver;
use Strands\Memory\Extraction\ExtractionResult;
use Strands\Memory\Extraction\IntervalTrigger;
use Strands\Memory\Extraction\InvocationTrigger;
use Strands\Memory\Extraction\MemoryContentBlockType;
use Strands\Memory\Extraction\MemoryMessageFilter;
use Strands\Memory\Extraction\ModelExtractor;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemoryStore;
use Strands\Memory\MemoryStoreConfig;
use Strands\Messages\Message;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\StrandsTelemetry;
use Strands\Telemetry\Telemetry;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ExtractionSinkStore;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tests\Fixtures\UpstreamAddMessagesStore;
use Strands\Tests\Fixtures\UpstreamAddStore;
use Strands\Tests\Fixtures\UpstreamBothSinksStore;
use Strands\Tests\Fixtures\UpstreamExtractionRecordingModel;
use Strands\Tests\Fixtures\UpstreamExtractionStub;
use Strands\Tests\Fixtures\UpstreamNoopExtractionTrigger;

/**
 * Behavior parity tests for the extraction coordinator, triggers, resolver, and
 * MemoryManager extraction integration, ported from the upstream
 * ``tests/strands/memory/test_extraction.py`` plus the extraction-related cases
 * of ``test_memory_manager.py`` / ``test_resolve_extraction_config.py``.
 */
final class UpstreamMemoryExtractionTest extends TestCase
{
    // ------------------------------------------------------------------ //
    // No-extractor passthrough
    // ------------------------------------------------------------------ //

    public function testNoExtractorPassthroughHandsRawBatchToAddMessages(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('I prefer dark mode'));
        $coordinator->record($this->assistantMsg('Noted'));
        $this->drive($coordinator, $store);

        self::assertSame(1, $store->addMessagesCalls);
        self::assertSame(2, count($store->messageBatches[0]));
        self::assertSame('user', $store->messageBatches[0][0]->role->value);
        self::assertSame('assistant', $store->messageBatches[0][1]->role->value);
    }

    // ------------------------------------------------------------------ //
    // Extractor route
    // ------------------------------------------------------------------ //

    public function testExtractorRouteCallsExtractorAndWritesEachEntryViaAdd(): void
    {
        $extractor = new UpstreamExtractionStub([
            new ExtractionResult('fact one'),
            new ExtractionResult('fact two', ['k' => 'v']),
        ]);
        $store = $this->bothSinks('s', new ExtractionConfig(
            trigger: new UpstreamNoopExtractionTrigger(),
            extractor: $extractor,
        ));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('something happened'));
        $this->drive($coordinator, $store);

        self::assertSame(1, $extractor->extractCalls);
        self::assertSame(2, $store->addCalls);
        self::assertSame('fact one', $store->writes[0]);
        self::assertSame('fact two', $store->writes[1]);
        self::assertEquals(['k' => 'v'], $store->addMetadata[1]);
        // The extractor route never uses the batch sink.
        self::assertSame(0, $store->addMessagesCalls);
    }

    public function testExtractorRoutePassesDefaultModelInContext(): void
    {
        $extractor = new UpstreamExtractionStub([]);
        $store = $this->bothSinks('s', new ExtractionConfig(
            trigger: new UpstreamNoopExtractionTrigger(),
            extractor: $extractor,
        ));
        $defaultModel = new UpstreamExtractionRecordingModel([]);
        $coordinator = new ExtractionCoordinator([$this->binding($store, $defaultModel)], $defaultModel);

        $coordinator->record($this->userMsg('hi'));
        $this->drive($coordinator, $store);

        self::assertSame(1, $extractor->extractCalls);
        self::assertSame($defaultModel, $extractor->contexts[0]?->defaultModel);
    }

    public function testExtractorRouteRollsBackAndRetriesBatchOnEntryFailure(): void
    {
        $extractor = new UpstreamExtractionStub([
            new ExtractionResult('a'),
            new ExtractionResult('b'),
        ]);
        $store = $this->addOnly('s', new ExtractionConfig(
            trigger: new UpstreamNoopExtractionTrigger(),
            extractor: $extractor,
        ));
        // First batch: second entry write fails -> whole batch rolled back.
        $store->addOutcomes = [null, new \RuntimeException('write failed')];
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('x'));
        $this->drive($coordinator, $store); // fails, mark rolled back
        $this->drive($coordinator, $store); // retries the same batch

        // 2 writes on the first attempt + 2 on the retry.
        self::assertSame(4, $store->addCalls);
        self::assertSame(2, $extractor->extractCalls);
    }

    // ------------------------------------------------------------------ //
    // Message filter
    // ------------------------------------------------------------------ //

    public function testFilterDropsToolBlocksByDefaultAndEmpties(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('keep me'));
        $coordinator->record($this->toolUseMsg()); // tool-only message -> emptied -> dropped
        $this->drive($coordinator, $store);

        self::assertSame(1, $store->addMessagesCalls);
        $batch = $store->messageBatches[0];
        self::assertSame(1, count($batch));
        self::assertSame('user', $batch[0]->role->value);
    }

    public function testFilterHonorsACustomFilter(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(
            trigger: new UpstreamNoopExtractionTrigger(),
            filter: new MemoryMessageFilter([MemoryContentBlockType::Text]),
        ));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('this is text and should be excluded'));
        $this->drive($coordinator, $store);

        // The only message was text, excluded -> emptied -> nothing to write.
        self::assertSame(0, $store->addMessagesCalls);
    }

    // ------------------------------------------------------------------ //
    // High-water-mark dedup
    // ------------------------------------------------------------------ //

    public function testHwmProcessesOnlyMessagesAddedSinceTheLastSave(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('turn one'));
        $this->drive($coordinator, $store);
        $coordinator->record($this->userMsg('turn two'));
        $this->drive($coordinator, $store);

        self::assertSame(2, $store->addMessagesCalls);
        self::assertSame(1, count($store->messageBatches[0]));
        $second = $store->messageBatches[1];
        self::assertSame(1, count($second));
        self::assertSame('turn two', $second[0]->text());
    }

    public function testHwmDoesNothingWhenNoNewMessagesSinceTheMark(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('only turn'));
        $this->drive($coordinator, $store);
        $this->drive($coordinator, $store); // no new messages

        self::assertSame(1, $store->addMessagesCalls);
    }

    public function testHwmRetriesTheSameMessagesOnTheNextSaveIfAWriteFails(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('backend down')];
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('important'));
        $this->drive($coordinator, $store); // fails, mark rolled back
        $this->drive($coordinator, $store); // retries

        self::assertSame(2, $store->addMessagesCalls);
        self::assertSame(1, count($store->messageBatches[1]));
    }

    // ------------------------------------------------------------------ //
    // Backing off and recovering from a failing store
    // ------------------------------------------------------------------ //

    public function testBacksOffToPeriodicProbesAfterThresholdFailures(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('backend down')];
        $coordinator = $this->coordinator($store);

        // Each call buffers a message and requests a save; every save fails. Run
        // enough backed-off requests for exactly two probe intervals.
        $probes = 2;
        $requests = ExtractionCoordinator::SAVE_FAILURES_BEFORE_BACKOFF
            + ExtractionCoordinator::BACKOFF_PROBE_INTERVAL * $probes;
        for ($index = 0; $index < $requests; $index++) {
            $coordinator->record($this->userMsg("m{$index}"));
            $this->drive($coordinator, $store);
        }

        // Attempts every request until backoff, then only every probe interval.
        self::assertSame(
            ExtractionCoordinator::SAVE_FAILURES_BEFORE_BACKOFF + $probes,
            $store->addMessagesCalls,
        );
    }

    public function testRecoversAndSavesTheBufferedBacklogWhenTheStoreComesBack(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('down')];
        $coordinator = $this->coordinator($store);

        // Drive the store into backoff.
        for ($index = 0; $index < ExtractionCoordinator::SAVE_FAILURES_BEFORE_BACKOFF; $index++) {
            $coordinator->record($this->userMsg("down{$index}"));
            $this->drive($coordinator, $store);
        }

        // Store recovers; run probe-interval requests so a probe lands and succeeds.
        $store->messageBatches = [];
        $store->addMessagesOutcomes = [];
        for ($index = 0; $index < ExtractionCoordinator::BACKOFF_PROBE_INTERVAL; $index++) {
            $coordinator->record($this->userMsg("up{$index}"));
            $this->drive($coordinator, $store);
        }

        // The recovering probe saved, and its batch includes the outage backlog.
        self::assertGreaterThan(0, $store->addMessagesCalls);
        $texts = $this->savedTexts($store);
        self::assertContains('down0', $texts);
        self::assertContains('up0', $texts);
    }

    public function testAHealthyStoreKeepsSavingEveryRequestWhileASiblingIsBackedOff(): void
    {
        $bad = $this->passthrough('bad', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $bad->addMessagesOutcomes = [new \RuntimeException('down')];
        $good = $this->passthrough('good', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($bad, $good);

        $probes = 2;
        $requests = ExtractionCoordinator::SAVE_FAILURES_BEFORE_BACKOFF
            + ExtractionCoordinator::BACKOFF_PROBE_INTERVAL * $probes;
        for ($index = 0; $index < $requests; $index++) {
            $coordinator->record($this->userMsg("m{$index}"));
            $this->drive($coordinator, $bad);
            $this->drive($coordinator, $good);
        }

        // Good store saves every request; bad store stops at backoff + its probes.
        self::assertSame($requests, $good->addMessagesCalls);
        self::assertSame(
            ExtractionCoordinator::SAVE_FAILURES_BEFORE_BACKOFF + $probes,
            $bad->addMessagesCalls,
        );
    }

    public function testFlushResolvesEvenWhenAStoreIsFailing(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('down')];
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('x'));
        $this->drive($coordinator, $store); // fails (swallowed)
        self::assertSame(1, $store->addMessagesCalls);

        $coordinator->flush(); // must not throw; retries the failed batch
        self::assertSame(2, $store->addMessagesCalls);
    }

    public function testFlushBypassesBackoffAndWritesTheBacklogOfARecoveredStore(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('down')];
        $coordinator = $this->coordinator($store);

        // Drive the store into backoff.
        for ($index = 0; $index < ExtractionCoordinator::SAVE_FAILURES_BEFORE_BACKOFF; $index++) {
            $coordinator->record($this->userMsg("down{$index}"));
            $this->drive($coordinator, $store);
        }

        // Store recovers and a final message arrives, but no probe has landed yet.
        $store->messageBatches = [];
        $store->addMessagesCalls = 0;
        $store->addMessagesOutcomes = [];
        $coordinator->record($this->userMsg('final'));

        // A single flush must write the backlog despite backoff (not be probe-gated).
        $coordinator->flush();

        self::assertSame(1, $store->addMessagesCalls);
        $texts = $this->savedTexts($store);
        self::assertContains('final', $texts);
        self::assertContains('down0', $texts);
    }

    public function testAFullyFilteredEmptyTurnDoesNotResetTheFailureStreak(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('down')];
        $coordinator = $this->coordinator($store);

        // One short of backoff.
        for ($index = 0; $index < ExtractionCoordinator::SAVE_FAILURES_BEFORE_BACKOFF - 1; $index++) {
            $coordinator->record($this->userMsg("m{$index}"));
            $this->drive($coordinator, $store);
        }

        // An all-tool-blocks turn: its own content filters away.
        $coordinator->record($this->toolUseMsg());
        $this->drive($coordinator, $store);

        // The next real failure tips into backoff (it would not if the streak reset).
        $coordinator->record($this->userMsg('nth'));
        $this->drive($coordinator, $store);

        // Backed off: the next request is probe-gated, so the backend isn't called.
        $store->messageBatches = [];
        $store->addMessagesCalls = 0;
        $coordinator->record($this->userMsg('after'));
        $this->drive($coordinator, $store);
        self::assertSame(0, $store->addMessagesCalls);
    }

    // ------------------------------------------------------------------ //
    // Flush semantics
    // ------------------------------------------------------------------ //

    public function testFlushForceExtractsABufferedTailWhoseTriggerNeverFired(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        // Buffer messages but never call process (the trigger never fired).
        $coordinator->record($this->userMsg('a'));
        $coordinator->record($this->userMsg('b'));
        self::assertSame(0, $store->addMessagesCalls);

        $coordinator->flush();

        self::assertSame(1, $store->addMessagesCalls);
        self::assertSame(2, count($store->messageBatches[0]));
    }

    public function testFlushDoesNotReExtractMessagesAlreadyProcessed(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('a'));
        $this->drive($coordinator, $store); // already extracted
        self::assertSame(1, $store->addMessagesCalls);

        $coordinator->flush(); // nothing fresh -> no-op
        self::assertSame(1, $store->addMessagesCalls);
    }

    public function testFlushIsANoOpWhenNothingIsBuffered(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        $coordinator->flush();

        self::assertSame(0, $store->addMessagesCalls);
    }

    // ------------------------------------------------------------------ //
    // addMessages context (per-message seqs)
    // ------------------------------------------------------------------ //

    public function testAddMessagesPassesSequenceNumbersAlignedWithTheFilteredBatch(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('first'));
        $coordinator->record($this->userMsg('second'));
        $this->drive($coordinator, $store);

        self::assertSame(1, $store->addMessagesCalls);
        $batch = $store->messageBatches[0];
        $context = $store->addMessagesContexts[0];
        // Assert the whole context so an unexpected field added to the envelope later is caught.
        self::assertEquals(new AddMessagesContext([0, 1]), $context);
        self::assertNotNull($context);
        self::assertCount(count($batch), $context->sequenceNumbers ?? []);
    }

    public function testAddMessagesKeepsAMessageSeqWhenAnEarlierMessageIsFilteredToEmpty(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $coordinator = $this->coordinator($store);

        // seq 0 (kept), seq 1 (tool-only, filtered to empty and dropped), seq 2 (kept).
        $coordinator->record($this->userMsg('a'));
        $coordinator->record($this->toolUseMsg());
        $coordinator->record($this->userMsg('b'));
        $this->drive($coordinator, $store);

        $batch = $store->messageBatches[0];
        $context = $store->addMessagesContexts[0];
        self::assertSame(2, count($batch));
        // The dropped message leaves a gap: 1 is missing, survivors keep their own seqs.
        self::assertEquals(new AddMessagesContext([0, 2]), $context);
    }

    public function testAddMessagesReFiresTheSameSeqsForABatchWhoseSaveFailed(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('backend down')];
        $coordinator = $this->coordinator($store);

        $coordinator->record($this->userMsg('first'));
        $coordinator->record($this->userMsg('second'));
        $this->drive($coordinator, $store); // fails, mark rolled back
        $this->drive($coordinator, $store); // retries the same batch

        self::assertSame(2, $store->addMessagesCalls);
        $first = $store->addMessagesContexts[0] ?? null;
        $retry = $store->addMessagesContexts[1] ?? null;
        self::assertNotNull($first);
        self::assertNotNull($retry);
        self::assertSame([0, 1], $first->sequenceNumbers);
        self::assertSame($first->sequenceNumbers, $retry->sequenceNumbers);
    }

    // ------------------------------------------------------------------ //
    // Extraction config resolution
    // ------------------------------------------------------------------ //

    public function testResolveReturnsNullWhenExtractionIsOff(): void
    {
        $store = $this->addOnly('s');
        self::assertNull(ExtractionResolver::resolve(null, $store));
        self::assertNull(ExtractionResolver::resolve(false, $store));
    }

    public function testResolveTrueIsAFullyDefaultedConfig(): void
    {
        $resolved = ExtractionResolver::resolve(true, $this->addOnly('s'));

        self::assertNotNull($resolved);
        self::assertCount(1, $resolved->triggers);
        self::assertInstanceOf(IntervalTrigger::class, $resolved->triggers[0]);
        self::assertSame(ExtractionResolver::DEFAULT_TRIGGER_TURNS, $resolved->triggers[0]->turns);
        self::assertSame(5, ExtractionResolver::DEFAULT_TRIGGER_TURNS);
    }

    public function testResolveWrapsASingleTriggerIntoAList(): void
    {
        $trigger = new InvocationTrigger();
        $resolved = ExtractionResolver::resolve(
            new ExtractionConfig(trigger: $trigger),
            $this->passthrough('s'),
        );

        self::assertNotNull($resolved);
        self::assertSame([$trigger], $resolved->triggers);
    }

    public function testResolvePassesAnExplicitTriggerListThroughUnchanged(): void
    {
        $triggers = [new InvocationTrigger(), new IntervalTrigger(2)];
        $resolved = ExtractionResolver::resolve(
            new ExtractionConfig(trigger: $triggers),
            $this->passthrough('s'),
        );

        self::assertNotNull($resolved);
        self::assertSame($triggers, $resolved->triggers);
    }

    public function testResolveLeavesAnExplicitEmptyTriggerListEmpty(): void
    {
        $resolved = ExtractionResolver::resolve(
            new ExtractionConfig(trigger: []),
            $this->passthrough('s'),
        );

        self::assertNotNull($resolved);
        self::assertSame([], $resolved->triggers);
    }

    public function testResolveDefaultsAnAddOnlyStoreToAModelExtractor(): void
    {
        $resolved = ExtractionResolver::resolve(true, $this->addOnly('s'));

        self::assertNotNull($resolved);
        self::assertInstanceOf(ModelExtractor::class, $resolved->extractor);
    }

    public function testResolveDefaultsAnAddMessagesOnlyStoreToThePassthrough(): void
    {
        $resolved = ExtractionResolver::resolve(true, $this->passthrough('s'));

        self::assertNotNull($resolved);
        self::assertNull($resolved->extractor);
    }

    public function testResolveDefaultsABothSinksStoreToThePassthrough(): void
    {
        $resolved = ExtractionResolver::resolve(true, $this->bothSinks('s'));

        self::assertNotNull($resolved);
        self::assertNull($resolved->extractor);
    }

    public function testResolveKeepsAnExplicitExtractorEvenOnAnAddMessagesStore(): void
    {
        $extractor = new UpstreamExtractionStub([]);
        $resolved = ExtractionResolver::resolve(
            new ExtractionConfig(extractor: $extractor),
            $this->bothSinks('s'),
        );

        self::assertNotNull($resolved);
        self::assertSame($extractor, $resolved->extractor);
    }

    public function testResolveDefaultsToTheDefaultMemoryMessageFilter(): void
    {
        $resolved = ExtractionResolver::resolve(true, $this->addOnly('s'));

        self::assertNotNull($resolved);
        self::assertEquals(MemoryMessageFilter::default(), $resolved->filter);
    }

    public function testResolvePassesAnExplicitFilterThrough(): void
    {
        $filter = new MemoryMessageFilter([]);
        $resolved = ExtractionResolver::resolve(
            new ExtractionConfig(filter: $filter),
            $this->addOnly('s'),
        );

        self::assertNotNull($resolved);
        self::assertSame($filter, $resolved->filter);
    }

    // ------------------------------------------------------------------ //
    // MemoryManager construction validation
    // ------------------------------------------------------------------ //

    public function testManagerRejectsAnExtractionStoreThatIsNotWritable(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new InvocationTrigger()), false);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('has extraction config but is not writable');
        new MemoryManager([$store]);
    }

    public function testManagerRejectsExtractionConfigWithNoTriggers(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: []));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('has extraction config but no triggers');
        new MemoryManager([$store]);
    }

    public function testManagerRejectsAnExtractorOnAStoreWithoutAnAddSink(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(
            trigger: new InvocationTrigger(),
            extractor: new UpstreamExtractionStub([]),
        ));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('extractor but no add method');
        new MemoryManager([$store]);
    }

    public function testManagerDefaultsAnAddOnlyStoreToAModelExtractor(): void
    {
        $store = $this->addOnly('s', new ExtractionConfig());
        $model = new ScriptedModel([Events::text('done'), Events::text('[{"content": "fact one"}]')]);
        $manager = new MemoryManager([$store], injection: false);
        $agent = new Agent(new AgentConfig($model, memoryManager: $manager));

        $agent->invoke('hi');

        // The default ModelExtractor calls the agent's model and writes via add.
        self::assertSame(['fact one'], $store->writes);
    }

    public function testManagerPassesTheAgentModelAsTheDefaultModelToTheExtractor(): void
    {
        $extractor = new UpstreamExtractionStub([
            new ExtractionResult('fact one'),
            new ExtractionResult('fact two'),
        ]);
        $store = $this->addOnly('s', new ExtractionConfig(trigger: new InvocationTrigger(), extractor: $extractor));
        $model = new ScriptedModel([Events::text('done')]);
        $manager = new MemoryManager([$store], injection: false);
        $agent = new Agent(new AgentConfig($model, memoryManager: $manager));

        $agent->invoke('hi');

        self::assertSame(1, $extractor->extractCalls);
        self::assertSame(2, $store->addCalls);
        self::assertSame($model, $extractor->contexts[0]?->defaultModel);
    }

    public function testManagerAcceptsExtractionTrueOnAnAddMessagesOnlyStore(): void
    {
        $store = $this->passthrough('s', true);

        new MemoryManager([$store], injection: false);

        // Construction wired extraction without writing anything.
        self::assertSame(0, $store->addMessagesCalls);
    }

    public function testManagerAcceptsExtractionTrueOnAnAddOnlyStore(): void
    {
        $store = $this->addOnly('s', true);

        new MemoryManager([$store], injection: false);

        self::assertSame(0, $store->addCalls);
    }

    public function testManagerAcceptsExtractionConfigWithOmittedTrigger(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig());

        new MemoryManager([$store], injection: false);

        self::assertSame(0, $store->addMessagesCalls);
    }

    // ------------------------------------------------------------------ //
    // MemoryManager invocation wiring (triggers + flush lifecycle)
    // ------------------------------------------------------------------ //

    public function testInvocationTriggerFiresAfterTheInvocationAndFlushAddsNothing(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new InvocationTrigger()));
        $manager = new MemoryManager([$store], injection: false);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('Noted')]),
            memoryManager: $manager,
        ));

        $agent->invoke('I prefer dark mode');

        self::assertSame(1, $store->addMessagesCalls);
        $batch = $store->messageBatches[0];
        self::assertSame(2, count($batch));
        self::assertSame('user', $batch[0]->role->value);
        self::assertSame('assistant', $batch[1]->role->value);

        $manager->flush(); // nothing fresh -> no-op
        self::assertSame(1, $store->addMessagesCalls);
    }

    public function testDefaultIntervalOfFiveOnlyFiresOnTheFifthInvocation(): void
    {
        $store = $this->passthrough('s', true);
        $manager = new MemoryManager([$store], injection: false);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            plugins: [$manager],
        ));

        $agent->invoke('turn one');
        $agent->invoke('turn two');
        $agent->invoke('turn three');
        $agent->invoke('turn four');
        self::assertSame(0, $store->addMessagesCalls);

        $agent->invoke('turn five'); // fifth invocation fires
        $manager->flush();
        self::assertSame(1, $store->addMessagesCalls);
        self::assertCount(10, $store->messageBatches[0]); // two messages per invocation
    }

    public function testMultipleTriggersComposeAndFireOnAny(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: [
            new IntervalTrigger(2),
            new InvocationTrigger(),
        ]));
        $manager = new MemoryManager([$store], injection: false);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            plugins: [$manager],
        ));

        $agent->invoke('turn one');

        // The invocation trigger fired on turn 1 even though the interval would not have.
        self::assertSame(1, $store->addMessagesCalls);
    }

    public function testFlushForcesExtractionOfABufferedTailWhoseTriggerNeverFired(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new IntervalTrigger(5)));
        $manager = new MemoryManager([$store], injection: false);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            plugins: [$manager],
        ));

        $agent->invoke('a');
        $agent->invoke('b');
        self::assertSame(0, $store->addMessagesCalls);

        $manager->flush();

        self::assertSame(1, $store->addMessagesCalls);
        self::assertCount(4, $store->messageBatches[0]); // a, ok, b, ok
        self::assertSame('a', $store->messageBatches[0][0]->text());
        self::assertSame('b', $store->messageBatches[0][2]->text());
    }

    public function testExtractionFailuresNeverBreakTheInvocation(): void
    {
        $store = $this->passthrough('s', new ExtractionConfig(trigger: new InvocationTrigger()));
        $store->addMessagesOutcomes = [new \RuntimeException('backend down')];
        $manager = new MemoryManager([$store], injection: false);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('done')]),
            memoryManager: $manager,
        ));

        $agent->invoke('hello'); // extraction fails in the hook; swallowed

        // The trigger save plus the manager flush's retry.
        self::assertSame(2, $store->addMessagesCalls);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExtractedEntryWriteFailuresSurfaceAsAnAggregateSpanException(): void
    {
        $tracer = new InMemoryTracer();
        StrandsTelemetry::setTelemetry(Telemetry::create(tracer: $tracer));
        try {
            $extractor = new UpstreamExtractionStub([
                new ExtractionResult('a'),
                new ExtractionResult('b'),
            ]);
            $store = $this->addOnly('s', new ExtractionConfig(
                trigger: new UpstreamNoopExtractionTrigger(),
                extractor: $extractor,
            ));
            $store->addOutcomes = [null, new \RuntimeException('entry write failed')];
            $coordinator = $this->coordinator($store);

            $coordinator->record($this->userMsg('x'));
            $this->drive($coordinator, $store); // swallowed

            $spans = $tracer->spans();
            self::assertCount(1, $spans);
            self::assertSame('memory.extract', $spans[0]->name);
            self::assertCount(1, $spans[0]->exceptions);
            self::assertSame(
                'failed to write 1 of 2 extracted entries',
                $spans[0]->exceptions[0]->message,
            );
        } finally {
            StrandsTelemetry::setTelemetry(Telemetry::create());
        }
    }

    // ------------------------------------------------------------------ //
    // Telemetry
    // ------------------------------------------------------------------ //

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExtractionWrapsTheSaveInAMemoryExtractSpan(): void
    {
        $tracer = new InMemoryTracer();
        StrandsTelemetry::setTelemetry(Telemetry::create(tracer: $tracer));
        try {
            $store = $this->passthrough('s', new ExtractionConfig(trigger: new UpstreamNoopExtractionTrigger()));
            $coordinator = $this->coordinator($store);

            $coordinator->record($this->userMsg('a'));
            $coordinator->record($this->toolUseMsg());
            $this->drive($coordinator, $store);

            $spans = $tracer->spans();
            self::assertCount(1, $spans);
            self::assertSame('memory.extract', $spans[0]->name);
            self::assertSame('s', $spans[0]->attributes['memory.store.name']);
            self::assertSame(1, $spans[0]->attributes['memory.message.count']);
            self::assertSame(1, $spans[0]->attributes['memory.message.filtered_count']);
            self::assertArrayNotHasKey('memory.extractor', $spans[0]->attributes);
        } finally {
            StrandsTelemetry::setTelemetry(Telemetry::create());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testModelExtractorSpansCarryModelAndPromptAttributes(): void
    {
        $tracer = new InMemoryTracer();
        StrandsTelemetry::setTelemetry(Telemetry::create(tracer: $tracer));
        try {
            $model = new UpstreamExtractionRecordingModel(['[{"content": "fact"}]']);
            $extractor = new ModelExtractor($model);

            $entries = $extractor->extract([$this->userMsg('x')]);

            self::assertEquals([new ExtractionResult('fact')], $entries);
            $spans = $tracer->spans();
            self::assertCount(1, $spans);
            self::assertSame('model.stream', $spans[0]->name);
            self::assertSame('extraction-fake', $spans[0]->attributes['gen_ai.request.model']);
            self::assertSame(ModelExtractor::DEFAULT_SYSTEM_PROMPT, $spans[0]->attributes['gen_ai.system_instructions']);
            self::assertSame([], $spans[0]->exceptions);
        } finally {
            StrandsTelemetry::setTelemetry(Telemetry::create());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testModelExtractorEndsTheSpanWithErrorOnModelFailure(): void
    {
        $tracer = new InMemoryTracer();
        StrandsTelemetry::setTelemetry(Telemetry::create(tracer: $tracer));
        try {
            $model = new UpstreamExtractionRecordingModel([]);
            $model->failNext = true;
            $extractor = new ModelExtractor($model);

            try {
                $extractor->extract([$this->userMsg('x')]);
                self::fail('The model failure should have propagated.');
            } catch (\RuntimeException $error) {
                self::assertSame('model down', $error->getMessage());
            }

            $spans = $tracer->spans();
            self::assertCount(1, $spans);
            self::assertSame('model.stream', $spans[0]->name);
            self::assertCount(1, $spans[0]->exceptions);
        } finally {
            StrandsTelemetry::setTelemetry(Telemetry::create());
        }
    }

    // ------------------------------------------------------------------ //
    // Helpers
    // ------------------------------------------------------------------ //

    private function userMsg(string $text): Message
    {
        return Message::user($text);
    }

    private function assistantMsg(string $text): Message
    {
        return Message::assistant($text);
    }

    private function toolUseMsg(): Message
    {
        return Message::assistant([new ToolUseBlock('t', '1', [])]);
    }

    private function storeConfig(
        string $name = 's',
        ExtractionConfig|bool|null $extraction = null,
        bool $writable = true,
    ): MemoryStoreConfig {
        return new MemoryStoreConfig($name, writable: $writable, extraction: $extraction);
    }

    private function passthrough(
        string $name = 's',
        ExtractionConfig|bool|null $extraction = null,
        bool $writable = true,
    ): UpstreamAddMessagesStore {
        return new UpstreamAddMessagesStore($this->storeConfig($name, $extraction, $writable));
    }

    private function addOnly(
        string $name = 's',
        ExtractionConfig|bool|null $extraction = null,
        bool $writable = true,
    ): UpstreamAddStore {
        return new UpstreamAddStore($this->storeConfig($name, $extraction, $writable));
    }

    private function bothSinks(
        string $name = 's',
        ExtractionConfig|bool|null $extraction = null,
        bool $writable = true,
    ): UpstreamBothSinksStore {
        return new UpstreamBothSinksStore($this->storeConfig($name, $extraction, $writable));
    }

    private function binding(MemoryStore $store, ?Model $defaultModel = null): ExtractionBinding
    {
        $defaultModel ??= new UpstreamExtractionRecordingModel([]);
        $resolved = ExtractionResolver::resolve($store->config()->extraction, $store);
        self::assertNotNull($resolved);

        return new ExtractionBinding($store, $resolved);
    }

    private function coordinator(MemoryStore ...$stores): ExtractionCoordinator
    {
        return new ExtractionCoordinator(
            array_values(array_map(
                fn(MemoryStore $store): ExtractionBinding => $this->binding($store),
                $stores,
            )),
            new UpstreamExtractionRecordingModel([]),
        );
    }

    private function drive(ExtractionCoordinator $coordinator, MemoryStore $store): void
    {
        $coordinator->process($store);
    }

    /** @return list<string> */
    private function savedTexts(ExtractionSinkStore $store): array
    {
        $texts = [];
        foreach ($store->messageBatches as $batch) {
            foreach ($batch as $message) {
                $texts[] = $message->text();
            }
        }

        return $texts;
    }
}
