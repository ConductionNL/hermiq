<?php

/**
 * Hermiq AssistantPromptController.
 *
 * The prompt library: read by anybody who may use the assistant, written only by
 * somebody the action matrix permits (ADR-023). Reading is open because the surface
 * that offers the prompts needs them; writing is gated because the prompt is what
 * the model is told, and what the model is told is not an ordinary user's to change.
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
 * @spec openspec/specs/ai-feature-admin-surface/spec.md#requirement-the-prompts-the-assistant-offers-must-be-administered-objects
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AssistantPromptLibraryInterface;
use OCA\Hermiq\Service\Assistant\AssistantPromptRefusedException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Read, administer and switch off the assistant's prompts.
 *
 * @spec openspec/specs/ai-feature-admin-surface/spec.md#requirement-disabling-every-prompt-must-be-one-recorded-act
 *
 * @psalm-api Called by Nextcloud's router, so psalm sees no caller of its public methods.
 */
class AssistantPromptController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request object.
	 * @param AssistantPromptLibraryInterface $library The prompt library.
	 * @param ActionAuthServiceInterface $actionAuth The ADR-023 action-authorization service.
	 * @param IUserSession $userSession Resolves the requesting user.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		IRequest $request,
		private readonly AssistantPromptLibraryInterface $library,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * The library, in the administrator's order. With a `scope` parameter, only the
	 * prompts offered on that record type, which is what a case surface asks for.
	 *
	 * @return JSONResponse The prompts.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/ai-feature-admin-surface/spec.md#scenario-order-is-the-administrators
	 *
	 * @no-admin-idor-exempt Shared, caller-independent prompt library read through OpenRegister (RBAC on); scope only filters it.
	 */
	public function index(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(['error' => 'Unauthenticated'], Http::STATUS_UNAUTHORIZED);
		}

		$scope = $this->scopeParam();

		try {
			$prompts = null;
			if ($scope !== null) {
				$prompts = $this->library->forScope(usageScope: $scope);
			}

			if ($prompts === null) {
				$prompts = $this->library->all();
			}
		} catch (Throwable $e) {
			$this->logger->error('Hermiq prompt library read failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Could not read the prompt library'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse(['results' => $prompts, 'total' => count($prompts)]);
	}//end index()

	/**
	 * Create or update one prompt (action-auth-gated).
	 *
	 * @param string|null $id The prompt uuid, absent when creating.
	 *
	 * @return JSONResponse The stored prompt.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/ai-feature-admin-surface/spec.md#scenario-the-text-that-will-be-sent-is-the-text-on-screen
	 */
	public function save(?string $id = null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'Unauthenticated'], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->actionAuth->requireAction(user: $user, action: 'assistantprompt.administer');
		} catch (OCSForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}

		return $this->store(id: $id, payload: $this->payload());
	}//end save()

	/**
	 * The prompt fields the request carries, absent ones left out.
	 *
	 * @return array<string, mixed> The fields to store.
	 */
	private function payload(): array {
		$payload = [];
		foreach (['label', 'prompt', 'usageScope', 'order', 'enabled'] as $field) {
			$value = $this->request->getParam($field);
			if ($value !== null) {
				$payload[$field] = $value;
			}
		}

		return $payload;
	}//end payload()

	/**
	 * Store one prompt and answer with it, or with the refusal or failure.
	 *
	 * @param string|null          $id      The prompt uuid, absent when creating.
	 * @param array<string, mixed> $payload The fields to store.
	 *
	 * @return JSONResponse The stored prompt, the refusal's status, or 500.
	 */
	private function store(?string $id, array $payload): JSONResponse {
		try {
			return new JSONResponse($this->library->upsert(id: $id, payload: $payload));
		} catch (AssistantPromptRefusedException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->httpStatus);
		} catch (Throwable $e) {
			$this->logger->error('Hermiq prompt save failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Could not save the prompt'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}//end store()

	/**
	 * Disable every prompt, wholesale or within one scope, in one act
	 * (action-auth-gated). There is deliberately no counterpart: re-enabling is per
	 * prompt, through `save()`.
	 *
	 * @return JSONResponse How many were switched off.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/ai-feature-admin-surface/spec.md#scenario-everything-stops-in-one-act
	 */
	public function disableAll(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'Unauthenticated'], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->actionAuth->requireAction(user: $user, action: 'assistantprompt.disable-all');
		} catch (OCSForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}

		$usageScope = $this->scopeParam();

		try {
			$disabled = $this->library->disableAll(usageScope: $usageScope, actor: $user->getUID());
		} catch (Throwable $e) {
			$this->logger->error('Hermiq prompt disable-all failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Could not disable the prompts'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse(['disabled' => $disabled, 'scope' => ($usageScope ?? '*')]);
	}//end disableAll()

	/**
	 * The trimmed `scope` request parameter, or null when absent or blank.
	 *
	 * @return string|null The usage scope.
	 */
	private function scopeParam(): ?string {
		$scope = $this->request->getParam('scope');
		if (is_string($scope) === true && trim($scope) !== '') {
			return trim($scope);
		}

		return null;

	}//end scopeParam()
}//end class
