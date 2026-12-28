<?php

/**
 * Unit tests for BackupNowQueue.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Backup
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

namespace OCA\Hermiq\Tests\Unit\Service\Backup;

use OCA\Hermiq\BackgroundJob\BackupNowJob;
use OCA\Hermiq\Service\Backup\BackupNowQueue;
use OCA\Hermiq\Service\Backup\BackupSettings;
use OCA\Hermiq\Service\Backup\BackupSettingsStore;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * "Back up now" is queued only when the settings name a folder owner.
 */
#[CoversClass(\OCA\Hermiq\Service\Backup\BackupNowQueue::class)]
#[UsesClass(\OCA\Hermiq\Service\Backup\BackupSettings::class)]
final class BackupNowQueueTest extends TestCase {

	/**
	 * With a folder owner the job is queued once.
	 *
	 * @return void
	 */
	public function testQueuesTheJobWhenAFolderOwnerIsSet(): void {
		$store = $this->createMock(originalClassName: BackupSettingsStore::class);
		$store->method('get')->willReturn(new BackupSettings(ownerUid: 'admin'));
		$jobs = $this->createMock(originalClassName: IJobList::class);
		$jobs->expects($this->once())->method('add')->with(BackupNowJob::class);

		$this->assertTrue(condition: (new BackupNowQueue(store: $store, jobList: $jobs))->queue());
	}//end testQueuesTheJobWhenAFolderOwnerIsSet()

	/**
	 * Without a folder owner nothing is queued.
	 *
	 * @return void
	 */
	public function testQueuesNothingWithoutAFolderOwner(): void {
		$store = $this->createMock(originalClassName: BackupSettingsStore::class);
		$store->method('get')->willReturn(new BackupSettings());
		$jobs = $this->createMock(originalClassName: IJobList::class);
		$jobs->expects($this->never())->method('add');

		$this->assertFalse(condition: (new BackupNowQueue(store: $store, jobList: $jobs))->queue());
	}//end testQueuesNothingWithoutAFolderOwner()
}//end class
