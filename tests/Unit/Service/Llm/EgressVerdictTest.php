<?php

/**
 * Hermiq EgressVerdict: the egress proxy's verdict on a destination.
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
 * The destination is judged under the admin's fetch lists, and only the governed MCP endpoint is trusted.
 */
#[CoversClass(\OCA\Hermiq\Service\Llm\EgressVerdict::class)]
class EgressVerdictTest extends TestCase {

	/**
	 * The verdict over the given doubles.
	 *
	 * @param WebResearchEgressGuardInterface&MockObject         $guard    The SSRF guard.
	 * @param array<string, mixed>                               $config   The web research settings.
	 * @param bool                                               $governed Whether the host is the governed MCP endpoint.
	 * @param ForgeEgressPolicyInterface&MockObject|null         $forge    The forge policy.
	 *
	 * @return EgressVerdict
	 */
	private function verdict(
		WebResearchEgressGuardInterface $guard,
		array $config=[],
		bool $governed=false,
		?ForgeEgressPolicyInterface $forge=null
	): EgressVerdict {
		$settings = $this->createStub(WebResearchSettingsHandlerInterface::class);
		$settings->method('getWebResearchSettingsOnly')->willReturn($config);
		$mcp = $this->createStub(GovernedMcpEndpointInterface::class);
		$mcp->method('matches')->willReturn($governed);

		return new EgressVerdict($guard, $settings, $mcp, ($forge ?? $this->createStub(ForgeEgressPolicyInterface::class)));
	}//end verdict()

	/**
	 * The guard is asked about the destination with the admin's lists and the HTTP opt-in.
	 *
	 * @return void
	 */
	public function testPolicyHandsTheAdminListsToTheGuard(): void {
		$guard = $this->createMock(WebResearchEgressGuardInterface::class);
		$guard->expects($this->once())
			->method('assertSafe')
			->with('https://example.org:8443/', false, ['good.example'], ['bad.example'], true)
			->willReturn(['allowed' => true, 'code' => 'ok', 'message' => '', 'extra' => 'dropped']);
		$verdict = $this->verdict(
			$guard,
			['fetchAllowlist' => ['good.example'], 'fetchDenylist' => ['bad.example'], 'allowInsecureHttp' => true]
		);

		$this->assertSame(
			['allowed' => true, 'code' => 'ok', 'message' => ''],
			$verdict->policy('example.org', 8443)
		);
	}//end testPolicyHandsTheAdminListsToTheGuard()

	/**
	 * The governed MCP endpoint is admitted as the admin-configured endpoint; absent settings mean empty lists and HTTPS only.
	 *
	 * @return void
	 */
	public function testPolicyMarksTheGovernedEndpointAndDefaultsTheLists(): void {
		$guard = $this->createMock(WebResearchEgressGuardInterface::class);
		$guard->expects($this->once())
			->method('assertSafe')
			->with('https://nextcloud:80/', true, [], [], false)
			->willReturn(['allowed' => false, 'code' => 'blocked', 'message' => 'No.']);

		$this->assertSame(
			['allowed' => false, 'code' => 'blocked', 'message' => 'No.'],
			$this->verdict($guard, [], true)->policy('nextcloud', 80)
		);
	}//end testPolicyMarksTheGovernedEndpointAndDefaultsTheLists()

	/**
	 * A forge host is refused for a run with no grant, and left alone otherwise.
	 *
	 * @return void
	 */
	public function testForgeRefusalNeedsAGrantForAForgeHost(): void {
		$forge = $this->createStub(ForgeEgressPolicyInterface::class);
		$forge->method('isForgeHost')->willReturnCallback(static fn (string $host): bool => $host === 'github.com');
		$forge->method('permits')->willReturnCallback(static fn (string $agentId): bool => $agentId === 'granted');
		$verdict = $this->verdict($this->createStub(WebResearchEgressGuardInterface::class), [], false, $forge);

		$refusal = $verdict->forgeRefusal('github.com', 'other');
		$this->assertFalse($refusal['allowed']);
		$this->assertSame('egress_denied', $refusal['code']);
		$this->assertNull($verdict->forgeRefusal('github.com', 'granted'));
		$this->assertNull($verdict->forgeRefusal('example.org', 'other'));
	}//end testForgeRefusalNeedsAGrantForAForgeHost()
}//end class
