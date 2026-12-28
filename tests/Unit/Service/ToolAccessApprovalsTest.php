<?php

/**
 * Unit tests for ToolAccessApprovals.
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

use OCA\Hermiq\Service\ToolAccessApprovals;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * How tool-access requests are read, saved and offered to the owner as pending approvals.
 *
 * @covers \OCA\Hermiq\Service\ToolAccessApprovals
 */
final class ToolAccessApprovalsTest extends TestCase {

	/**
	 * The logger double of the last built service.
	 *
	 * @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The service, with the container answering the given ObjectService (or throwing).
	 *
	 * @param object|null $objects The ObjectService double, or null when OpenRegister is missing.
	 *
	 * @return ToolAccessApprovals
	 */
	private function approvals(?object $objects): ToolAccessApprovals {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		if ($objects === null) {
			$container->method('get')->willThrowException(new RuntimeException('no openregister'));
		} else {
			$container->method('get')->willReturn($objects);
		}

		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);

		return new ToolAccessApprovals(container: $container, logger: $this->logger);
	}//end approvals()

	/**
	 * An ObjectService double that records the filters it is asked for.
	 *
	 * @param array<int, mixed> $rows  What findAll answers.
	 * @param mixed             $found What find answers.
	 *
	 * @return object
	 */
	private function objects(array $rows=[], mixed $found=null): object {
		return new class($rows, $found) {
			/**
			 * The filters of every findAll call.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $asked = [];

			/**
			 * What saveObject was given.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $saved = null;

			/**
			 * Constructor.
			 *
			 * @param array<int, mixed> $rows  What findAll answers.
			 * @param mixed             $found What find answers.
			 */
			public function __construct(private readonly array $rows, private readonly mixed $found) {
			}

			/**
			 * Answer the stored rows and keep the filters.
			 *
			 * @param array<string, mixed> $config The query.
			 *
			 * @return array<int, mixed>
			 */
			public function findAll(array $config): array {
				$this->asked[] = $config['filters'];
				return $this->rows;
			}

			/**
			 * Answer the stored object.
			 *
			 * @param string $id      The id.
			 * @param mixed  $options The find options.
			 *
			 * @return mixed
			 */
			public function find(string $id, mixed $options=null): mixed {
				return $this->found;
			}

			/**
			 * Keep the saved object and answer it with an id.
			 *
			 * @param array<string, mixed> $object  The object.
			 * @param mixed                $options The save options.
			 * @param bool                 $_rbac   Whether RBAC applies.
			 *
			 * @return array<string, mixed>
			 */
			public function saveObject(array $object, mixed $options=null, bool $_rbac=true): array {
				$this->saved = $object;
				return ['id' => 'req-9'] + $object;
			}
		};
	}//end objects()

	/**
	 * A dotted tool id names its app, an underscored one is OpenRegister's own, anything else has none.
	 *
	 * @return void
	 */
	public function testTheAppOfAToolComesFromItsDottedPrefix(): void {
		$approvals = $this->approvals(objects: null);

		$this->assertSame(expected: 'pipelinq', actual: $approvals->appOf(toolId: 'pipelinq.lead.get'));
		$this->assertSame(expected: ToolAccessApprovals::CORE_TOOL_APP, actual: $approvals->appOf(toolId: 'get_object'));
		$this->assertSame(expected: '', actual: $approvals->appOf(toolId: '.hidden'));
		$this->assertSame(expected: '', actual: $approvals->appOf(toolId: 'search'));
	}//end testTheAppOfAToolComesFromItsDottedPrefix()

	/**
	 * Arrays pass through, serialisable objects are serialised, anything else is empty.
	 *
	 * @return void
	 */
	public function testAsRecordAcceptsArraysAndSerialisableObjects(): void {
		$approvals = $this->approvals(objects: null);
		$entity    = new class implements \JsonSerializable {
			/**
			 * The record.
			 *
			 * @return array<string, string>
			 */
			public function jsonSerialize(): array {
				return ['id' => 'a-1'];
			}
		};

		$this->assertSame(expected: ['x' => 1], actual: $approvals->asRecord(value: ['x' => 1]));
		$this->assertSame(expected: ['id' => 'a-1'], actual: $approvals->asRecord(value: $entity));
		$this->assertSame(expected: [], actual: $approvals->asRecord(value: 'text'));
	}//end testAsRecordAcceptsArraysAndSerialisableObjects()

	/**
	 * Only pending requests with an id and a tool become approvals, each with the tool's app and a resolve link.
	 *
	 * @return void
	 */
	public function testPendingRequestsBecomeApprovals(): void {
		$objects = $this->objects(
			rows: [
				['id' => 'r 1', 'toolId' => 'pipelinq.lead.get', 'reach' => 'write', 'reason' => 'To follow up leads'],
				['@self' => ['id' => 'r-2'], 'toolId' => 'get_object'],
				['id' => 'r-3'],
				['toolId' => 'pipelinq.lead.get'],
			]
		);

		$pending = $this->approvals(objects: $objects)->collectPendingApprovals(agentId: 'agent/1');

		$this->assertSame(
			expected: ['register' => 'hermiq', 'schema' => 'ToolAccessRequest', 'agentId' => 'agent/1', 'status' => 'pending'],
			actual: $objects->asked[0]
		);
		$this->assertCount(expectedCount: 2, haystack: $pending);
		$this->assertSame(
			expected: [
				'id'         => 'r 1',
				'kind'       => 'tool-access',
				'title'      => 'pipelinq.lead.get',
				'toolId'     => 'pipelinq.lead.get',
				'app'        => 'pipelinq',
				'reach'      => 'write',
				'reason'     => 'To follow up leads',
				'agentId'    => 'agent/1',
				'resolveUrl' => '/index.php/apps/hermiq/api/agents/agent%2F1/tool-access-requests/r%201?toolId=pipelinq.lead.get',
			],
			actual: $pending[0]
		);
		$this->assertSame(expected: 'r-2', actual: $pending[1]['id']);
		$this->assertSame(expected: 'read', actual: $pending[1]['reach']);
		$this->assertSame(expected: 'openregister', actual: $pending[1]['app']);
	}//end testPendingRequestsBecomeApprovals()

	/**
	 * Without OpenRegister there are no pending approvals, and the failure is logged.
	 *
	 * @return void
	 */
	public function testNoOpenRegisterMeansNoPendingApprovals(): void {
		$approvals = $this->approvals(objects: null);
		$this->logger->expects($this->atLeastOnce())->method('warning');

		$this->assertSame(expected: [], actual: $approvals->collectPendingApprovals(agentId: 'agent-1'));
	}//end testNoOpenRegisterMeansNoPendingApprovals()

	/**
	 * The request for an agent and tool is the first match, or null when there is none or the lookup fails.
	 *
	 * @return void
	 */
	public function testRequestForAnswersTheFirstMatch(): void {
		$objects = $this->objects(rows: [['id' => 'first'], ['id' => 'second']]);

		$this->assertSame(expected: ['id' => 'first'], actual: $this->approvals(objects: $objects)->requestFor(agentId: 'a', toolId: 't'));
		$this->assertSame(
			expected: ['register' => 'hermiq', 'schema' => 'ToolAccessRequest', 'agentId' => 'a', 'toolId' => 't'],
			actual: $objects->asked[0]
		);
		$this->assertNull(actual: $this->approvals(objects: $this->objects())->requestFor(agentId: 'a', toolId: 't'));

		$failing = $this->approvals(objects: null);
		$this->logger->expects($this->once())->method('warning');
		$this->assertNull(actual: $failing->requestFor(agentId: 'a', toolId: 't'));
	}//end testRequestForAnswersTheFirstMatch()

	/**
	 * A saved request comes back as a record; a failed save answers empty and logs an error.
	 *
	 * @return void
	 */
	public function testSaveRequestAnswersTheSavedRecord(): void {
		$objects = $this->objects();

		$saved = $this->approvals(objects: $objects)->saveRequest(data: ['toolId' => 't', 'status' => 'pending']);

		$this->assertSame(expected: ['id' => 'req-9', 'toolId' => 't', 'status' => 'pending'], actual: $saved);
		$this->assertSame(expected: ['toolId' => 't', 'status' => 'pending'], actual: $objects->saved);

		$failing = $this->approvals(objects: null);
		$this->logger->expects($this->once())->method('error');
		$this->assertSame(expected: [], actual: $failing->saveRequest(data: ['toolId' => 't']));
	}//end testSaveRequestAnswersTheSavedRecord()

	/**
	 * The agent record is the found object as a record, and empty when it is missing or the lookup fails.
	 *
	 * @return void
	 */
	public function testAgentRecordIsEmptyWhenMissing(): void {
		$found = $this->approvals(objects: $this->objects(found: ['name' => 'Ada']));
		$this->assertSame(expected: ['name' => 'Ada'], actual: $found->agentRecord(agentId: 'a'));
		$this->assertSame(expected: [], actual: $this->approvals(objects: $this->objects())->agentRecord(agentId: 'a'));
		$this->assertSame(expected: [], actual: $this->approvals(objects: null)->agentRecord(agentId: 'a'));
	}//end testAgentRecordIsEmptyWhenMissing()
}//end class
