<?php

/**
 * Hermiq SessionResponses.
 *
 * Error responses and request validation of the session controller.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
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
 * @spec openspec/specs/session-surface/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use Exception;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;

/**
 * Builds the session controller's refusals.
 *
 * @spec openspec/specs/session-surface/spec.md
 */
final class SessionResponses {

	/**
	 * The actions a bulk request may name.
	 *
	 * @var array<int, string>
	 */
	private const BULK_ACTIONS = ['archive', 'restore', 'delete'];

	/**
	 * The most sessions one bulk request may name.
	 *
	 * @var int
	 */
	private const BULK_LIMIT = 100;

	/**
	 * The 404 "conversation not found" response.
	 *
	 * @return JSONResponse 404 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function notFound(): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'Conversation not found',
				'message' => 'The requested conversation does not exist',
			],
			statusCode: 404
		);
	}//end notFound()

	/**
	 * The 403 "access denied" response.
	 *
	 * @param string $action The refused action (for the message).
	 *
	 * @return JSONResponse 403 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function accessDenied(string $action): JSONResponse {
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
	}//end accessDenied()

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
	 * Why a bulk request cannot run, or null when it can.
	 *
	 * @param mixed $action The requested action.
	 * @param mixed $uuids  The requested uuids.
	 *
	 * @return string|null The refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	public function bulkRefusal(mixed $action, mixed $uuids): ?string {
		if (in_array($action, self::BULK_ACTIONS, true) === false) {
			return 'action must be one of: ' . implode(', ', self::BULK_ACTIONS);
		}

		if (is_array($uuids) === false || $uuids === [] || count($uuids) > self::BULK_LIMIT) {
			return 'uuids must name 1 to ' . self::BULK_LIMIT . ' sessions';
		}

		foreach ($uuids as $uuid) {
			if (is_string($uuid) === false || trim($uuid) === '') {
				return 'uuids must be non-empty strings';
			}
		}

		return null;
	}//end bulkRefusal()

	/**
	 * Log a failed request and answer 500 with the error's message.
	 *
	 * @param LoggerInterface $logger      Where the failure is logged.
	 * @param Exception       $error       What went wrong.
	 * @param string          $logMessage  The log line.
	 * @param string          $publicError The `error` the caller is shown.
	 *
	 * @return JSONResponse The 500 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function failure(LoggerInterface $logger, Exception $error, string $logMessage, string $publicError): JSONResponse {
		$logger->error(
			message: $logMessage,
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'error' => $error->getMessage(),
				'trace' => $error->getTraceAsString(),
			]
		);

		return new JSONResponse(
			data: [
				'error' => $publicError,
				'message' => $error->getMessage(),
			],
			statusCode: 500
		);
	}//end failure()
}//end class
