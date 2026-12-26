<?php

/**
 * Hermiq EgressVerdict
 *
 * The policy half of the governed egress Policy Decision Point: whether a
 * runner may open a tunnel to a host:port, once its per-run token is verified.
 * The verdict comes from `WebResearchEgressGuard::assertSafe()`, the same policy
 * source `hermiq.webFetch` uses, so there is one allowlist and no drift. The
 * forge host is reachable only for an agent that holds a grant for a tool that
 * needs it. Default action is DENY.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-agent-internet-access-is-governed-at-two-layers-by-one-allowed-url-policy
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

use OCA\Hermiq\Kernel\Contracts\ForgeEgressPolicyInterface;
use OCA\Hermiq\Kernel\Contracts\GovernedMcpEndpointInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchEgressGuardInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchSettingsHandlerInterface;

/**
 * Judges a runner's requested destination against the shared egress policy.
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-agent-internet-access-is-governed-at-two-layers-by-one-allowed-url-policy
 */
class EgressVerdict {

	/**
	 * Constructor.
	 *
	 * @param WebResearchEgressGuardInterface     $guard           THE shared egress policy source.
	 * @param WebResearchSettingsHandlerInterface $settingsHandler Reads the allowlist, denylist and insecure-http flag.
	 * @param GovernedMcpEndpointInterface        $mcpEndpoint     Recognises Hermiq's own governed MCP endpoint.
	 * @param ForgeEgressPolicyInterface          $forgePolicy     The per-run rule for the forge host.
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-agent-internet-access-is-governed-at-two-layers-by-one-allowed-url-policy
	 */
	public function __construct(
		private readonly WebResearchEgressGuardInterface $guard,
		private readonly WebResearchSettingsHandlerInterface $settingsHandler,
		private readonly GovernedMcpEndpointInterface $mcpEndpoint,
		private readonly ForgeEgressPolicyInterface $forgePolicy,
	) {
	}//end __construct()

	/**
	 * The policy denial for the forge, when the destination is the forge and the run's
	 * agent holds no grant for a tool that needs it; null otherwise.
	 *
	 * Hermiq-runner-git-capability: the forge is reachable only for a run whose
	 * agent holds a resolving grant for a tool that needs it, decided from the
	 * run's own token binding. A denial is a policy code, never a timeout.
	 *
	 * @param string $host    The destination host.
	 * @param string $agentId The agent the run's token is bound to.
	 *
	 * @return array{allowed: bool, code: string, message: string}|null
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-agent-internet-access-is-governed-at-two-layers-by-one-allowed-url-policy
	 */
	public function forgeRefusal(string $host, string $agentId): ?array {
		if ($this->forgePolicy->isForgeHost(host: $host) === false
			|| $this->forgePolicy->permits(agentId: $agentId) === true
		) {
			return null;
		}

		return [
			'allowed' => false,
			'code' => 'egress_denied',
			'message' => 'This run holds no grant for a workspace tool that needs the forge.',
		];
	}//end forgeRefusal()

	/**
	 * The shared policy's verdict on a destination.
	 *
	 * @param string $host The destination host.
	 * @param int    $port The destination port.
	 *
	 * @return array{allowed: mixed, code: mixed, message: mixed}
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-agent-internet-access-is-governed-at-two-layers-by-one-allowed-url-policy
	 */
	public function policy(string $host, int $port): array {
		// The ONE destination this policy cannot judge: Hermiq's own governed MCP
		// endpoint. The runner reaches its governance through this same proxy, and
		// on a container deployment that endpoint is deliberately a private address
		// (`mcp_run_base_url`, e.g. `http://nextcloud`) — which the SSRF guard
		// blocks, correctly, for every destination the MODEL names. This one is not
		// named by the model: it is set by the admin and it is the very authority
		// that hands out the tool grants. It is admitted at the same trust tier the
		// guard already has for the admin-configured search endpoint, on an EXACT
		// host:port match, and `webFetch` is untouched — it calls the guard with its
		// own arguments and never with this flag.
		$verdict = $this->judge(host: $host, port: $port);

		return [
			'allowed' => $verdict['allowed'],
			'code' => $verdict['code'],
			'message' => $verdict['message'],
		];
	}//end policy()

	/**
	 * The guard's verdict on a destination under the admin's fetch lists.
	 *
	 * @param string $host The destination host.
	 * @param int    $port The destination port.
	 *
	 * @return array<string, mixed> The guard's verdict.
	 */
	private function judge(string $host, int $port): array {
		$isGovernanceOrigin = $this->mcpEndpoint->matches(host: $host, port: $port);
		$config = $this->settingsHandler->getWebResearchSettingsOnly();

		return $this->guard->assertSafe(
			url: 'https://' . $host . ':' . $port . '/',
			isAdminConfiguredEndpoint: $isGovernanceOrigin,
			allowlist: (array)($config['fetchAllowlist'] ?? []),
			denylist: (array)($config['fetchDenylist'] ?? []),
			allowInsecureHttp: (bool)($config['allowInsecureHttp'] ?? false)
		);

	}//end judge()
}//end class
