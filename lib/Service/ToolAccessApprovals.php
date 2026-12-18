<?php

/**
 * Hermiq ToolAccessApprovals.
 *
 * Reads an agent's pending tool-access requests as the generic approvals the
 * chat shows, plus the two small record helpers they share with
 * ToolAccessRequestService. Split out of that class to keep it within the
 * method-count limit.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Pending tool-access requests as approvals.
 *
 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
 */
class ToolAccessApprovals {

	/**
	 * App name reported for OpenRegister's own unprefixed tools.
	 *
	 * @var string
	 */
	public const CORE_TOOL_APP = 'openregister';

	/**
	 * Register holding the request records.
	 *
	 * @var string
	 */
	public const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for a raised request.
	 *
	 * @var string
	 */
	public const REQUEST_SCHEMA = 'ToolAccessRequest';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's object service lazily.
	 * @param LoggerInterface    $logger    PSR logger.
	 *
	 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The agent as a record, empty when it cannot be read.
	 *
	 * @param string $agentId The agent UUID.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
	 */
	public function agentRecord(string $agentId): array {
		try {
			$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
			$object = $objectService->find(id: $agentId, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: 'Agent'));
			if ($object === null) {
				return [];
			}

			return $this->asRecord(value: $object);
		} catch (Throwable $e) {
			return [];
		}
	}//end agentRecord()

	/**
	 * The agent's existing request for a tool, or null when there is none.
	 *
	 * @param string $agentId The agent UUID.
	 * @param string $toolId  The tool id.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
	 */
	public function requestFor(string $agentId, string $toolId): ?array {
		try {
			$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
			$results = $objectService->findAll([
				'filters' => [
					'register' => self::REGISTER_SLUG,
					'schema' => self::REQUEST_SCHEMA,
					'agentId' => $agentId,
					'toolId' => $toolId,
				],
			]);

			foreach ($results as $row) {
				return $this->asRecord(value: $row);
			}
		} catch (Throwable $e) {
			$this->logger->warning('[ToolAccessRequestService] request lookup failed: ' . $e->getMessage());
		}

		return null;
	}//end requestFor()

	/**
	 * Save a request record, system-owned; empty when it could not be saved.
	 *
	 * @param array<string, mixed> $data The request record.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
	 */
	public function saveRequest(array $data): array {
		try {
			$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
			// System path, system-owned: status, toolId, agentId and requestedBy are
			// admin-only through the object API, and OpenRegister admits an owner
			// before every rule, so the requester must not own the request.
			$saved = $objectService->saveObject(
				object: $data,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::REQUEST_SCHEMA),
					actor: new SaveActor(unowned: true)
				),
				_rbac: false
			);

			return $this->asRecord(value: $saved);
		} catch (Throwable $e) {
			$this->logger->error('[ToolAccessRequestService] could not save request: ' . $e->getMessage());

			return [];
		}
	}//end saveRequest()

	/**
	 * The agent's pending requests as approvals; a failure part-way is logged and
	 * keeps the approvals already collected.
	 *
	 * @param string $agentId The agent UUID.
	 *
	 * @return array<int, array<string, string>> The pending approvals.
	 *
	 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
	 */
	public function collectPendingApprovals(string $agentId): array {
		$out = [];
		try {
			foreach ($this->findPendingRequests(agentId: $agentId) as $row) {
				$approval = $this->pendingApproval(record: $this->asRecord(value: $row), agentId: $agentId);
				if ($approval !== null) {
					$out[] = $approval;
				}
			}
		} catch (Throwable $e) {
			$this->logPendingApprovalsFailure(error: $e);
		}

		return $out;

	}//end collectPendingApprovals()

	/**
	 * Read the agent's pending request records from OpenRegister.
	 *
	 * @param string $agentId The agent UUID.
	 *
	 * @return array<int, mixed> The request rows.
	 */
	private function findPendingRequests(string $agentId): array {
		try {
			$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
			return $objectService->findAll([
				'filters' => [
					'register' => self::REGISTER_SLUG,
					'schema' => self::REQUEST_SCHEMA,
					'agentId' => $agentId,
					'status' => 'pending',
				],
			]);
		} catch (Throwable $e) {
			$this->logPendingApprovalsFailure(error: $e);

			return [];
		}

	}//end findPendingRequests()

	/**
	 * One request record as an approval; a record without an id or a tool yields none.
	 *
	 * @param array<string, mixed> $record The request record.
	 * @param string $agentId The agent UUID.
	 *
	 * @return array<string, string>|null The approval, or null when the record is skipped.
	 */
	private function pendingApproval(array $record, string $agentId): ?array {
		if ($this->requestIdOf(record: $record) === '' || $this->requestToolOf(record: $record) === '') {
			return null;
		}

		return $this->approvalEntry(record: $record, agentId: $agentId);

	}//end pendingApproval()

	/**
	 * The approval the chat shows for one request record.
	 *
	 * @param array<string, mixed> $record The request record (with an id and a tool).
	 * @param string $agentId The agent UUID.
	 *
	 * @return array<string, string> The approval.
	 */
	private function approvalEntry(array $record, string $agentId): array {
		$id = $this->requestIdOf(record: $record);
		$toolId = $this->requestToolOf(record: $record);
		return [
			'id' => $id,
			'kind' => 'tool-access',
			// What the owner is deciding, in their words rather than the
			// model's: the tool's identity and reach are facts, the
			// reason beside them is agent-authored.
			'title' => $toolId,
			'toolId' => $toolId,
			'app' => $this->appOf(toolId: $toolId),
			'reach' => (string)($record['reach'] ?? 'read'),
			'reason' => (string)($record['reason'] ?? ''),
			'agentId' => $agentId,
			// The tool rides along, so the decision is about the tool shown.
			'resolveUrl' => $this->resolvePath(agentId: $agentId, requestId: $id) . '?toolId=' . rawurlencode($toolId),
		];

	}//end approvalEntry()

	/**
	 * The id of a request record, from the record or its `@self` metadata.
	 *
	 * @param array<string, mixed> $record The request record.
	 *
	 * @return string The id, or `''`.
	 */
	private function requestIdOf(array $record): string {
		return (string)($record['id'] ?? ($record['@self']['id'] ?? ''));

	}//end requestIdOf()

	/**
	 * The tool a request record asks for.
	 *
	 * @param array<string, mixed> $record The request record.
	 *
	 * @return string The tool id, or `''`.
	 */
	private function requestToolOf(array $record): string {
		return (string)($record['toolId'] ?? '');

	}//end requestToolOf()

	/**
	 * The path the owner posts a decision on one request to.
	 *
	 * @param string $agentId The agent UUID.
	 * @param string $requestId The request id.
	 *
	 * @return string The path.
	 */
	private function resolvePath(string $agentId, string $requestId): string {
		return '/index.php/apps/hermiq/api/agents/' . rawurlencode($agentId) . '/tool-access-requests/' . rawurlencode($requestId);

	}//end resolvePath()

	/**
	 * Log a failed pending approvals lookup.
	 *
	 * @param Throwable $error The failure.
	 *
	 * @return void
	 */
	private function logPendingApprovalsFailure(Throwable $error): void {
		$this->logger->warning(
			'[ToolAccessRequestService] pending approvals lookup failed: ' . $error->getMessage()
		);

	}//end logPendingApprovalsFailure()

	/**
	 * The app a tool id belongs to.
	 *
	 * @param string $toolId Dotted or underscored id.
	 *
	 * @return string App id, or '' when undeterminable.
	 *
	 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
	 */
	public function appOf(string $toolId): string {
		// ⚠️ Only a DOTTED id names its app. `pipelinq.lead.get` is app-prefixed;
		// `get_object` and `search_objects` are not — they are OpenRegister's own
		// unprefixed tools, and splitting them on `_` reported apps called "get",
		// "create", "update" and "delete" (five tools each, measured 2026-08-17).
		//
		// That lands in the one field meant to tell a model WHERE a capability
		// lives, so a wrong answer here is worse than no answer: an agent looking
		// for "which app handles objects" was being told "the get app".
		$position = strpos($toolId, '.');
		if ($position !== false && $position > 0) {
			return substr($toolId, 0, $position);
		}

		// An underscored id is the alias form of a dotted one, so the app is
		// recoverable only when the catalogue also carries the dotted id. It does
		// not for OpenRegister's core tools, which genuinely have no app segment —
		// they are the register/object surface itself.
		if (str_contains($toolId, '_') === true) {
			return self::CORE_TOOL_APP;
		}

		return '';
	}//end appOf()

	/**
	 * An OpenRegister result as a plain array, whichever shape it arrived in.
	 *
	 * `ObjectService` returns an `ObjectEntity` on some paths and an already-
	 * decoded array on others, and four call sites in this class were each
	 * open-coding the same `is_array(...) ? ... : ->jsonSerialize()` ternary. One
	 * helper, so a fifth caller cannot pick a fifth spelling — and so the
	 * question "what does this return" is answered once.
	 *
	 * @param mixed $value The object service result.
	 *
	 * @return array<string, mixed> The decoded record.
	 *
	 * @spec openspec/changes/archive/2026-11-12-tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md
	 */
	public function asRecord(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		if (is_object($value) === true && method_exists($value, 'jsonSerialize') === true) {
			return $value->jsonSerialize();
		}

		return [];
	}//end asRecord()
}//end class
