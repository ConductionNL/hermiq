<?php

/**
 * CustomToolInvoker edge paths: malformed stored tools, unavailable services and value rendering.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/custom-tools/spec.md#requirement-a-custom-tool-validates-its-input-and-calls-only-through-the-flow-tool-or-integriq-req-custool-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CustomTool;

use OCA\Hermiq\Service\CustomTool\CustomToolInvoker;
use OCA\Hermiq\Service\CustomTool\CustomToolService;
use OCA\Hermiq\Service\Handoff\FlowTurn;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

#[CoversClass(\OCA\Hermiq\Service\CustomTool\CustomToolInvoker::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\Handoff\FlowTurn::class)]
#[UsesClass(\OCA\Hermiq\Support\FleetAppId::class)]
final class CustomToolInvokerCoverageTest extends TestCase {

	/**
	 * The invoker over a container that answers from the given map.
	 *
	 * @param array<string, object> $services What the container resolves.
	 * @param ObjectService|null    $objects  The object service, a plain mock when null.
	 * @param LoggerInterface|null  $logger   The logger, a plain mock when null.
	 *
	 * @return CustomToolInvoker
	 */
	private function invoker(array $services, ?ObjectService $objects=null, ?LoggerInterface $logger=null): CustomToolInvoker {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services): object {
				if (isset($services[$id]) === true) {
					return $services[$id];
				}

				throw new RuntimeException('not registered: ' . $id);
			}
		);

		return new CustomToolInvoker(
			customTools: $this->createMock(CustomToolService::class),
			objectService: $objects ?? $this->createMock(ObjectService::class),
			container: $container,
			logger: $logger ?? $this->createMock(LoggerInterface::class)
		);
	}//end invoker()

	/**
	 * A fake integriq CallService answering with the given call log.
	 *
	 * @param mixed $callLog What call() returns.
	 *
	 * @return object
	 */
	private static function callService(mixed $callLog): object {
		return new class ($callLog) {
			/**
			 * @param mixed $callLog The call log.
			 */
			public function __construct(private readonly mixed $callLog) {
			}

			/**
			 * Answers the call log.
			 *
			 * @param mixed  $source   The source.
			 * @param string $endpoint The endpoint.
			 * @param string $method   The method.
			 * @param array  $config   The config.
			 *
			 * @return mixed
			 */
			public function call(mixed $source, string $endpoint='', string $method='GET', array $config=[]): mixed {
				return $this->callLog;
			}
		};
	}//end callService()

	/**
	 * A tool with a non-array schema and target answers "no target", and labels no target.
	 *
	 * @return void
	 */
	public function testAToolWithMalformedSchemaAndTargetHasNoTarget(): void {
		$answer = $this->invoker(services: [])->run(
			tool: ['slug' => 'broken', 'inputSchema' => 'nope', 'target' => 'nope'],
			arguments: [],
			owner: 'alice'
		);

		$this->assertSame(['code' => 'tool_failed', 'message' => 'This custom tool has no target.'], $answer['error']);
		$this->assertSame('', $answer['customTool']['target']);
		$this->assertSame('broken', $answer['customTool']['name']);
	}//end testAToolWithMalformedSchemaAndTargetHasNoTarget()

	/**
	 * A flow call that throws becomes a logged tool_failed answer.
	 *
	 * @return void
	 */
	public function testAThrowingCallIsLoggedAndAnswersFailed(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('invokeTool')->willThrowException(new RuntimeException('boom'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('hermiq.custom_flaky failed: boom'));

		$answer = $this->invoker(services: [ToolRegistryFacade::class => $facade], logger: $logger)->run(
			tool: ['slug' => 'flaky', 'target' => ['type' => 'flow', 'flowId' => 'f-1']],
			arguments: [],
			owner: 'alice'
		);

		$this->assertSame(['code' => 'tool_failed', 'message' => 'The custom tool call failed.'], $answer['error']);
		$this->assertSame('flow:f-1', $answer['customTool']['target']);
	}//end testAThrowingCallIsLoggedAndAnswersFailed()

	/**
	 * When the container answers something that is not the tool facade, flows are unavailable.
	 *
	 * @return void
	 */
	public function testAFlowWithoutTheFacadeIsUnavailable(): void {
		$answer = $this->invoker(services: [ToolRegistryFacade::class => new stdClass()])->run(
			tool: ['slug' => 'f', 'target' => ['type' => 'flow', 'flowId' => 'f-1']],
			arguments: [],
			owner: 'alice'
		);

		$this->assertSame('OpenRegister flows are not available.', $answer['error']['message']);
	}//end testAFlowWithoutTheFacadeIsUnavailable()

	/**
	 * An error envelope from the facade is a failed flow run.
	 *
	 * @return void
	 */
	public function testAnErrorEnvelopeIsAFailedFlowRun(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('invokeTool')->willReturn(['isError' => true]);

		$answer = $this->invoker(services: [ToolRegistryFacade::class => $facade])->run(
			tool: ['slug' => 'f', 'target' => ['type' => 'flow', 'flowId' => 'f-1']],
			arguments: [],
			owner: 'alice'
		);

		$this->assertSame(['code' => 'tool_failed', 'message' => 'The flow could not be run.'], $answer['error']);
	}//end testAnErrorEnvelopeIsAFailedFlowRun()

	/**
	 * A refused run without a reason answers the plain refusal.
	 *
	 * @return void
	 */
	public function testARefusedRunWithoutAReasonAnswersThePlainRefusal(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('invokeTool')->willReturn(['isError' => false, 'result' => ['isError' => true, 'message' => '  ']]);

		$answer = $this->invoker(services: [ToolRegistryFacade::class => $facade])->run(
			tool: ['slug' => 'f', 'target' => ['type' => 'flow', 'flowId' => 'f-1']],
			arguments: [],
			owner: 'alice'
		);

		$this->assertSame('The flow could not be run.', $answer['error']['message']);
	}//end testARefusedRunWithoutAReasonAnswersThePlainRefusal()

	/**
	 * A waiting tool whose handoff service resolves to something else runs only in a conversation.
	 *
	 * @return void
	 */
	public function testAWaitingToolWithoutUsableHandoffsIsRefused(): void {
		$answer = $this->invoker(services: ['OCA\Hermiq\Service\Handoff\WebhookHandoffs' => new stdClass()])->run(
			tool: ['slug' => 'w', 'target' => ['type' => 'integriq', 'source' => 's', 'waitForCallback' => true]],
			arguments: [],
			owner: 'alice',
			turn: new FlowTurn(agentId: 'a', conversationId: 'c', owner: 'alice')
		);

		$this->assertStringContainsString('runs only in a conversation', $answer['error']['message']);
	}//end testAWaitingToolWithoutUsableHandoffsIsRefused()

	/**
	 * An integriq source the user cannot read means the system is unavailable.
	 *
	 * @return void
	 */
	public function testAnUnreadableSourceIsUnavailable(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn(null);

		$answer = $this->invoker(services: ['OCA\Integriq\Service\CallService' => self::callService(callLog: null)], objects: $objects)->run(
			tool: ['slug' => 'i', 'target' => ['type' => 'integriq', 'source' => 's']],
			arguments: [],
			owner: 'alice'
		);

		$this->assertSame('The system this tool calls is not available.', $answer['error']['message']);
	}//end testAnUnreadableSourceIsUnavailable()

	/**
	 * A response body that is not text is JSON-encoded into the delimited answer.
	 *
	 * @return void
	 */
	public function testANonTextBodyIsEncoded(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn(new ObjectEntity());
		$log = new ObjectEntity();
		$log->setObject(['response' => ['statusCode' => 201, 'body' => ['ok' => true]]]);

		$answer = $this->invoker(services: ['OCA\Integriq\Service\CallService' => self::callService(callLog: $log)], objects: $objects)->run(
			tool: ['slug' => 'i', 'target' => ['type' => 'integriq', 'source' => 's', 'method' => 'GET', 'path' => '/x']],
			arguments: [],
			owner: 'alice'
		);

		$this->assertSame(201, $answer['status']);
		$this->assertArrayNotHasKey('error', $answer);
		$this->assertStringContainsString("\n" . '{"ok":true}' . "\n", $answer['content']);
	}//end testANonTextBodyIsEncoded()

	/**
	 * Schema checks: a non-array properties map, a null value, number and boolean types.
	 *
	 * @return void
	 */
	public function testInvalidArgumentTypes(): void {
		$this->assertNull(CustomToolInvoker::invalidArgument(schema: ['properties' => 'x'], arguments: []));
		$this->assertSame('a: this tool has no such input', CustomToolInvoker::invalidArgument(schema: ['properties' => 'x'], arguments: ['a' => 1]));

		$schema = ['properties' => ['n' => ['type' => 'number'], 'b' => ['type' => 'boolean'], 's' => ['type' => 'string']]];
		$this->assertNull(CustomToolInvoker::invalidArgument(schema: $schema, arguments: ['s' => null, 'n' => 1.5, 'b' => false]));
		$this->assertNull(CustomToolInvoker::invalidArgument(schema: $schema, arguments: ['n' => 2]));
		$this->assertSame('n: must be a number', CustomToolInvoker::invalidArgument(schema: $schema, arguments: ['n' => '2']));
		$this->assertSame('b: must be a boolean', CustomToolInvoker::invalidArgument(schema: $schema, arguments: ['b' => 'yes']));
		$this->assertSame('s: this input is required', CustomToolInvoker::invalidArgument(schema: $schema + ['required' => ['s']], arguments: ['s' => null]));
	}//end testInvalidArgumentTypes()

	/**
	 * An escaped character inside a JSON string is copied with the character it escapes.
	 *
	 * @return void
	 */
	public function testRenderBodyKeepsEscapes(): void {
		$this->assertSame(
			['a' => 'x"4', 'n' => 4],
			CustomToolInvoker::renderBody(template: '{"a":"x\"{{input.n}}","n":{{input.n}}}', arguments: ['n' => 4])
		);
	}//end testRenderBodyKeepsEscapes()

	/**
	 * Booleans render as true/false and a non-scalar as empty in a path.
	 *
	 * @return void
	 */
	public function testRenderPathScalarText(): void {
		$this->assertSame(
			'/t/true/false/',
			CustomToolInvoker::renderPath(path: '/t/{{input.a}}/{{input.b}}/{{input.c}}', arguments: ['a' => true, 'b' => false, 'c' => ['x']])
		);
	}//end testRenderPathScalarText()
}//end class
