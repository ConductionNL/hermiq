<?php

/**
 * A runner's destination is judged by the shared egress policy.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-agent-internet-access-is-governed-at-two-layers-by-one-allowed-url-policy
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Kernel\Contracts\ForgeEgressPolicyInterface;
use OCA\Hermiq\Kernel\Contracts\GovernedMcpEndpointInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchEgressGuardInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchSettingsHandlerInterface;
use OCA\Hermiq\Service\Llm\EgressVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The forge is refused unless the run's agent holds a grant, and every other
 * destination is judged by the guard with the admin's lists and the governance
 * origin flag.
 */
#[CoversClass(EgressVerdict::class)]
final class EgressVerdictTest extends TestCase {

	/**
	 * The shared egress guard.
	 *
	 * @var WebResearchEgressGuardInterface&MockObject
	 */
	private WebResearchEgressGuardInterface $guard;

	/**
	 * The settings handler.
	 *
	 * @var WebResearchSettingsHandlerInterface&MockObject
	 */
	private WebResearchSettingsHandlerInterface $settings;

	/**
	 * The governed MCP endpoint matcher.
	 *
	 * @var GovernedMcpEndpointInterface&MockObject
	 */
	private GovernedMcpEndpointInterface $endpoint;

	/**
	 * The forge policy.
	 *
	 * @var ForgeEgressPolicyInterface&MockObject
	 */
	private ForgeEgressPolicyInterface $forge;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->guard    = $this->createMock(type: WebResearchEgressGuardInterface::class);
		$this->settings = $this->createMock(type: WebResearchSettingsHandlerInterface::class);
		$this->endpoint = $this->createMock(type: GovernedMcpEndpointInterface::class);
		$this->forge    = $this->createMock(type: ForgeEgressPolicyInterface::class);
	}//end setUp()

	/**
	 * Build the verdict under test.
	 *
	 * @return EgressVerdict
	 */
	private function verdict(): EgressVerdict {
		return new EgressVerdict(
			guard: $this->guard,
			settingsHandler: $this->settings,
			mcpEndpoint: $this->endpoint,
			forgePolicy: $this->forge
		);
	}//end verdict()

	/**
	 * The forge is refused with a policy code when the agent holds no grant.
	 *
	 * @return void
	 */
	public function testForgeIsRefusedWithoutAGrant(): void {
		$this->forge->method('isForgeHost')->willReturn(true);
		$this->forge->method('permits')->willReturn(false);

		$refusal = $this->verdict()->forgeRefusal(host: 'git.example.org', agentId: 'agent-1');

		self::assertFalse(condition: $refusal['allowed']);
		self::assertSame(expected: 'egress_denied', actual: $refusal['code']);
	}//end testForgeIsRefusedWithoutAGrant()

	/**
	 * A granted forge run, and a destination that is not the forge, are not refused.
	 *
	 * @return void
	 */
	public function testForgeIsNotRefusedWithAGrantOrForOtherHosts(): void {
		$this->forge->method('isForgeHost')->willReturnCallback(callback: static fn (string $host): bool => $host === 'git.example.org');
		$this->forge->method('permits')->willReturn(true);

		self::assertNull(actual: $this->verdict()->forgeRefusal(host: 'git.example.org', agentId: 'agent-1'));
		self::assertNull(actual: $this->verdict()->forgeRefusal(host: 'example.org', agentId: 'agent-1'));
	}//end testForgeIsNotRefusedWithAGrantOrForOtherHosts()

	/**
	 * The guard is asked about the destination with the admin's lists and the
	 * governance flag, and its verdict is passed on as allowed, code and message.
	 *
	 * @return void
	 */
	public function testPolicyPassesTheAdminListsToTheGuard(): void {
		$this->endpoint->method('matches')->with('nextcloud', 80)->willReturn(true);
		$this->settings->method('getWebResearchSettingsOnly')->willReturn(
			['fetchAllowlist' => ['a.example'], 'fetchDenylist' => ['b.example'], 'allowInsecureHttp' => 1]
		);
		$this->guard->expects($this->once())
			->method('assertSafe')
			->with(
				'https://nextcloud:80/',
				true,
				['a.example'],
				['b.example'],
				true
			)
			->willReturn(['allowed' => true, 'code' => 'ok', 'message' => 'fine', 'extra' => 'dropped']);

		self::assertSame(
			expected: ['allowed' => true, 'code' => 'ok', 'message' => 'fine'],
			actual: $this->verdict()->policy(host: 'nextcloud', port: 80)
		);
	}//end testPolicyPassesTheAdminListsToTheGuard()

	/**
	 * Missing settings give empty lists and no insecure http.
	 *
	 * @return void
	 */
	public function testPolicyDefaultsToEmptyListsAndSecureHttp(): void {
		$this->endpoint->method('matches')->willReturn(false);
		$this->settings->method('getWebResearchSettingsOnly')->willReturn([]);
		$this->guard->expects($this->once())
			->method('assertSafe')
			->with('https://evil.example:443/', false, [], [], false)
			->willReturn(['allowed' => false, 'code' => 'blocked', 'message' => 'no']);

		self::assertSame(
			expected: ['allowed' => false, 'code' => 'blocked', 'message' => 'no'],
			actual: $this->verdict()->policy(host: 'evil.example', port: 443)
		);
	}//end testPolicyDefaultsToEmptyListsAndSecureHttp()
}//end class
