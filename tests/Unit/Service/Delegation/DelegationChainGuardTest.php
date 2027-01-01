<?php

/**
 * DelegationChainGuard: self and cycle refusal, the allowlist and the depth and fan-out bounds.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/sub-agent-delegation/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Delegation;

use OCA\Hermiq\Service\Delegation\DelegationChainGuard;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DelegationChainGuard::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DelegationContext::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DelegationFrame::class)]
class DelegationChainGuardTest extends TestCase {

	private DelegationContext $context;

	/**
	 * Stored app config values by key; a missing key answers the default the guard passes.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	protected function setUp(): void {
		$this->context = new DelegationContext();
		$this->config = [];
	}

	private function guard(): DelegationChainGuard {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default)
		);

		return new DelegationChainGuard(delegationContext: $this->context, appConfig: $appConfig);
	}

	/**
	 * @param array<int, string> $allowlist The delegation allowlist of the agent.
	 */
	private static function agent(array $allowlist): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject(['delegationAllowlist' => $allowlist]);

		return $entity;
	}

	private static function code(?array $refusal): ?string {
		return ($refusal['error']['code'] ?? null);
	}

	public function testAnAgentCannotDelegateToItself(): void {
		$refusal = $this->guard()->checkSelfAndCycle(callerAgentId: 'a-1', targetAgentId: 'a-1');

		self::assertSame('delegation_self', self::code($refusal));
		self::assertSame('Delegation refused: an agent cannot delegate to itself.', $refusal['error']['message']);
	}

	public function testATargetAlreadyInTheChainIsACycle(): void {
		$this->context->push(runId: 'r-1', agentId: 'a-1', organisation: 'org', anchor: null);
		$this->context->push(runId: 'r-2', agentId: 'a-2', organisation: 'org', anchor: null);

		self::assertSame('delegation_cycle', self::code($this->guard()->checkSelfAndCycle(callerAgentId: 'a-3', targetAgentId: 'a-1')));
	}

	public function testANewTargetOutsideTheChainPassesTheCycleCheck(): void {
		$this->context->push(runId: 'r-1', agentId: 'a-1', organisation: 'org', anchor: null);

		self::assertNull($this->guard()->checkSelfAndCycle(callerAgentId: 'a-2', targetAgentId: 'a-3'));
	}

	public function testATargetOnTheAllowlistPasses(): void {
		self::assertNull($this->guard()->checkAllowlist(callerAgent: self::agent(['a-9', 'a-3']), targetAgentId: 'a-3'));
	}

	public function testATargetOffTheAllowlistIsRefused(): void {
		$refusal = $this->guard()->checkAllowlist(callerAgent: self::agent(['a-9']), targetAgentId: 'a-3');

		self::assertSame('delegation_not_allowed', self::code($refusal));
	}

	public function testAnUnreadableCallerHasAnEmptyAllowlist(): void {
		self::assertSame('delegation_not_allowed', self::code($this->guard()->checkAllowlist(callerAgent: null, targetAgentId: 'a-3')));
	}

	public function testAnAgentWithoutAnAllowlistFieldMayDelegateToNobody(): void {
		$entity = new ObjectEntity();
		$entity->setObject(['name' => 'no list']);

		self::assertSame('delegation_not_allowed', self::code($this->guard()->checkAllowlist(callerAgent: $entity, targetAgentId: 'a-3')));
	}

	public function testTheFirstLevelIsWithinTheDefaultBounds(): void {
		self::assertNull($this->guard()->checkBounds(frame: null));
	}

	public function testTheDefaultDepthIsTwo(): void {
		$this->context->push(runId: 'r-1', agentId: 'a-1', organisation: 'org', anchor: null);
		$second = $this->context->push(runId: 'r-2', agentId: 'a-2', organisation: 'org', anchor: null);

		self::assertSame(2, $second->depth);
		$refusal = $this->guard()->checkBounds(frame: $second);

		self::assertSame('delegation_depth_exceeded', self::code($refusal));
		self::assertSame('Delegation refused: maximum delegation depth (2) reached.', $refusal['error']['message']);
	}

	public function testAConfiguredDepthRaisesTheBound(): void {
		$this->config['delegation.maxDepth'] = '3';
		$this->context->push(runId: 'r-1', agentId: 'a-1', organisation: 'org', anchor: null);
		$second = $this->context->push(runId: 'r-2', agentId: 'a-2', organisation: 'org', anchor: null);

		self::assertNull($this->guard()->checkBounds(frame: $second));
	}

	public function testTheDefaultFanOutIsThree(): void {
		$frame = $this->context->push(runId: 'r-1', agentId: 'a-1', organisation: 'org', anchor: null);
		$frame->fanOutCount = 3;
		$this->config['delegation.maxDepth'] = '5';

		$refusal = $this->guard()->checkBounds(frame: $frame);

		self::assertSame('delegation_fanout_exceeded', self::code($refusal));
		self::assertSame('Delegation refused: maximum delegation fan-out (3) per turn reached.', $refusal['error']['message']);
	}

	public function testPendingDelegationsCountTowardTheFanOut(): void {
		$frame = $this->context->push(runId: 'r-1', agentId: 'a-1', organisation: 'org', anchor: null);
		$frame->fanOutCount = 1;
		$this->config['delegation.maxDepth'] = '5';

		self::assertNull($this->guard()->checkBounds(frame: $frame, pending: 1));
		self::assertSame('delegation_fanout_exceeded', self::code($this->guard()->checkBounds(frame: $frame, pending: 2)));
	}

	public function testABoundBelowOneIsRaisedToOne(): void {
		$this->config['delegation.maxDepth'] = '0';
		$this->config['delegation.maxFanOut'] = '-4';

		self::assertNull($this->guard()->checkBounds(frame: null));
	}
}
