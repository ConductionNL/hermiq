<?php

/**
 * Repair step that mirrors every in-flight pending Approval as an
 * OpenRegister task (approval-task convergence, phase 1).
 *
 * New pending Approvals are mirrored at creation time by the seam in
 * `ApprovalService::persistApproval()`; this step is the data migration for
 * the approvals that were ALREADY pending when the seam arrived, so an
 * upgraded instance starts with its whole approval backlog visible in
 * OpenRegister's shared task inbox.
 *
 * Idempotent, guarded on the stored backlink: an Approval already carrying a
 * `taskUuid` is skipped, so a second run changes nothing (the
 * `MigrateApprovalChainsToTasks` reconciliation pattern). Decided approvals
 * are history, not work, and get no task. Never raises — a repair step that
 * aborts the upgrade over an unmirrorable approval would trade a missing
 * inbox row for an instance that will not start; failures are counted and
 * named in the output instead. The rollback is
 * `occ hermiq:approvals:rollback-task-mirror`.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair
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
 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-in-flight-approvals-migrate-and-roll-back
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\Hermiq\Kernel\Contracts\ApprovalTaskBridgeInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Mirrors pending Approvals that predate the convergence seam.
 *
 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-in-flight-approvals-migrate-and-roll-back
 */
class MirrorPendingApprovalsToTasks implements IRepairStep {

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for approval objects.
	 *
	 * @var string
	 */
	private const APPROVAL_SCHEMA = 'approval';

	/**
	 * Outcomes of mirroring one approval; the first three are also the tally keys.
	 */
	private const MIRRORED = 'mirrored';
	private const ALREADY = 'already';
	private const FAILED = 'failed';
	private const SKIPPED = 'skipped';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reads pending Approvals and writes the backlink.
	 * @param ApprovalTaskBridgeInterface $taskBridge Creates the mirror tasks (never throws).
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ApprovalTaskBridgeInterface $taskBridge,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step's display name.
	 *
	 * @return string The name shown during upgrade.
	 *
	 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-in-flight-approvals-migrate-and-roll-back
	 */
	public function getName(): string {
		return 'Mirror in-flight hermiq approvals as OpenRegister tasks';
	}//end getName()

	/**
	 * Mirror every pending Approval that has no task yet.
	 *
	 * @param IOutput $output Upgrade progress output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-in-flight-approvals-migrate-and-roll-back
	 */
	public function run(IOutput $output): void {
		$objects = $this->pendingApprovals(output: $output);
		if ($objects === null) {
			return;
		}

		$tally = [self::MIRRORED => 0, self::ALREADY => 0, self::FAILED => []];
		foreach ($objects as $object) {
			$outcome = $this->mirrorOne(object: $object);
			if ($outcome === self::FAILED) {
				$tally[self::FAILED][] = (string)$object->getUuid();
			} else if ($outcome !== self::SKIPPED) {
				$tally[$outcome]++;
			}
		}

		$this->report(output: $output, tally: $tally);
	}//end run()

	/**
	 * The approval schema, unscoped by the running user.
	 *
	 * @return ObjectService The object service pointed at hermiq's approvals.
	 */
	private function approvals(): ObjectService {
		return $this->objectService->setRegister(self::REGISTER_SLUG)->setSchema(self::APPROVAL_SCHEMA);
	}//end approvals()

	/**
	 * Every pending approval, or null when the register is not there yet. A fresh
	 * install has no register yet; an upgrade whose descriptor import has not run
	 * this boot is in the same position. The seam mirrors every approval created
	 * from here on, so nothing is lost.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return array<int, mixed>|null The pending approvals, or null to skip the step.
	 */
	private function pendingApprovals(IOutput $output): ?array {
		try {
			return $this->approvals()->findAll(config: ['filters' => ['status' => 'pending']], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$output->info('Hermiq approval mirroring skipped: ' . $e->getMessage());
			$this->logger->info('MirrorPendingApprovalsToTasks skipped: ' . $e->getMessage(), ['exception' => $e]);
			return null;
		}
	}//end pendingApprovals()

	/**
	 * Mirror one approval onto a task, unless it is not a pending approval or
	 * already carries its task.
	 *
	 * @param mixed $object One result of the pending-approval search.
	 *
	 * @return string One of the MIRRORED, ALREADY, FAILED or SKIPPED outcomes.
	 */
	private function mirrorOne(mixed $object): string {
		if (($object instanceof ObjectEntity) === false || (string)($object->getObject()['status'] ?? '') !== 'pending') {
			return self::SKIPPED;
		}

		if (trim((string)($object->getObject()['taskUuid'] ?? '')) !== '') {
			return self::ALREADY;
		}

		$taskUuid = $this->taskBridge->ensureTaskFor(approval: $object);
		if ($taskUuid === null) {
			return self::FAILED;
		}

		return $this->writeTaskUuid(object: $object, taskUuid: $taskUuid);
	}//end mirrorOne()

	/**
	 * Write the task's UUID onto the approval.
	 *
	 * @param ObjectEntity $object   The approval.
	 * @param string       $taskUuid The mirrored task.
	 *
	 * @return string MIRRORED, or FAILED when the write threw.
	 */
	private function writeTaskUuid(ObjectEntity $object, string $taskUuid): string {
		$uuid = (string)$object->getUuid();
		$data = $object->getObject();
		$data['taskUuid'] = $taskUuid;
		$options = new ObjectSaveOptions(
			target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPROVAL_SCHEMA),
			uuid: $uuid
		);
		try {
			$this->approvals()->saveObject(object: $data, options: $options, _rbac: false, _multitenancy: false);
			return self::MIRRORED;
		} catch (Throwable $e) {
			$this->logger->warning(
				'MirrorPendingApprovalsToTasks could not write taskUuid onto approval ' . $uuid . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return self::FAILED;
		}
	}//end writeTaskUuid()

	/**
	 * Report the pass. Unmirrored approvals are named, loudly, but never fatal:
	 * they stay decidable on hermiq's own surface, and a re-run picks them up.
	 *
	 * @param IOutput                                                 $output The repair output.
	 * @param array{mirrored: int, already: int, failed: list<string>} $tally  The counts and the failed UUIDs.
	 *
	 * @return void
	 */
	private function report(IOutput $output, array $tally): void {
		$output->info(
			sprintf(
				'Hermiq approval mirroring: %d mirrored, %d already mirrored, %d failed.',
				$tally[self::MIRRORED],
				$tally[self::ALREADY],
				count($tally[self::FAILED])
			)
		);
		if ($tally[self::FAILED] !== []) {
			$output->warning('Unmirrored approvals: ' . implode(', ', $tally[self::FAILED]));
		}
	}//end report()
}//end class
