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

/**
 * The standard error responses of the session endpoints.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class SessionResponses {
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
}//end class
