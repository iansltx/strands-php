<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Harness\Config;
use Strands\Harness\Prompt;

/** Fixtures from harness-py/tests/test_prompt.py and harness-ts/test/prompt.test.ts at 823eabffa. */
final class CurrentHarnessPromptTest extends TestCase
{
    public function testContractIsTheExactPinnedUpstreamArtifact(): void
    {
        self::assertSame(1665, strlen(Prompt::HARNESS_CONTRACT));
        self::assertSame(
            '57c1190c695ee4e1286ab1e6c82680134234ee6b733650edcc08c2bd638f8e1b',
            hash('sha256', Prompt::HARNESS_CONTRACT),
        );
        self::assertSame(Prompt::HARNESS_CONTRACT, Prompt::buildSystemPrompt());
        self::assertSame(Prompt::HARNESS_CONTRACT, Prompt::buildSystemPrompt('', []));
        self::assertSame(Prompt::HARNESS_CONTRACT, Prompt::buildSystemPrompt(null, null));
    }

    public function testInstructionsAndContextAreAppendedInOrderWithoutTrimming(): void
    {
        self::assertSame(
            Prompt::HARNESS_CONTRACT . "\n\nYou are a SQL assistant.",
            Prompt::buildSystemPrompt('You are a SQL assistant.'),
        );
        self::assertSame(
            Prompt::HARNESS_CONTRACT . "\n\n  domain block\n\n\nCurrent time: noon\n\nRepo: acme",
            Prompt::buildSystemPrompt("  domain block\n", ['Current time: noon', 'Repo: acme']),
        );
        self::assertSame(Prompt::HARNESS_CONTRACT . "\n\ncontext", Prompt::buildSystemPrompt(null, ['context']));
        self::assertSame(Prompt::HARNESS_CONTRACT . "\n\n\n\nlast", Prompt::buildSystemPrompt('', ['', 'last']));
    }

    public function testStringZeroIsNotTreatedAsEmptyByPhpTruthiness(): void
    {
        self::assertSame(Prompt::HARNESS_CONTRACT . "\n\n0", Prompt::buildSystemPrompt('0'));
        $options = Config::define(['instructions' => '0', 'description' => '0'])->toOptions('/project');
        self::assertSame('0', $options->toArray()['description']);
        self::assertSame(Prompt::HARNESS_CONTRACT . "\n\n0", $options->systemPrompt());
    }

    /** @return iterable<string, array{string|array<mixed>|null}> */
    public static function explicitPrompts(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'replacement' => ['Only this prompt.'];
        yield 'empty blocks' => [[]];
        yield 'blocks' => [[(object) ['text' => 'Block prompt.']]];
    }

    /** @param string|list<mixed>|null $prompt */
    #[DataProvider('explicitPrompts')]
    public function testExplicitSdkPromptOverridesContractAndInstructions(string|array|null $prompt): void
    {
        $config = Config::define([
            'instructions' => 'Ignored domain.',
            'agentConfig' => ['systemPrompt' => $prompt],
        ]);
        self::assertEquals($prompt, $config->toOptions('/project')->systemPrompt());

        $original = Config::define(['instructions' => 'Domain.'])->toOptions('/project');
        $overridden = $original->withOverrides(systemPrompt: $prompt);
        self::assertEquals($prompt, $overridden->systemPrompt());
        self::assertArrayHasKey('systemPrompt', $overridden->toArray());
        self::assertSame(Prompt::HARNESS_CONTRACT . "\n\nDomain.", $original->systemPrompt());
        self::assertArrayNotHasKey('systemPrompt', $original->toArray());
    }

    public function testReturnedPromptBlocksAreIsolated(): void
    {
        $options = Config::define(['agentConfig' => ['systemPrompt' => [(object) ['text' => 'original']]]])->toOptions('/project');
        $blocks = $options->systemPrompt();
        self::assertIsArray($blocks);
        $blocks[0]->text = 'changed';
        self::assertEquals([(object) ['text' => 'original']], $options->systemPrompt());
    }

    public function testInputOverrideBlocksAreCopiedBeforeTheyCanBeMutated(): void
    {
        $block = (object) ['text' => 'original'];
        $options = Config::define()->toOptions('/project')->withOverrides(systemPrompt: [$block]);
        $block->text = 'changed';
        self::assertEquals([(object) ['text' => 'original']], $options->systemPrompt());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidContextParts(): iterable
    {
        yield 'mapping' => [['context' => 'value']];
        yield 'number' => [[1]];
        yield 'null' => [[null]];
    }

    /** @param array<mixed> $parts */
    #[DataProvider('invalidContextParts')]
    public function testContextPartsMustBeAListOfStrings(array $parts): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('contextParts must be a list of strings.');
        new \ReflectionMethod(Prompt::class, 'buildSystemPrompt')->invoke(null, null, $parts);
    }

    public function testInvalidSdkPromptIsNotSilentlyReplaced(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Config::define(['agentConfig' => ['systemPrompt' => 1]])->toOptions('/project')->systemPrompt();
    }
}
