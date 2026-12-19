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
	 * Constructor.
	 *
	 * @param LoggerInterface|null $logger Where failures and deprecated-path use are logged; none when null.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function __construct(
		private readonly ?LoggerInterface $logger = null,
	) {
	}//end __construct()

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

		return $this->uuidsRefusal(uuids: $uuids);
	}//end bulkRefusal()

	/**
	 * Why a bulk request's uuid list is refused, or null when it is a list of 1 to
	 * BULK_LIMIT non-empty strings.
	 *
	 * @param mixed $uuids The requested uuids.
	 *
	 * @return string|null The refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	private function uuidsRefusal(mixed $uuids): ?string {
		if (is_array($uuids) === false || $this->isBulkSize(count: count($uuids)) === false) {
			return 'uuids must name 1 to ' . self::BULK_LIMIT . ' sessions';
		}

		if ($this->allNonEmptyStrings(values: $uuids) === false) {
			return 'uuids must be non-empty strings';
		}

		return null;
	}//end uuidsRefusal()

	/**
	 * Whether a bulk request names 1 to BULK_LIMIT sessions.
	 *
	 * @param int $count How many it names.
	 *
	 * @return bool True when the count is allowed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	private function isBulkSize(int $count): bool {
		return $count >= 1 && $count <= self::BULK_LIMIT;
	}//end isBulkSize()

	/**
	 * Whether every value in a list is a string with more than whitespace.
	 *
	 * @param array<int|string, mixed> $values The values.
	 *
	 * @return bool True when all are non-empty strings.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	private function allNonEmptyStrings(array $values): bool {
		foreach ($values as $value) {
			if (is_string($value) === false || trim($value) === '') {
				return false;
			}
		}

		return true;
	}//end allNonEmptyStrings()

	/**
	 * Log a failed request and answer 500 with the error's message.
	 *
	 * @param Exception                         $error    What went wrong.
	 * @param array{log: string, public: string} $messages The log line, and the `error` the caller is shown.
	 *
	 * @return JSONResponse The 500 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function failure(Exception $error, array $messages): JSONResponse {
		$this->logger?->error(
			message: $messages['log'],
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'error' => $error->getMessage(),
				'trace' => $error->getTraceAsString(),
			]
		);

		return new JSONResponse(data: ['error' => $messages['public'], 'message' => $error->getMessage()], statusCode: 500);
	}//end failure()

	/**
	 * Record use of the deprecated /api/conversations alias, once for every endpoint,
	 * so its retirement can be decided on this signal.
	 *
	 * @param string $path The request path.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function logDeprecatedPath(string $path): void {
		if (str_contains($path, '/api/conversations') === false) {
			return;
		}

		$this->logger?->info(
			message: '[SessionController] deprecated /api/conversations path used',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'path' => $path,
				'replacement' => str_replace('/api/conversations', '/api/sessions', $path),
			]
		);
	}//end logDeprecatedPath()
}//end class
