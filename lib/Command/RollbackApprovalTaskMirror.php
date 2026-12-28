<?php

/**
 * Hermiq RollbackApprovalTaskMirror.
 *
 * `occ hermiq:approvals:rollback-task-mirror`: the reverse of the
 * `MirrorPendingApprovalsToTasks` repair step and of the creation-time seam
 * (approval-task convergence, phase 1). Every still-pending Approval that
 * carries a `taskUuid` gets its mirror task terminated as moot and the
 * backlink cleared, restoring the pre-convergence world without touching any
 * decision already made. Decided approvals are left exactly as they are.
 *
 * Idempotent: a second run finds no backlinks and changes nothing, and
 * OpenRegister's `terminateAsMoot()` returns an already-terminal task
 * untouched. `--dry-run` reports without writing (the
 * `openregister:approval:rollback-to-steps` pattern).
 *
 * @category Command
 * @package  OCA\Hermiq\Command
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

namespace OCA\Hermiq\Command;

use OCA\Hermiq\Kernel\Contracts\ApprovalTaskBridgeInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Terminates the mirror tasks of pending approvals and clears the backlinks.
 *
 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-in-flight-approvals-migrate-and-roll-back
 */
class RollbackApprovalTaskMirror extends Command {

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
	 * Outcomes of rolling back one approval, and the keys of the run's tally.
	 */
	private const ROLLED_BACK = 'rolled-back';
	private const FAILED = 'failed';
	private const SKIPPED = 'skipped';

	/**
	 * Whether this run only says what it would roll back (--dry-run).
	 *
	 * @var boolean
	 */
	private bool $dryRun = false;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reads pending Approvals and clears the backlinks.
	 * @param ApprovalTaskBridgeInterface $taskBridge Terminates the mirror tasks (never throws).
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ApprovalTaskBridgeInterface $taskBridge,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Configure the command.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-in-flight-approvals-migrate-and-roll-back
	 */
	protected function configure(): void {
		$this->setName(name: 'hermiq:approvals:rollback-task-mirror')
			->setDescription(
				description: 'Terminate the OpenRegister mirror tasks of pending hermiq approvals and clear the taskUuid backlinks'
			)
			->addOption(
				name: 'dry-run',
				shortcut: null,
				mode: InputOption::VALUE_NONE,
				description: 'Report what would be rolled back without changing anything'
			);
	}//end configure()

	/**
	 * Execute the rollback.
	 *
	 * @param InputInterface $input Command input.
	 * @param OutputInterface $output Command output.
	 *
	 * @return int Zero on success, one when any approval could not be rolled back.
	 *
	 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-in-flight-approvals-migrate-and-roll-back
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$this->dryRun = ((bool)$input->getOption('dry-run') === true);
		$objects = $this->pendingApprovals(output: $output);
		if ($objects === null) {
			return 1;
		}

		$tally = [self::ROLLED_BACK => [], self::FAILED => [], self::SKIPPED => []];
		foreach ($objects as $object) {
			$tally[$this->rollBackOne(object: $object, output: $output)][] = $object;
		}

		$output->writeln(
			sprintf('Rollback: %d approvals rolled back, %d failed.', count($tally[self::ROLLED_BACK]), count($tally[self::FAILED]))
		);

		if ($tally[self::FAILED] !== []) {
			return 1;
		}

		return 0;
	}//end execute()

	/**
	 * Every pending approval, or null (with the error written) when they cannot be read.
	 *
	 * @param OutputInterface $output The console output.
	 *
	 * @return array<int, mixed>|null The pending approvals, or null.
	 */
	private function pendingApprovals(OutputInterface $output): ?array {
		try {
			return $this->approvals()->findAll(config: ['filters' => ['status' => 'pending']], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$output->writeln('<error>Could not read approvals: ' . $e->getMessage() . '</error>');
			return null;
		}
	}//end pendingApprovals()

	/**
	 * The approval schema, unscoped by the running user.
	 *
	 * @return ObjectService The object service pointed at hermiq's approvals.
	 */
	private function approvals(): ObjectService {
		return $this->objectService->setRegister(self::REGISTER_SLUG)->setSchema(self::APPROVAL_SCHEMA);
	}//end approvals()

	/**
	 * The UUID of the task a pending approval is mirrored onto; empty when the
	 * result is not a pending approval or carries no task.
	 *
	 * @param mixed $object One result of the pending-approval search.
	 *
	 * @return string The task UUID, or ''.
	 */
	private function mirroredTaskOf(mixed $object): string {
		if (($object instanceof ObjectEntity) === false) {
			return '';
		}

		$data = $object->getObject();
		if ((string)($data['status'] ?? '') !== 'pending') {
			return '';
		}

		return trim((string)($data['taskUuid'] ?? ''));
	}//end mirroredTaskOf()

	/**
	 * Roll one approval back: terminate its task, then clear the backlink. Under
	 * --dry-run only say what would happen.
	 *
	 * @param mixed           $object One result of the pending-approval search.
	 * @param OutputInterface $output The console output.
	 *
	 * @return string ROLLED_BACK, FAILED or SKIPPED.
	 */
	private function rollBackOne(mixed $object, OutputInterface $output): string {
		$taskUuid = $this->mirroredTaskOf(object: $object);
		if ($taskUuid === '') {
			return self::SKIPPED;
		}

		if ($this->dryRun === true) {
			$output->writeln('Would roll back approval ' . (string)$object->getUuid() . ' (task ' . $taskUuid . ').');
			return self::ROLLED_BACK;
		}

		// Terminate the mirror first: a cleared backlink with a live task
		// would leave an undecidable row in someone's inbox, while a
		// terminated task with a stale backlink is release-idempotent.
		$this->taskBridge->releaseFor(approval: $object, decision: 'rolled-back', deciderUid: 'occ:rollback-task-mirror');

		return $this->clearBacklink(approval: $object, output: $output);
	}//end rollBackOne()

	/**
	 * Clear the approval's `taskUuid`.
	 *
	 * @param ObjectEntity    $approval The approval whose task was terminated.
	 * @param OutputInterface $output   The console output.
	 *
	 * @return string ROLLED_BACK, or FAILED when the write threw.
	 */
	private function clearBacklink(ObjectEntity $approval, OutputInterface $output): string {
		$approvalUuid = (string)$approval->getUuid();
		$taskUuid = $this->mirroredTaskOf(object: $approval);
		try {
			$this->saveWithoutTask(approval: $approval);
			$output->writeln('Rolled back approval ' . $approvalUuid . ' (task ' . $taskUuid . ').');
			return self::ROLLED_BACK;
		} catch (Throwable $e) {
			$reason = $approvalUuid . ': ' . $e->getMessage();
			$this->logger->warning('RollbackApprovalTaskMirror could not clear taskUuid on approval ' . $reason, ['exception' => $e]);
			$output->writeln('<error>Could not clear the backlink on approval ' . $reason . '</error>');
			return self::FAILED;
		}
	}//end clearBacklink()

	/**
	 * Save the approval with its `taskUuid` cleared.
	 *
	 * @param ObjectEntity $approval The approval.
	 *
	 * @return void
	 *
	 * @throws Throwable When the write fails.
	 */
	private function saveWithoutTask(ObjectEntity $approval): void {
		$data = $approval->getObject();
		$data['taskUuid'] = null;
		$options = new ObjectSaveOptions(
			target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPROVAL_SCHEMA),
			uuid: (string)$approval->getUuid()
		);
		$this->approvals()->saveObject(object: $data, options: $options, _rbac: false, _multitenancy: false);
	}//end saveWithoutTask()
}//end class
