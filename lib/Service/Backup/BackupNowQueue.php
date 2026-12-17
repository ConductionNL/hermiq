<?php

/**
 * Hermiq BackupNowQueue.
 *
 * Queues "Back up now" as a background job, once the backup settings name a
 * folder owner; without one the backup has nowhere to write.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Backup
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
 * @spec openspec/specs/backup-restore/spec.md#requirement-backup-and-restore-are-for-administrators-only-req-bkup-004
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Backup;

use OCA\Hermiq\BackgroundJob\BackupNowJob;
use OCP\BackgroundJob\IJobList;

/**
 * Queues an immediate backup.
 *
 * @spec openspec/specs/backup-restore/spec.md#requirement-backup-and-restore-are-for-administrators-only-req-bkup-004
 */
class BackupNowQueue {

	/**
	 * Constructor.
	 *
	 * @param BackupSettingsStore $store   The backup settings.
	 * @param IJobList            $jobList The background job list.
	 */
	public function __construct(
		private readonly BackupSettingsStore $store,
		private readonly IJobList $jobList,
	) {
	}//end __construct()

	/**
	 * Queue a backup now, when the settings name a folder owner.
	 *
	 * @return bool True when queued, false when no folder owner is set yet.
	 *
	 * @spec openspec/specs/backup-restore/spec.md#requirement-backup-and-restore-are-for-administrators-only-req-bkup-004
	 */
	public function queue(): bool {
		if ($this->store->get()->ownerUid === '') {
			return false;
		}

		$this->jobList->add(job: BackupNowJob::class);
		return true;
	}//end queue()
}//end class
