<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\AgentSpecResolver;
use Strands\MultiAgent\Spec\AgentSpecSchema;
use Strands\MultiAgent\Spec\Choice;
use Strands\MultiAgent\Spec\Fixed;
use Strands\MultiAgent\Spec\Inherit;
use Strands\MultiAgent\Spec\Open;
use Strands\MultiAgent\Spec\Option;
use Strands\MultiAgent\Spec\Preset;
use Strands\MultiAgent\Spec\UnsetValue;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\SchemaValidator;

/** Pure spec.py/spec.ts parity at upstream 823eabffa; no Agent builder or delegation tools. */
final class CurrentAgentSpecTest extends TestCase
{
    public function testChoiceNormalizationPreservesValuesIdentityAndOriginalOptions(): void
    {
        $sentinel = new \stdClass();
        $mapped = new Option('alias', $sentinel, 'description');
        $bare = new Option('bare');
        $choice = new Choice([$mapped, $bare, 'raw']);

        $options = $choice->normalized();

        self::assertCount(3, $options);
        self::assertSame($mapped, $options[0]);
        self::assertSame($sentinel, $options[0]->value);
        self::assertSame('description', $options[0]->description);
        self::assertSame('bare', $options[1]->name);
        self::assertSame('bare', $options[1]->value);
        self::assertSame('raw', $options[2]->name);
        self::assertSame('raw', $options[2]->value);
        self::assertSame(UnsetValue::Value, $bare->value);
        self::assertSame([$mapped, $bare, 'raw'], $choice->options);
        self::assertSame($sentinel, $choice->valueFor('alias'));
        self::assertSame('unknown', $choice->valueFor('unknown'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function explicitOptionValues(): iterable
    {
        yield 'null' => [null];
        yield 'false' => [false];
        yield 'zero' => [0];
        yield 'empty string' => [''];
        yield 'empty list' => [[]];
    }

    #[DataProvider('explicitOptionValues')]
    public function testChoiceDoesNotReplaceExplicitFalsyValues(mixed $value): void
    {
        $option = new Option('off', $value);
        $choice = new Choice([$option]);

        self::assertSame($option, $choice->normalized()[0]);
        self::assertSame($value, $choice->valueFor('off'));
    }

    public function testChoicePreservesDuplicateAndEmptyNamesAndFirstMappingWins(): void
    {
        $choice = new Choice([new Option('same', 'first'), new Option('same', 'second'), '', '0']);

        self::assertSame(['same', 'same', '', '0'], array_map(
            static fn(Option $option): string => $option->name,
            $choice->normalized(),
        ));
        self::assertSame('first', $choice->valueFor('same'));
        self::assertSame('', $choice->valueFor(''));
        self::assertSame('0', $choice->valueFor('0'));
        self::assertNull(new Fixed()->value);
    }

    /** @return iterable<string, array{object, string, mixed}> */
    public static function immutableValues(): iterable
    {
        yield 'fixed' => [new Fixed('pinned'), 'value', 'other'];
        yield 'option' => [new Option('name'), 'description', 'other'];
        yield 'choice' => [new Choice(['read']), 'options', []];
        yield 'preset' => [new Preset(tools: ['read']), 'tools', []];
        yield 'spec' => [new AgentSpec(name: 'child'), 'name', 'other'];
        yield 'schema' => [new AgentSpecSchema(), 'defaultPreset', 'other'];
        yield 'resolver' => [new AgentSpecResolver(new Open()), 'instructions', new Fixed()];
    }

    #[DataProvider('immutableValues')]
    public function testVocabularyAndPoliciesAreImmutable(object $value, string $property, mixed $replacement): void
    {
        self::assertTrue(new \ReflectionClass($value)->isReadOnly());
        $this->expectException(\Error::class);
        new \ReflectionProperty($value, $property)->setValue($value, $replacement);
    }

    public function testMarkerAxesAreImmutableAndArrayInputsAreCopiedByValue(): void
    {
        self::assertTrue(new \ReflectionClass(Inherit::class)->isReadOnly());
        self::assertTrue(new \ReflectionClass(Open::class)->isReadOnly());
        $tools = ['read'];
        $options = ['read'];
        $preset = new Preset(tools: $tools);
        $spec = new AgentSpec(tools: $tools);
        $fixed = new Fixed($tools);
        $choice = new Choice($options);
        $tools[] = 'write';
        $options[] = 'write';

        self::assertSame(['read'], $preset->tools);
        self::assertSame(['read'], $spec->tools);
        self::assertSame(['read'], $fixed->value);
        self::assertSame(['read'], $choice->options);
        self::assertEquals(new AgentSpec(null, null, null, null, null), new AgentSpec());
    }

    public function testSchemaMatchesUpstreamPropertiesAndCanValidateModelArguments(): void
    {
        $properties = new AgentSpecSchema(
            presets: ['g' => new Preset(tools: ['a'], description: 'general')],
            defaultPreset: 'g',
            instructions: new Open(),
            tools: new Choice(['a'], multiple: true),
            model: new Fixed('hidden-model'),
        )->toSchemaProperties();

        self::assertSame([
            'agent_type' => [
                'type' => 'string',
                'enum' => ['g'],
                'description' => "Role to assign this agent. Omit to use the default ('g').\nOptions:\n- g: general (sets tools: a)",
            ],
            'instructions' => ['type' => 'string', 'description' => "A system prompt defining this agent's role."],
            'tools' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'enum' => ['a']],
                'description' => 'Subset of tools to grant this agent. Fewer is safer; it cannot exceed your own. '
                    . 'Omit to grant all inherited tools.',
            ],
        ], $properties);
        self::assertNull(SchemaValidator::validate(
            ['agent_type' => 'g', 'instructions' => 'help', 'tools' => ['a']],
            ['type' => 'object', 'properties' => $properties],
        ));
        self::assertNotNull(SchemaValidator::validate(
            ['tools' => ['not-allowed']],
            ['type' => 'object', 'properties' => $properties],
        ));
        self::assertSame([], new AgentSpecSchema()->toSchemaProperties());
    }

    /** @return iterable<string, array{Fixed<mixed>|Inherit|null}> */
    public static function hiddenAxes(): iterable
    {
        yield 'omitted' => [null];
        yield 'fixed' => [new Fixed('private')];
        yield 'inherit' => [new Inherit()];
    }

    #[DataProvider('hiddenAxes')]
    public function testOnlyControllableAxesAreVisible(Fixed|Inherit|null $axis): void
    {
        self::assertSame([], new AgentSpecSchema(instructions: $axis, tools: $axis, model: $axis)->toSchemaProperties());
    }

    public function testSchemaRendersChoiceNamesNotValuesAndOnlyNonEmptyDescriptions(): void
    {
        $properties = new AgentSpecSchema(
            instructions: new Choice([new Option('short', 'secret prompt', 'be concise'), 'long']),
            tools: new Choice([new Option('safe', 'internal_tool')], true),
            model: new Choice([new Option('smart', new ScriptedModel([]), 'best quality')], true),
        )->toSchemaProperties();

        self::assertSame([
            'type' => 'string',
            'enum' => ['short', 'long'],
            'description' => "A system prompt defining this agent's role.\nOptions:\n- short: be concise",
        ], $properties['instructions']);
        self::assertSame('array', $properties['tools']['type']);
        self::assertSame(['type' => 'string', 'enum' => ['safe']], $properties['tools']['items']);
        self::assertSame([
            'type' => 'array',
            'items' => ['type' => 'string', 'enum' => ['smart']],
            'description' => "Which model this agent runs on. Omit to inherit the parent's model.\nOptions:\n- smart: best quality",
        ], $properties['model']);
        self::assertStringNotContainsString('secret prompt', json_encode($properties, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('internal_tool', json_encode($properties, JSON_THROW_ON_ERROR));
    }

    public function testSchemaOpenAxesAreStringsWithoutRequiredOrDefaultKeywords(): void
    {
        $properties = new AgentSpecSchema(instructions: new Open(), tools: new Open(), model: new Open())->toSchemaProperties();
        foreach (['instructions', 'tools', 'model'] as $axis) {
            self::assertSame(['type' => 'string', 'description' => AgentSpecSchema::AXIS_DESCRIPTIONS[$axis]], $properties[$axis]);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function quotedPresetNames(): iterable
    {
        yield 'plain' => ['g', "'g'"];
        yield 'single quote' => ["writer's", '"writer\'s"'];
        yield 'both quotes' => ["both'\"", "'both\\'\"'"];
        yield 'newline' => ["line\nrole", "'line\\nrole'"];
        yield 'backslash' => ['slash\\role', "'slash\\\\role'"];
        yield 'ascii control' => ["\0", "'\\x00'"];
        yield 'unicode space' => ["\u{00a0}", "'\\xa0'"];
        yield 'unicode separator' => ["\u{2028}", "'\\u2028'"];
        yield 'unicode private use' => ["\u{f0000}", "'\\U000f0000'"];
        yield 'printable unicode' => ["r\u{00e9}", "'r\u{00e9}'"];
    }

    #[DataProvider('quotedPresetNames')]
    public function testDefaultPresetHintQuotesNamesLikePython(string $name, string $expected): void
    {
        $properties = new AgentSpecSchema([$name => new Preset()], $name)->toSchemaProperties();
        self::assertSame("Role to assign this agent. Omit to use the default ($expected).", $properties['agent_type']['description']);
    }

    /** @return iterable<string, array{Preset, string}> */
    public static function presetDescriptions(): iterable
    {
        yield 'empty' => [new Preset(), ''];
        yield 'description only' => [new Preset(description: 'general'), 'general'];
        yield 'instructions hidden' => [new Preset(instructions: 'secret'), 'sets instructions'];
        yield 'empty instructions still set' => [new Preset(instructions: ''), 'sets instructions'];
        yield 'empty tools' => [new Preset(tools: []), 'sets tools: none'];
        yield 'model string' => [new Preset(model: 'smart'), 'sets model: smart'];
        yield 'empty model string still set' => [new Preset(model: ''), 'sets model: '];
        yield 'model object hidden' => [new Preset(model: new ScriptedModel([])), 'sets model'];
        yield 'all' => [
            new Preset('secret', ['read', 'shell'], 'smart', 'writer'),
            'writer (sets instructions; tools: read, shell; model: smart)',
        ];
    }

    #[DataProvider('presetDescriptions')]
    public function testPresetDescriptionsRenderOnlyFieldsThatAreSet(Preset $preset, string $expected): void
    {
        self::assertSame($expected, $preset->describe());
    }

    /** @return iterable<string, array{AgentSpecSchema, string}> */
    public static function invalidSchemas(): iterable
    {
        yield 'instructions empty' => [new AgentSpecSchema(instructions: new Choice([])), 'instructions=Choice([]) offers no options'];
        yield 'tools empty first' => [new AgentSpecSchema(tools: new Choice([])), 'tools=Choice([]) offers no options'];
        yield 'model empty' => [new AgentSpecSchema(model: new Choice([])), 'model=Choice([]) offers no options'];
        yield 'tools must be multiple' => [new AgentSpecSchema(tools: new Choice(['read'])), 'must be multiple=true'];
    }

    #[DataProvider('invalidSchemas')]
    public function testSchemaRejectsEmptyChoicesAndSingleToolChoice(AgentSpecSchema $schema, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $schema->toSchemaProperties();
    }

    public function testResolutionDoesNotImplicitlyPerformSchemaValidation(): void
    {
        self::assertSame([], $this->one([], new AgentSpecResolver(new Open(), tools: new Choice([], true)))->tools);
        self::assertNull($this->one([], new AgentSpecResolver(new Open(), tools: new Choice(['read'])))->tools);
        self::assertSame(['read'], $this->one(['tools' => 'read'], new AgentSpecResolver(new Open(), tools: new Choice(['read'])))->tools);
    }

    public function testDefaultPresetAppliesAndResolverSchemaUsesTheSamePolicies(): void
    {
        $resolver = $this->withDefault();
        self::assertEquals(new AgentSpec('a', 'g', 'help', ['read'], 'preset-model'), $this->one(['task' => 'x'], $resolver));
        self::assertEquals(
            new AgentSpecSchema($resolver->presets, $resolver->defaultPreset, $resolver->instructions, $resolver->tools, $resolver->model)->toSchemaProperties(),
            $resolver->toSchemaProperties(),
        );
        self::assertSame([], $resolver->resolve([]));
    }

    public function testPresetsAreReusableAcrossAgentsAndToolsAreClampedByResolvedValues(): void
    {
        $preset = new Preset(tools: ['real_read', 'read', 'write', 'unknown', 'real_read']);
        $resolver = new AgentSpecResolver(
            new Open(),
            presets: ['w' => $preset],
            defaultPreset: 'w',
            tools: new Choice([new Option('read', 'real_read'), 'write'], true),
        );
        $specs = $resolver->resolve([['name' => 'a', 'agent_type' => 'w'], ['name' => ' b ']]);

        self::assertEquals([
            new AgentSpec('a', 'w', tools: ['real_read', 'write', 'real_read']),
            new AgentSpec('b', 'w', tools: ['real_read', 'write', 'real_read']),
        ], $specs);
        self::assertSame(['real_read', 'read', 'write', 'unknown', 'real_read'], $preset->tools);
        self::assertSame($preset->tools, $this->one([], new AgentSpecResolver(new Open(), ['w' => $preset], 'w'))->tools);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'string' => ['abc', 'agents must be a list'];
        yield 'null' => [null, 'agents must be a list'];
        yield 'false' => [false, 'agents must be a list'];
        yield 'outer object' => [new \stdClass(), 'agents must be a list'];
        yield 'outer mapping' => [['name' => 'a'], 'agents must be a list'];
        yield 'sparse outer list' => [[1 => ['name' => 'a']], 'agents must be a list'];
        yield 'string entry' => [['not an object'], 'Agent at index 0 must be an object'];
        yield 'null entry' => [[null], 'Agent at index 0 must be an object'];
        yield 'list entry' => [[['a']], 'Agent at index 0 must be an object'];
        yield 'missing name' => [[[]], "non-empty 'name'"];
        yield 'null name' => [[['name' => null]], "non-empty 'name'"];
        yield 'integer name' => [[['name' => 1]], "non-empty 'name'"];
        yield 'empty name' => [[['name' => '']], "non-empty 'name'"];
        yield 'whitespace name' => [[['name' => " \t\n"]], "non-empty 'name'"];
        yield 'duplicate' => [[['name' => 'a'], ['name' => ' a ']], "Duplicate agent name 'a' at index 1"];
    }

    #[DataProvider('invalidInputs')]
    public function testResolverRejectsInvalidEntries(mixed $input, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new AgentSpecResolver(new Open())->resolve($input);
    }

    public function testNamesAreTrimmedButCaseSensitiveAndJsonObjectsAreSupported(): void
    {
        $specs = new AgentSpecResolver(new Open())->resolve([
            (object) ['name' => "\u{00a0}a\u{00a0}", 'extra' => 'ignored'],
            ['name' => ' A ', 'task' => 'ignored'],
            ['name' => '0'],
            ['name' => "\x1c control \x1f"],
        ]);
        self::assertSame(['a', 'A', '0', 'control'], array_map(static fn(AgentSpec $spec): ?string => $spec->name, $specs));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unknownAgentTypes(): iterable
    {
        foreach (['nope', 'constructor', 'toString', '__proto__', 'G', ' g ', '', false, 0, [], ['g']] as $index => $value) {
            yield (string) $index => [$value];
        }
    }

    #[DataProvider('unknownAgentTypes')]
    public function testUnknownAgentTypeIsRejectedEvenWithAdHocInstructions(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown agent_type');
        $this->one(['agent_type' => $value, 'instructions' => 'ad hoc'], $this->withDefault());
    }

    public function testNullAgentTypeDefaultsAndExactExplicitKeysAreAccepted(): void
    {
        self::assertSame('g', $this->one(['agent_type' => null], $this->withDefault())->agentType);
        foreach (['constructor', 'toString', '__proto__', '0'] as $name) {
            $resolver = new AgentSpecResolver(new Open(), [$name => new Preset(instructions: 'known')]);
            self::assertSame('known', $this->one(['agent_type' => $name], $resolver)->instructions);
            self::assertSame($name, $this->one(['agent_type' => $name], $resolver)->agentType);
        }
    }

    public function testDefaultPresetIsNotValidatedAsThoughItWereModelInput(): void
    {
        $resolver = new AgentSpecResolver(new Fixed('fallback'), defaultPreset: 'missing', model: new Fixed('fallback-model'));
        self::assertEquals(new AgentSpec('a', 'missing', 'fallback', model: 'fallback-model'), $this->one([], $resolver));
        self::assertSame([], $resolver->toSchemaProperties());
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> */
    public static function adHocInputs(): iterable
    {
        yield 'string' => [['instructions' => 'ad hoc'], 'ad hoc'];
        yield 'empty string' => [['instructions' => ''], ''];
        yield 'explicit null' => [['instructions' => null], null];
        yield 'null role' => [['agent_type' => null, 'instructions' => 'ad hoc'], 'ad hoc'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('adHocInputs')]
    public function testAdHocInstructionPresenceSuppressesDefaultPreset(array $input, ?string $expected): void
    {
        self::assertEquals(new AgentSpec('a', instructions: $expected, tools: ['read', 'shell']), $this->one($input, $this->withDefault()));
    }

    public function testChoiceInstructionPresenceSuppressesDefaultEvenWhenValueIsInvalid(): void
    {
        $resolver = new AgentSpecResolver(new Choice(['short']), ['g' => new Preset('default')], 'g');
        foreach (['unknown', null, false, [], 0] as $value) {
            self::assertEquals(new AgentSpec('a'), $this->one(['instructions' => $value], $resolver));
        }
        self::assertSame('short', $this->one(['instructions' => 'short'], $resolver)->instructions);
    }

    public function testExplicitPresetIsNotSuppressedAndOpenNullCanClearItsInstructions(): void
    {
        $spec = $this->one(['agent_type' => 'g', 'instructions' => null], $this->withDefault());
        self::assertEquals(new AgentSpec('a', 'g', null, ['read'], 'preset-model'), $spec);
        $choice = new AgentSpecResolver(new Choice(['short']), ['g' => new Preset('default')], 'g');
        self::assertSame('default', $this->one(['agent_type' => 'g', 'instructions' => null], $choice)->instructions);
        self::assertSame('g', $this->one(['model' => 'unknown'], $this->withDefault())->agentType);
        self::assertSame('g', $this->one(['tools' => []], $this->withDefault())->agentType);
    }

    public function testPresetValuesBeatFixedDefaultsButFixedAxesIgnoreModelInputs(): void
    {
        $resolver = new AgentSpecResolver(
            new Fixed('pinned'),
            ['g' => new Preset('preset', [], 'preset-model')],
            'g',
            new Fixed(['pinned-tool']),
            new Fixed('pinned-model'),
        );
        self::assertEquals(new AgentSpec('a', 'g', 'preset', [], 'preset-model'), $this->one([
            'instructions' => 'override', 'tools' => ['override'], 'model' => 'override',
        ], $resolver));
        self::assertEquals(new AgentSpec('a', instructions: 'pinned', tools: ['pinned-tool'], model: 'pinned-model'), $this->one([
            'instructions' => 'override', 'tools' => ['override'], 'model' => 'override',
        ], new AgentSpecResolver(new Fixed('pinned'), tools: new Fixed(['pinned-tool']), model: new Fixed('pinned-model'))));
    }

    public function testScalarChoiceMappingsPreserveModelIdentityNullAndFallback(): void
    {
        $model = new ScriptedModel([]);
        $resolver = new AgentSpecResolver(
            new Choice([new Option('short', 'concise'), new Option('off', null)]),
            ['g' => new Preset('preset', model: 'preset-model')],
            model: new Choice([new Option('smart', $model), new Option('off', null)]),
        );
        $spec = $this->one(['agent_type' => 'g', 'instructions' => 'short', 'model' => 'smart'], $resolver);
        self::assertSame('concise', $spec->instructions);
        self::assertSame($model, $spec->model);
        self::assertEquals(new AgentSpec('a', 'g'), $this->one([
            'agent_type' => 'g', 'instructions' => 'off', 'model' => 'off',
        ], $resolver));
        foreach (['unknown', null, false, ['smart']] as $value) {
            self::assertSame('preset-model', $this->one(['agent_type' => 'g', 'model' => $value], $resolver)->model);
        }
        self::assertNull($this->one(['model' => 'unknown'], $resolver)->model);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function toolInputs(): iterable
    {
        yield 'omitted' => [[], ['read', 'shell']];
        yield 'single string' => [['tools' => 'shell'], ['shell']];
        yield 'null' => [['tools' => null], []];
        yield 'false' => [['tools' => false], []];
        yield 'true' => [['tools' => true], []];
        yield 'integer' => [['tools' => 1], []];
        yield 'empty string' => [['tools' => ''], []];
        yield 'empty list' => [['tools' => []], []];
        yield 'unknown string' => [['tools' => 'write'], []];
        yield 'mapping' => [['tools' => ['read' => true]], []];
        yield 'unknown dropped' => [['tools' => ['read', 'write']], ['read']];
        yield 'order and duplicates' => [['tools' => ['shell', 'read', 'shell']], ['shell', 'read', 'shell']];
        yield 'malformed entries dropped' => [['tools' => [false, null, 0, [], 'read']], ['read']];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $expected
     */
    #[DataProvider('toolInputs')]
    public function testToolChoicePreservesOmittedNullFalseAndListDistinctions(array $input, array $expected): void
    {
        self::assertSame($expected, $this->one($input)->tools);
    }

    public function testToolAliasNamesAreMappedButPresetNamesUseUnderlyingValues(): void
    {
        $resolver = new AgentSpecResolver(new Open(), tools: new Choice([new Option('safe', 'real_read'), 'shell'], true));
        self::assertSame(['real_read', 'shell'], $this->one([], $resolver)->tools);
        self::assertSame(['real_read'], $this->one(['tools' => ['safe', 'real_read']], $resolver)->tools);
        self::assertSame([], $this->one(['tools' => null], $this->withDefault())->tools);
        self::assertSame(['0'], $this->one(['tools' => [0, '0']], new AgentSpecResolver(new Open(), tools: new Choice(['0'], true)))->tools);
    }

    public function testEmptyPresetToolsRemainEmptyInsteadOfGrantingAllChoices(): void
    {
        $resolver = new AgentSpecResolver(new Open(), ['g' => new Preset(tools: [])], 'g', new Choice(['read'], true));
        self::assertSame([], $this->one([], $resolver)->tools);
    }

    /** @return iterable<string, array{Fixed<mixed>|Inherit|null, list<string>|null}> */
    public static function hiddenToolPolicies(): iterable
    {
        yield 'omitted inherits' => [null, null];
        yield 'inherit' => [new Inherit(), null];
        yield 'fixed null inherits' => [new Fixed(), null];
        yield 'fixed empty disables' => [new Fixed([]), []];
        yield 'fixed list' => [new Fixed(['read', 'shell']), ['read', 'shell']];
    }

    /**
     * @param Fixed<mixed>|Inherit|null $axis
     * @param list<string>|null $expected
     */
    #[DataProvider('hiddenToolPolicies')]
    public function testFixedAndInheritedToolsIgnoreModelSelection(Fixed|Inherit|null $axis, ?array $expected): void
    {
        $resolver = new AgentSpecResolver(new Open(), tools: $axis);
        foreach ([[], ['tools' => null], ['tools' => false], ['tools' => []], ['tools' => ['other']]] as $input) {
            self::assertSame($expected, $this->one($input, $resolver)->tools);
        }
    }

    public function testInheritLeavesParentResolutionForTheBuilderButHonorsPresetValues(): void
    {
        $model = new ScriptedModel([]);
        $resolver = new AgentSpecResolver(new Open());
        self::assertInstanceOf(Inherit::class, $resolver->tools);
        self::assertInstanceOf(Inherit::class, $resolver->model);
        self::assertEquals(new AgentSpec('a'), $this->one(['model' => 'untrusted', 'tools' => ['untrusted']], $resolver));
        $presetResolver = new AgentSpecResolver(new Open(), ['g' => new Preset(model: $model)], 'g');
        self::assertSame($model, $this->one(['model' => 'untrusted'], $presetResolver)->model);
        self::assertSame(0, $model->calls);
    }

    public function testResolutionPreservesOpaqueAndFalsyPayloadsWithoutCoercion(): void
    {
        $opaque = new \stdClass();
        $resolver = new AgentSpecResolver(
            new Open(),
            tools: new Choice([new Option('off', null), new Option('disabled', false)], true),
            model: new Choice([new Option('opaque', $opaque), new Option('disabled', false)]),
        );
        foreach ([null, false, [], 0, ''] as $value) {
            self::assertSame($value, $this->one(['instructions' => $value], $resolver)->instructions);
        }
        self::assertSame($opaque, $this->one(['model' => 'opaque'], $resolver)->model);
        self::assertFalse($this->one(['model' => 'disabled'], $resolver)->model);
        self::assertSame([null, false], $this->one([], $resolver)->tools);
        self::assertSame([false, null], $this->one(['tools' => ['disabled', 'off']], $resolver)->tools);
        self::assertSame([], $this->one([], new AgentSpecResolver(new Fixed([])))->instructions);
    }

    public function testFixedToolsCopyIterableValuesAndDistinguishFalseFromNull(): void
    {
        self::assertSame(['read'], $this->one([], new AgentSpecResolver(new Open(), tools: new Fixed(new \ArrayIterator(['read']))))->tools);
        self::assertSame(['r', "\u{00e9}"], $this->one([], new AgentSpecResolver(new Open(), tools: new Fixed("r\u{00e9}")))->tools);
        self::assertSame(['key'], $this->one([], new AgentSpecResolver(new Open(), tools: new Fixed(['key' => 'value'])))->tools);
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Fixed tools must be iterable or null');
        $this->one([], new AgentSpecResolver(new Open(), tools: new Fixed(false)));
    }

    /**
     * @param array<string, mixed> $input
     * @return AgentSpec<mixed, mixed, mixed>
     */
    private function one(array $input = [], ?AgentSpecResolver $resolver = null): AgentSpec
    {
        $resolver ??= new AgentSpecResolver(new Open(), tools: new Choice(['read', 'shell'], true));
        return $resolver->resolve([array_replace(['name' => 'a'], $input)])[0];
    }

    private function withDefault(): AgentSpecResolver
    {
        return new AgentSpecResolver(
            new Open(),
            ['g' => new Preset('help', ['read'], 'preset-model')],
            'g',
            new Choice(['read', 'shell'], true),
        );
    }
}
