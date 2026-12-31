<?php

/**
 * Hermiq: switch an agent off and on from its page (agents-switch-off-and-stop).
 *
 * GET answers the switch state, whether the caller may switch, and how many
 * schedules the agent has (the delete confirmation names them). POST switches.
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
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\AgentAvailabilityServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;

/**
 * The availability endpoint of one agent.
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
 *
 * @psalm-api Called by Nextcloud's router, so psalm sees no caller of its public methods.
 */
class AgentAvailabilityController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest                 $request      The request.
	 * @param AgentAvailabilityServiceInterface $availability The switch.
	 * @param IUserSession             $userSession  The signed-in person.
	 */
	public function __construct(
		IRequest $request,
		private readonly AgentAvailabilityServiceInterface $availability,
		private readonly IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The switch state of an agent the caller may read.
	 *
	 * @param string $id The agent.
	 *
	 * @return JSONResponse The state, 404 when the caller may not read the agent.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-deleting-an-agent-removes-its-schedules-req-agoff-004
	 *
	 * @no-admin-idor-exempt AgentAvailabilityService::readableAgent answers null (404) unless the caller may read or modify the agent.
	 */
	#[NoAdminRequired]
	public function show(string $id): JSONResponse {
		$uid = (string)($this->userSession->getUser()?->getUID() ?? '');
		$agent = $this->availability->readableAgent($id, $uid);
		if ($agent === null) {
			return new JSONResponse(['error' => 'Agent not found'], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(
			$this->shape(agent: $agent) + [
				'canSwitch' => $this->availability->mayModify(agent: $agent, uid: $uid),
				'scheduleCount' => $this->availability->scheduleCount($id),
			]
		);
	}//end show()

	/**
	 * Switch the agent off or on. Body: `active` and, to switch off, `reason`.
	 *
	 * @param string $id The agent.
	 *
	 * @return JSONResponse The new state, or 400, 403 or 404.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	#[NoAdminRequired]
	public function update(string $id): JSONResponse {
		try {
			$agent = $this->availability->switchAgent(
				$id,
				$this->asksToSwitchOn(),
				$this->askedReason(),
				$this->currentUid()
			);
		} catch (RuntimeException $e) {
			return $this->failure(e: $e);
		}

		return new JSONResponse($this->shape(agent: $agent));
	}//end update()

	/**
	 * The signed-in user's id, or an empty string.
	 *
	 * @return string The uid.
	 */
	private function currentUid(): string {
		return (string)($this->userSession->getUser()?->getUID() ?? '');
	}//end currentUid()

	/**
	 * Whether the request asks to switch the agent on.
	 *
	 * @return bool True for a truthy "active" parameter.
	 */
	private function asksToSwitchOn(): bool {
		$active = $this->request->getParam('active');

		return in_array($active, [true, 'true', '1', 1], true);
	}//end asksToSwitchOn()

	/**
	 * The reason the request gives, or an empty string.
	 *
	 * @return string The reason.
	 */
	private function askedReason(): string {
		return (string)($this->request->getParam('reason') ?? '');
	}//end askedReason()

	/**
	 * The error response for a refused switch: 400, 403 or 404, else 500.
	 *
	 * @param RuntimeException $e The refusal.
	 *
	 * @return JSONResponse The error response.
	 */
	private function failure(RuntimeException $e): JSONResponse {
		$status = (int)$e->getCode();
		if (in_array($status, [Http::STATUS_BAD_REQUEST, Http::STATUS_FORBIDDEN, Http::STATUS_NOT_FOUND], true) === false) {
			$status = Http::STATUS_INTERNAL_SERVER_ERROR;
		}

		return new JSONResponse(['error' => $e->getMessage()], $status);
	}//end failure()

	/**
	 * The switch state as the page reads it.
	 *
	 * @param ObjectEntity $agent The agent.
	 *
	 * @return array<string, mixed> The state.
	 */
	private function shape(ObjectEntity $agent): array {
		$data = $agent->getObject();

		return [
			'active' => (($data['active'] ?? true) !== false),
			'changedBy' => ($data['availabilityChangedBy'] ?? null),
			'changedAt' => ($data['availabilityChangedAt'] ?? null),
			'reason' => ($data['availabilityReason'] ?? null),
		];
	}//end shape()

}//end class
