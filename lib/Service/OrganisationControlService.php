<?php

/**
 * Hermiq OrganisationControlService.
 *
 * The write-path for the per-organisation kill-switch (EU AI Act Art. 14 stop
 * mechanism). It reads and toggles the durable `TenantControl` OpenRegister object
 * that halts every agent run for an organisation. All persistence flows through
 * OpenRegister's ObjectService single write-path (ADR-001, ADR-004), so the toggle is
 * tenant-scoped and auditable. The org-subadmin / instance-admin authorization lives
 * in OrganisationControlController; this service is the storage seam.
 *
 * This is a recognised ADR-031 imperative exception: a side-effecting governance
 * service, not a derived value or declarative lifecycle.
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
 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#5-kill-switch-toggle-endpoint
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Kernel\Contracts\OrganisationControlServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Reads and toggles the per-organisation kill-switch (TenantControl) via OpenRegister.
 *
 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#5-kill-switch-toggle-endpoint
 */
class OrganisationControlService implements OrganisationControlServiceInterface {

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for tenant-control (kill-switch) objects.
	 *
	 * @var string
	 */
	private const SCHEMA_SLUG = 'tenantcontrol';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write (single write-path).
	 * @param OrganisationHalts|null $halts Hermiq's halts in OpenRegister (organisation-capability-halt).
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ?OrganisationHalts $halts=null,
	) {
	}//end __construct()

	/**
	 * Get the TenantControl object for an organisation, if one exists.
	 *
	 * Matched by `ObjectEntity.organisation` (the tenant scope, an OpenRegister
	 * organisation UUID — the same value schedules carry) rather than a payload field.
	 * There is at most one control per organisation.
	 *
	 * @param string $organisation The organisation identifier (OpenRegister org UUID).
	 *
	 * @return ObjectEntity|null The control object, or null when none exists.
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	public function getForOrganisation(string $organisation): ObjectEntity|null {
		if ($organisation === '') {
			return null;
		}

		$objects = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::SCHEMA_SLUG)
			->findAll(config: [], _rbac: false, _multitenancy: false);

		foreach ($objects as $object) {
			if (($object instanceof ObjectEntity) === false) {
				continue;
			}

			if ((string)($object->getOrganisation() ?? '') === $organisation) {
				return $object;
			}
		}

		return null;
	}//end getForOrganisation()

	/**
	 * Engage or disengage the kill-switch for an organisation.
	 *
	 * Updates the existing TenantControl when present, otherwise creates one. The
	 * write goes through ObjectService so it is recorded in OpenRegister's hash-chained
	 * AuditTrail (ADR-004).
	 *
	 * @param string $organisation The organisation identifier.
	 * @param bool $engaged The new engaged state.
	 * @param string|null $reason Optional free-text reason for the change.
	 * @param string $actorUid The org-subadmin/instance-admin performing the toggle.
	 *
	 * @return ObjectEntity The persisted control object.
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	public function toggle(string $organisation, bool $engaged, ?string $reason, string $actorUid): ObjectEntity {
		$change = [
			'organisation' => $organisation,
			'engaged' => $engaged,
			'reason' => $this->reasonValue(reason: $reason),
			'engagedBy' => $actorUid,
		];
		$saved = $this->saveControl(existing: $this->getForOrganisation(organisation: $organisation), change: $change);
		$this->syncHalt(change: $change);

		return $saved;
	}//end toggle()

	/**
	 * The reason as it is stored: null when it is empty.
	 *
	 * @param string|null $reason The free-text reason, if any.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	private function reasonValue(?string $reason): ?string {
		$clean = (string)($reason ?? '');
		if ($clean === '') {
			return null;
		}

		return $clean;
	}//end reasonValue()

	/**
	 * Write the control: the existing object updated, or a new one, stamped with when the
	 * change was made and pinned to the TARGET organisation.
	 *
	 * Pinning matters: without `@self.organisation` saveObject() stamps the caller's active
	 * organisation (getOrganisationForNewEntity()), so an admin toggling a different tenant
	 * would write into their own org and getForOrganisation() could never find it again,
	 * creating a duplicate on every toggle. OpenRegister only honours it for an admin or a
	 * verified member of that org.
	 *
	 * @param ObjectEntity|null    $existing The organisation's current control, if any.
	 * @param array<string, mixed> $change   The organisation, engaged state, reason and actor.
	 *
	 * @return ObjectEntity The persisted control object.
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	private function saveControl(?ObjectEntity $existing, array $change): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->controlData(existing: $existing, change: $change),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG),
				uuid: $this->controlUuid(existing: $existing)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveControl()

	/**
	 * The uuid of the organisation's current control, null when it has none.
	 *
	 * @param ObjectEntity|null $existing The organisation's current control, if any.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	private function controlUuid(?ObjectEntity $existing): ?string {
		if ($existing === null) {
			return null;
		}

		return (string)$existing->getUuid();
	}//end controlUuid()

	/**
	 * The control object's data: the existing data (if any) with the change applied, stamped
	 * with when it was made and pinned to the target organisation.
	 *
	 * @param ObjectEntity|null    $existing The organisation's current control, if any.
	 * @param array<string, mixed> $change   The organisation, engaged state, reason and actor.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	private function controlData(?ObjectEntity $existing, array $change): array {
		$data = array_merge(($existing?->getObject() ?? []), $this->changedFields(change: $change));
		$data['@self'] = array_merge((array)($data['@self'] ?? []), ['organisation' => $change['organisation']]);

		return $data;
	}//end controlData()

	/**
	 * The fields a toggle sets: the engaged state, reason, actor and when it was made.
	 *
	 * @param array<string, mixed> $change The organisation, engaged state, reason and actor.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	private function changedFields(array $change): array {
		return [
			'engaged' => $change['engaged'],
			'reason' => $change['reason'],
			'engagedBy' => $change['engagedBy'],
			'engagedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c'),
		];
	}//end changedFields()

	/**
	 * Engage or release OpenRegister's organisation halt (scoped to hermiq): its
	 * OrganisationHaltCheck refuses every hermiq.* flow step of the organisation.
	 *
	 * @param array<string, mixed> $change The organisation, engaged state and reason.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#task-5-1
	 */
	private function syncHalt(array $change): void {
		if ($change['engaged'] === true) {
			$this->halts?->engage(organisation: $change['organisation'], reason: $change['reason']);
			return;
		}

		$this->halts?->release(organisation: $change['organisation']);
	}//end syncHalt()
}//end class
