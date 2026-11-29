<?php

declare(strict_types=1);

namespace Strands\Tools;

use Amp\Future;
use Generator;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Strands\Exceptions\ToolValidationError;
use Strands\Interrupt\InterruptException;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Runtime\CancellationBridge;
use Strands\Runtime\CancellationScope;

final readonly class FunctionTool implements Tool
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param callable(array<string, mixed>, ToolContext): mixed $handler
     */
    public function __construct(
        private string $name,
        private string $description,
        private array $inputSchema,
        private mixed $handler,
    ) {
        ToolName::assertValid($name);
        if (!is_callable($handler)) {
            throw new \InvalidArgumentException(
                "FunctionTool handler must be callable.",
            );
        }
    }

    public static function fromCallable(
        callable $callable,
        ?string $name = null,
        ?string $description = null,
    ): self {
        $reflection = self::reflectCallable($callable);
        $toolName = $name ?? self::inferName($reflection);
        $toolDescription =
            $description ??
            (self::docCommentSummary($reflection) ??
                sprintf("Invoke %s.", $toolName));
        $schema = self::buildSchema($reflection);

        return new self($toolName, $toolDescription, $schema, static function (
            array $input,
            ToolContext $context,
        ) use (
            $callable,
            $reflection,
        ): mixed {
            $arguments = [];
            foreach ($reflection->getParameters() as $parameter) {
                if (self::injectsToolContext($parameter)) {
                    $arguments[] = $context;
                    continue;
                }

                $name = $parameter->getName();
                if (array_key_exists($name, $input)) {
                    $arguments[] = $input[$name];
                    continue;
                }

                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                    continue;
                }

                if ($parameter->allowsNull()) {
                    $arguments[] = null;
                    continue;
                }

                throw new \InvalidArgumentException(
                    sprintf('Missing callable argument "%s".', $name),
                );
            }

            return $callable(...$arguments);
        });
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec(
            $this->name,
            $this->description,
            $this->inputSchema,
        );
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        $input = $context->toolUse->input;
        if (!is_array($input)) {
            $input = [];
        }

        /** @var array<string, mixed> $input */
        $validationError = SchemaValidator::validate(
            $input,
            $this->inputSchema,
        );
        if ($validationError !== null) {
            $exception = new ToolValidationError($validationError);

            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: "error",
                content: [new TextBlock("Error: " . $validationError)],
                error: $exception,
            );
        }

        try {
            $result = ($this->handler)($input, $context);
            if ($result instanceof Future) {
                $scope = CancellationScope::current();
                $bridge = $scope === null && $context->cancellationSignal !== null ? new CancellationBridge($context->cancellationSignal) : null;
                try {
                    $result = $result->await($scope ?? $bridge?->cancellation());
                } finally {
                    $bridge?->close();
                }
            }
            if ($result instanceof Generator) {
                $return = yield from $result;
                $result = $return;
            }

            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: "success",
                content: $this->normalizeResult($result),
            );
        } catch (InterruptException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: "error",
                content: [new TextBlock("Error: " . $exception->getMessage())],
                error: $exception,
            );
        }
    }

    /** @return list<ContentBlock> */
    public function normalizeResult(mixed $result): array
    {
        if ($result instanceof ContentBlock) {
            return [$result];
        }

        if (is_array($result)) {
            if ($this->isContentBlockList($result)) {
                /** @var list<ContentBlock> $result */
                return $result;
            }

            return [new JsonBlock($result)];
        }

        if ($result === null) {
            return [new TextBlock("")];
        }

        if (is_scalar($result)) {
            return [new TextBlock((string) $result)];
        }

        return [new JsonBlock($result)];
    }

    /** @param array<mixed> $value */
    private function isContentBlockList(array $value): bool
    {
        if ($value === []) {
            return false;
        }

        foreach ($value as $item) {
            if (!$item instanceof ContentBlock) {
                return false;
            }
        }

        return true;
    }

    private static function reflectCallable(
        callable $callable,
    ): ReflectionFunctionAbstract {
        if (is_array($callable) && count($callable) === 2) {
            return new ReflectionMethod($callable[0], (string) $callable[1]);
        }

        if (is_string($callable) && str_contains($callable, "::")) {
            [$class, $method] = explode("::", $callable, 2);

            return new ReflectionMethod($class, $method);
        }

        if (is_object($callable) && !$callable instanceof \Closure) {
            return new ReflectionMethod($callable, "__invoke");
        }

        if ($callable instanceof \Closure || is_string($callable)) {
            return new ReflectionFunction($callable);
        }

        throw new \InvalidArgumentException("Unable to reflect callable.");
    }

    private static function inferName(
        ReflectionFunctionAbstract $reflection,
    ): string {
        $baseName = $reflection->getName();
        if (
            $reflection instanceof ReflectionMethod &&
            $baseName === "__invoke"
        ) {
            $baseName = $reflection->getDeclaringClass()->getShortName();
        }
        if ($baseName === "{closure}") {
            $baseName = "callable_tool";
        }

        $normalized = strtolower(
            (string) preg_replace("/[^a-zA-Z0-9_-]+/", "_", $baseName),
        );
        $normalized = trim($normalized, "_");

        return $normalized !== "" ? $normalized : "callable_tool";
    }

    /** @return array<string, mixed> */
    private static function buildSchema(
        ReflectionFunctionAbstract $reflection,
    ): array {
        $properties = [];
        $required = [];

        foreach ($reflection->getParameters() as $parameter) {
            if (self::injectsToolContext($parameter)) {
                continue;
            }

            $properties[$parameter->getName()] =
                self::schemaForType($parameter->getType()) ?? new \stdClass();
            if (!$parameter->isOptional()) {
                $required[] = $parameter->getName();
            }
        }

        $schema = ["type" => "object", "properties" => $properties];
        if ($required !== []) {
            $schema["required"] = $required;
        }

        return $schema;
    }

    /** @return array<string, mixed>|null */
    private static function schemaForType(?ReflectionType $type): ?array
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof ReflectionUnionType) {
            $types = [];
            foreach ($type->getTypes() as $unionType) {
                $schema = self::schemaForType($unionType);
                if ($schema === null || !isset($schema["type"])) {
                    continue;
                }
                if (is_array($schema["type"])) {
                    foreach ($schema["type"] as $innerType) {
                        if (is_string($innerType)) {
                            $types[] = $innerType;
                        }
                    }
                } elseif (is_string($schema["type"])) {
                    $types[] = $schema["type"];
                }
            }
            $types = array_values(array_unique($types));

            return $types === [] ? null : ["type" => $types];
        }

        if (!$type instanceof ReflectionNamedType) {
            return null;
        }

        $name = $type->getName();
        if ($name === ToolContext::class) {
            return null;
        }

        $schemaType = match ($name) {
            "string" => "string",
            "int" => "integer",
            "float" => "number",
            "bool" => "boolean",
            "array" => "array",
            "object" => "object",
            "null" => "null",
            default => null,
        };

        if ($schemaType === null) {
            return null;
        }

        if ($type->allowsNull() && $schemaType !== "null") {
            return ["type" => [$schemaType, "null"]];
        }

        return ["type" => $schemaType];
    }

    private static function injectsToolContext(
        ReflectionParameter $parameter,
    ): bool {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType &&
            $type->getName() === ToolContext::class;
    }

    private static function docCommentSummary(
        ReflectionFunctionAbstract $reflection,
    ): ?string {
        $docComment = $reflection->getDocComment();
        if (!is_string($docComment) || $docComment === "") {
            return null;
        }

        $lines = preg_split("/\R/", $docComment) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            $line = ltrim($line, "/* \t");
            if ($line === "" || str_starts_with($line, "@")) {
                continue;
            }

            return $line;
        }

        return null;
    }
}
