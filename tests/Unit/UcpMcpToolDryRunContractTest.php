<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Ucp\Sdk\Service\ProtocolValidatorInterface;

/**
 * Pins which UCP MCP tools declare `dryRun`.
 *
 * An eval harness classifies a tool mechanically: one whose inputSchema declares
 * `dryRun` is called with `dryRun: true` forced on, anything else that mutates is
 * never called and gets graded on tool name alone. The schema is generated from the
 * `__invoke` signature, so this asserts the signatures directly — a new tool, or a
 * dropped parameter, fails here instead of silently downgrading the suite to
 * selection-only grading.
 *
 * @internal
 */
final class UcpMcpToolDryRunContractTest extends TestCase
{
    private const TOOL_NAMESPACE = 'Swag\\AgenticCommerce\\Ucp\\Mcp\\Tool\\';

    /**
     * @return iterable<string, array{string}>
     */
    public static function mutatingToolProvider(): iterable
    {
        foreach ([
            'UcpCartCreateTool',
            'UcpCartUpdateTool',
            'UcpCartCancelTool',
            'UcpCheckoutCreateTool',
            'UcpCheckoutUpdateTool',
            'UcpCheckoutCompleteTool',
            'UcpCheckoutCancelTool',
            'UcpDiscountApplyTool',
        ] as $tool) {
            yield $tool => [$tool];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readOnlyToolProvider(): iterable
    {
        foreach ([
            'UcpCartGetTool',
            'UcpCatalogLookupTool',
            'UcpCatalogSearchTool',
            'UcpCheckoutGetTool',
            'UcpOrderGetTool',
        ] as $tool) {
            yield $tool => [$tool];
        }
    }

    #[DataProvider('mutatingToolProvider')]
    #[Test]
    public function testMutatingToolsDeclareABooleanDryRunDefaultingToTrue(string $tool): void
    {
        $parameter = $this->parameters($tool)['dryRun'] ?? null;

        self::assertNotNull($parameter, \sprintf('%s mutates state and must declare a dryRun parameter.', $tool));

        $type = $parameter->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame('bool', $type->getName(), 'dryRun must be a bool so the generated schema declares a boolean.');
        self::assertTrue($parameter->isDefaultValueAvailable(), 'dryRun must be optional.');
        self::assertTrue($parameter->getDefaultValue(), 'dryRun must default to true so an agent previews before committing.');
    }

    #[DataProvider('mutatingToolProvider')]
    #[Test]
    public function testDryRunIsTheLastParameterSoAddingItDidNotReorderTheSchema(string $tool): void
    {
        $names = array_keys($this->parameters($tool));

        self::assertSame('dryRun', end($names));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function payloadCarryingToolProvider(): iterable
    {
        foreach ([
            'UcpCartCreateTool',
            'UcpCartUpdateTool',
            'UcpCheckoutCreateTool',
            'UcpCheckoutUpdateTool',
            // checkout.complete requires a `payment` object per UCP, so this tool
            // needs somewhere to put it. Without a payload parameter every commit
            // failed with `$.payment is required` and no order could be placed.
            'UcpCheckoutCompleteTool',
        ] as $tool) {
            yield $tool => [$tool];
        }
    }

    #[DataProvider('payloadCarryingToolProvider')]
    #[Test]
    public function testToolsWithARequestBodyAcceptAnObjectPayload(string $tool): void
    {
        $parameter = $this->parameters($tool)['payload'] ?? null;

        self::assertNotNull($parameter, \sprintf('%s sends a UCP request body and must expose it as a payload parameter.', $tool));

        $type = $parameter->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame('array', $type->getName());
        self::assertTrue($parameter->isDefaultValueAvailable(), 'payload must be optional.');
        self::assertSame([], $parameter->getDefaultValue());

        $method = new \ReflectionMethod(self::TOOL_NAMESPACE.$tool, '__invoke');
        $attributes = $method->getAttributes(\Mcp\Capability\Attribute\Schema::class);
        self::assertCount(1, $attributes);
        $schema = $attributes[0]->getArguments()['properties']['payload'];
        self::assertSame('object', $schema['type']);
        self::assertInstanceOf(\stdClass::class, $schema['default']);
    }

    #[DataProvider('readOnlyToolProvider')]
    #[Test]
    public function testReadOnlyToolsDoNotDeclareDryRun(string $tool): void
    {
        self::assertArrayNotHasKey(
            'dryRun',
            $this->parameters($tool),
            \sprintf('%s does not mutate state, so a dryRun parameter would only confuse an agent.', $tool),
        );
    }

    #[Test]
    public function testEveryToolInTheNamespaceIsClassified(): void
    {
        $classified = [];
        foreach ([...self::mutatingToolProvider(), ...self::readOnlyToolProvider()] as $row) {
            $classified[] = $row[0];
        }

        // UcpMcpToolContext and UcpCheckoutCompletionPreview are shared helpers, not
        // tools, and fall outside this glob by name.
        $files = glob(__DIR__.'/../../src/Ucp/Mcp/Tool/*Tool.php');
        self::assertNotFalse($files);

        $found = array_map(static fn (string $file): string => basename($file, '.php'), $files);

        sort($classified);
        sort($found);

        self::assertSame($classified, $found, 'A tool was added or removed without updating this contract.');
    }

    /**
     * A tool passes on what UcpMcpToolContext builds: a `McpToolResult` where core has it (6.7.16.0),
     * the legacy `{"success": …}` string before. A tool narrowed to either type breaks the other lines.
     */
    #[DataProvider('mutatingToolProvider')]
    #[DataProvider('readOnlyToolProvider')]
    #[Test]
    public function testEveryToolReturnsAToolResultOrTheLegacyString(string $tool): void
    {
        $type = (new \ReflectionMethod(self::TOOL_NAMESPACE.$tool, '__invoke'))->getReturnType();

        self::assertInstanceOf(\ReflectionUnionType::class, $type);
        $names = array_map(static fn (\ReflectionType $member): string => $member instanceof \ReflectionNamedType ? $member->getName() : (string) $member, $type->getTypes());
        sort($names);
        self::assertSame([McpToolResult::class, 'string'], $names);
    }

    /**
     * Every other mutating tool previews by running the operation in a rolled-back transaction,
     * so its payload meets the same validation a commit would. `complete_checkout` cannot --
     * completion POSTs an `order.created` webhook and a rollback does not recall an HTTP request
     * -- so it previews through the read-only `checkout.get` path, which never looks at the
     * payload. It therefore has to validate the request itself, or an invalid payment object
     * previews clean and fails on commit, which is what dryRun exists to prevent.
     *
     * This pins the dependency, not the call: `ShoppingOperationExecutor` is final, so the tool
     * cannot be built with a mock and `preview()` cannot be reached from a unit test.
     */
    #[Test]
    public function testTheCompletionToolValidatesItsOwnRequestBecauseItsPreviewCannot(): void
    {
        $constructor = (new \ReflectionClass(self::TOOL_NAMESPACE.'UcpCheckoutCompleteTool'))->getConstructor();
        self::assertNotNull($constructor);

        $types = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType) {
                $types[] = $type->getName();
            }
        }

        self::assertContains(ProtocolValidatorInterface::class, $types);
    }

    /**
     * @return array<string, \ReflectionParameter>
     */
    private function parameters(string $tool): array
    {
        $parameters = [];
        foreach ((new \ReflectionMethod(self::TOOL_NAMESPACE.$tool, '__invoke'))->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }

        return $parameters;
    }
}
