<?php

/**
 * Hermiq HandoffRecords
 *
 * The OpenRegister reads and writes of the Handoff schema. Handoffs are read
 * and written without RBAC or multitenancy: they are system records of work an
 * agent waits on, closed by flows, webhooks and remote agents that have no
 * session.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Handoff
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
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Handoff;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Creates, finds, lists and stores handoff objects.
 *
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
 */
class HandoffRecords {

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object service.
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * Create a handoff.
	 *
	 * @param array<string, mixed> $data The handoff.
	 *
	 * @return ObjectEntity The saved handoff.
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
	 */
	public function create(array $data): ObjectEntity {
		return $this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: HandoffService::REGISTER_SLUG, schema: HandoffService::SCHEMA_SLUG)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end create()

	/**
	 * One handoff by id, or null when there is none.
	 *
	 * @param string $handoffId The handoff's uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
	 */
	public function find(string $handoffId): ?ObjectEntity {
		try {
			return $this->objectService->find(
				id: $handoffId,
				options: new ObjectFindOptions(register: HandoffService::REGISTER_SLUG, schema: HandoffService::SCHEMA_SLUG),
				_rbac: false,
				_multitenancy: false
			);
		} catch (DoesNotExistException) {
			// OpenRegister answers an unknown id with this exception as well as with null.
			return null;
		}
	}//end find()

	/**
	 * The handoffs matching filters.
	 *
	 * @param array<string, mixed> $filters The field filters.
	 * @param int                  $limit   The most to answer.
	 *
	 * @return array<int, mixed> The found objects (callers keep only ObjectEntity items).
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
	 */
	public function matching(array $filters, int $limit): array {
		return $this->objectService->setRegister(HandoffService::REGISTER_SLUG)->setSchema(HandoffService::SCHEMA_SLUG)->findAll(
			config: ['filters' => $filters, 'limit' => $limit],
			_rbac: false,
			_multitenancy: false
		);
	}//end matching()

	/**
	 * Save a handoff with every field carried forward.
	 *
	 * @param string               $handoffId The handoff's uuid.
	 * @param array<string, mixed> $handoff   The whole handoff.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
	 */
	public function store(string $handoffId, array $handoff): void {
		$this->objectService->saveObject(
			object: $handoff,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: HandoffService::REGISTER_SLUG, schema: HandoffService::SCHEMA_SLUG),
				uuid: $handoffId
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end store()
}//end class
