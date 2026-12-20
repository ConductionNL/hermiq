<?php

/**
 * Hermiq McpRunImpersonation.
 *
 * Runs a token-bound dispatch as the token's user.
 * Split out of `McpRunController` along its responsibilities.
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller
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
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Runs a token-bound dispatch as the token's user.
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
 */
class McpRunImpersonation {

	/**
	 * Constructor.
	 *
	 * @param IUserManager $userManager Resolves the token's user.
	 * @param IUserSession $userSession The session the user is set on for the dispatch.
	 */
	public function __construct(
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * Run `$work` with the token's user set on the session, restoring the prior
	 * user in a `finally`. This is the only place the run's user is impersonated,
	 * so OR RBAC on the tool dispatch applies to that user.
	 *
	 * @param string $userId The token's user UID.
	 * @param callable $work The dispatch to run as that user.
	 *
	 * @return Response The dispatch response.
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function run(string $userId, callable $work): Response {
		$user = null;
		if ($userId !== '') {
			$user = $this->userManager->get($userId);
		}

		if ($user === null) {
			// The token's user no longer exists — the run cannot be served.
			return new JSONResponse(['error' => 'run_not_active'], Http::STATUS_FORBIDDEN);
		}

		$prior = $this->userSession->getUser();
		$this->userSession->setUser($user);
		try {
			return $work();
		} finally {
			$this->userSession->setUser($prior);
		}

	}//end run()
}//end class
