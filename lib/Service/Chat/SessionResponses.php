<?php

/**
 * Hermiq: The standard error responses of the session endpoints.
 *
 * Split out of SessionController, which keeps the routes and their order of checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use Exception;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;

/**
 * The standard error responses of the session endpoints.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class SessionResponses {
	/**
	 * Constructor.
	 *
	 * @param LoggerInterface|null $logger Logs the failures failure() answers; null logs nothing.
	 */
	public function __construct(
		private readonly ?LoggerInterface $logger=null,
	) {
	}//end __construct()

	/**
	 * The 404 "conversation not found" response.
	 *
	 * @return JSONResponse 404 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function notFoundResponse(): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'Conversation not found',
				'message' => 'The requested conversation does not exist',
			],
			statusCode: 404
		);
	}//end notFoundResponse()

	/**
	 * The 403 "access denied" response.
	 *
	 * @param string $action The refused action (for the message).
	 *
	 * @return JSONResponse 403 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function accessDeniedResponse(string $action): JSONResponse {
		$message = 'You do not have access to this conversation';
		if ($action !== 'access') {
			$message = 'You do not have permission to ' . $action . ' this conversation';
		}

		return new JSONResponse(
			data: [
				'error' => 'Access denied',
				'message' => $message,
			],
			statusCode: 403
		);
	}//end accessDeniedResponse()

	/**
	 * A JSON error response: `{error, message}` with the given status.
	 *
	 * @param string $error      The short error.
	 * @param string $message    The detail.
	 * @param int    $statusCode The HTTP status.
	 *
	 * @return JSONResponse The error response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function error(string $error, string $message, int $statusCode): JSONResponse {
		return new JSONResponse(data: ['error' => $error, 'message' => $message], statusCode: $statusCode);
	}//end error()

	/**
	 * Log a failed session action and answer it with a 500 `{error, message}`.
	 *
	 * @param string    $action What failed, for example "update conversation".
	 * @param string    $uuid   The conversation UUID.
	 * @param Exception $error  The failure.
	 *
	 * @return JSONResponse The 500 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function failure(string $action, string $uuid, Exception $error): JSONResponse {
		$this->logger?->error(
			message: '[SessionController] Failed to ' . $action,
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'uuid' => $uuid,
				'error' => $error->getMessage(),
				'trace' => $error->getTraceAsString(),
			]
		);

		return $this->error(error: 'Failed to ' . $action, message: $error->getMessage(), statusCode: 500);
	}//end failure()

	/**
	 * The HTTP status a failed write answers with.
	 *
	 * An exception that carries a 4xx code (401 from requireUserId(), a 403 refusal,
	 * a 422 validation failure) keeps it, so the client can tell "you may not" and
	 * "this input is wrong" from a server fault. Anything else is a 500.
	 *
	 * @param Exception $error The failure.
	 *
	 * @return int The status code.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function failureStatus(Exception $error): int {
		$code = (int)$error->getCode();
		if ($code >= 400 && $code < 500) {
			return $code;
		}

		return 500;
	}//end failureStatus()

	/**
	 * The refusal for a link removal that cannot be attempted, or null when it can.
	 *
	 * @param array{type: string, id: string} $scope          The link the request names.
	 * @param bool                            $linksAvailable Whether the session-links service is wired.
	 *
	 * @return JSONResponse|null 400 without type or id, 503 without the service; null otherwise.
	 *
	 * @spec openspec/specs/session-entity-links/spec.md
	 */
	public function linkRemovalRefusal(array $scope, bool $linksAvailable): ?JSONResponse {
		if ($scope['type'] === '' || $scope['id'] === '') {
			return new JSONResponse(
				data: ['error' => 'Bad request', 'message' => 'Name the link to remove with type and id.'],
				statusCode: 400
			);
		}

		if ($linksAvailable === false) {
			return new JSONResponse(
				data: ['error' => 'Unavailable', 'message' => 'Session links are not available.'],
				statusCode: 503
			);
		}

		return null;
	}//end linkRemovalRefusal()
}//end class
