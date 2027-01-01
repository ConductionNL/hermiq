<?php

/**
 * WebhookAgentRunService helpers: an unencodable payload, a redaction that breaks the JSON,
 * and an empty agent id.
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
 * @spec openspec/specs/agent-webhook-trigger/spec.md#requirement-the-webhook-payload-becomes-run-input-redacted-before-persistence
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\AgentVersionService;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\ScheduleService;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\Hermiq\Service\WebhookAgentRunService;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Payload handling edges.
 */
#[CoversClass(\OCA\Hermiq\Service\WebhookAgentRunService::class)]
final class WebhookAgentRunServiceCoverageTest extends TestCase {

	/**
	 * The service; redaction maps text through the given callback.
	 *
	 * @param callable(string): string $redact The redaction.
	 * @param AgentMapper|null         $agents The agent mapper.
	 *
	 * @return WebhookAgentRunService
	 */
	private function service(callable $redact, ?AgentMapper $agents = null): WebhookAgentRunService {
		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturnCallback($redact);

		return new WebhookAgentRunService(
			objectService: $this->createMock(ObjectService::class),
			agentMapper: ($agents ?? $this->createMock(AgentMapper::class)),
			logger: $this->createMock(LoggerInterface::class),
			auditTrailMapper: $this->createMock(AuditTrailMapper::class),
			redactionService: $redaction,
			scheduleService: $this->createMock(ScheduleService::class),
			approvalService: $this->createMock(ApprovalService::class),
			budgetService: $this->createMock(BudgetService::class),
			agentVersionService: $this->createMock(AgentVersionService::class),
			skillVersionService: $this->createMock(SkillVersionService::class),
		);
	}//end service()

	/**
	 * Call a private method.
	 *
	 * @param WebhookAgentRunService $service The service.
	 * @param string                 $method  The method.
	 * @param mixed                  ...$args The arguments.
	 *
	 * @return mixed
	 */
	private function call(WebhookAgentRunService $service, string $method, mixed ...$args): mixed {
		return (new ReflectionMethod($service, $method))->invoke($service, ...$args);
	}//end call()

	/**
	 * A payload that cannot be encoded reaches the agent, and storage, as an empty object.
	 *
	 * @return void
	 */
	public function testAnUnencodablePayloadIsAnEmptyObject(): void {
		$service = $this->service(redact: static fn (string $t): string => $t);
		$context = ['payload' => ['bad' => "\xB1\x31"]];

		$this->assertSame("Webhook payload:\n{}", $this->call($service, 'buildPrompt', $context));
		$this->assertSame([], $this->call($service, 'redactedPayload', $context));
	}//end testAnUnencodablePayloadIsAnEmptyObject()

	/**
	 * A redaction that leaves no valid JSON is stored as the redacted text itself.
	 *
	 * @return void
	 */
	public function testABrokenRedactionIsStoredAsText(): void {
		$service = $this->service(redact: static fn (string $t): string => '[REDACTED]' . $t);

		$this->assertSame(['_redacted' => '[REDACTED]{"a":1}'], $this->call($service, 'redactedPayload', ['payload' => ['a' => 1]]));
	}//end testABrokenRedactionIsStoredAsText()

	/**
	 * An empty agent id resolves to no agent without a lookup.
	 *
	 * @return void
	 */
	public function testAnEmptyAgentIdResolvesToNothing(): void {
		$agents = $this->createMock(AgentMapper::class);
		$agents->expects($this->never())->method($this->anything());

		$this->assertNull($this->call($this->service(redact: static fn (string $t): string => $t, agents: $agents), 'resolveAgent', ''));
	}//end testAnEmptyAgentIdResolvesToNothing()
}//end class
