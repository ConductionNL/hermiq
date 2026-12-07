<?php

/**
 * ApprovalPreviewBuilder: unresolved reach, agents without grants and an unavailable catalogue.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\ApprovalPreviewBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @covers \OCA\Hermiq\Service\ApprovalPreviewBuilder
 */
final class ApprovalPreviewBuilderCoverageTest extends TestCase {

	/**
	 * Mock registry.
	 *
	 * @var ToolRegistryFacade&MockObject
	 */
	private ToolRegistryFacade $registry;

	/**
	 * Mock object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * Mock grant resolver.
	 *
	 * @var ToolGrantResolver&MockObject
	 */
	private ToolGrantResolver $resolver;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->registry = $this->createMock(ToolRegistryFacade::class);
		$this->objects = $this->createMock(ObjectService::class);
		$this->resolver = $this->createMock(ToolGrantResolver::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The builder.
	 *
	 * @return ApprovalPreviewBuilder
	 */
	private function builder(): ApprovalPreviewBuilder {
		return new ApprovalPreviewBuilder($this->registry, $this->resolver, $this->objects, $this->logger);
	}//end builder()

	/**
	 * An agent with tools.
	 *
	 * @param array<int, mixed> $tools The tool grants.
	 *
	 * @return ObjectEntity
	 */
	private static function agent(array $tools): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['tools' => $tools]);
		return $agent;
	}//end agent()

	/**
	 * A tool without a declared reach whose reach cannot be resolved reaches "unknown".
	 *
	 * @return void
	 */
	public function testAnUnresolvableReachIsUnknown(): void {
		$this->registry->method('listTools')->willReturn(['junk', ['mcpId' => 'x.tool', 'scope' => 'read']]);
		$this->logger->expects($this->once())->method('debug')->with($this->stringStartsWith('[ApprovalPreviewBuilder] reach unresolved for x.tool: '));

		$preview = $this->builder()->build(['sourceType' => 'toolcall', 'toolId' => 'x.tool']);

		$this->assertSame('unknown', $preview['tools'][0]['reach']);
		$this->assertSame('reads', $preview['tools'][0]['effect']);
	}//end testAnUnresolvableReachIsUnknown()

	/**
	 * A run without an agent lists no tools and reads nothing.
	 *
	 * @return void
	 */
	public function testARunWithoutAnAgentListsNoTools(): void {
		$this->objects->expects($this->never())->method('find');

		$this->assertSame([], $this->builder()->build(['sourceType' => 'schedule'])['tools']);
	}//end testARunWithoutAnAgentListsNoTools()

	/**
	 * An agent that cannot be read lists no tools.
	 *
	 * @return void
	 */
	public function testAnUnreadableAgentListsNoTools(): void {
		$this->objects->method('find')->willThrowException(new RuntimeException('db'));
		$this->resolver->expects($this->never())->method('resolve');

		$this->assertSame([], $this->builder()->build(['sourceType' => 'schedule', 'agentId' => 'agent-1'])['tools']);
	}//end testAnUnreadableAgentListsNoTools()

	/**
	 * A missing agent lists no tools.
	 *
	 * @return void
	 */
	public function testAMissingAgentListsNoTools(): void {
		$this->objects->method('find')->willReturn(null);
		$this->resolver->expects($this->never())->method('resolve');

		$this->assertSame([], $this->builder()->build(['sourceType' => 'schedule', 'agentId' => 'agent-1'])['tools']);
	}//end testAMissingAgentListsNoTools()

	/**
	 * An agent with no usable grants lists no tools and never resolves.
	 *
	 * @return void
	 */
	public function testAnAgentWithoutGrantsListsNoTools(): void {
		$this->objects->method('find')->willReturn(self::agent(['', 7, null]));
		$this->resolver->expects($this->never())->method('resolve');

		$this->assertSame([], $this->builder()->build(['sourceType' => 'schedule', 'agentId' => 'agent-1'])['tools']);
	}//end testAnAgentWithoutGrantsListsNoTools()

	/**
	 * An unavailable catalogue is logged and the granted tools are still listed, as changing.
	 *
	 * @return void
	 */
	public function testAnUnavailableCatalogueIsLogged(): void {
		$this->objects->method('find')->willReturn(self::agent(['files.*']));
		$this->registry->method('listTools')->willThrowException(new RuntimeException('registry down'));
		$this->resolver->expects($this->once())->method('resolve')->with(['files.*'], [])->willReturn(['files.listFiles']);
		$this->logger->expects($this->once())->method('warning')->with('[ApprovalPreviewBuilder] tool catalog unavailable: registry down');

		$tools = $this->builder()->build(['sourceType' => 'schedule', 'agentId' => 'agent-1'])['tools'];

		$this->assertSame('files.listFiles', $tools[0]['id']);
		$this->assertSame('changes', $tools[0]['effect']);
	}//end testAnUnavailableCatalogueIsLogged()
}//end class
