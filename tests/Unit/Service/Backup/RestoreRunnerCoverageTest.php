<?php

/**
 * RestoreRunner edge paths: failing removals, a failing record or notification,
 * no kill-switch record and no administrator to notify.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Backup;

use OCA\Hermiq\Kernel\Contracts\OrganisationControlServiceInterface;
use OCA\Hermiq\Service\Backup\BackupSettings;
use OCA\Hermiq\Service\Backup\RestorePlanner;
use OCA\Hermiq\Service\Backup\RestorePoint;
use OCA\Hermiq\Service\Backup\RestoreRunner;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Notification\IManager as INotificationManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Backup\RestoreRunner::class)]
#[UsesClass(\OCA\Hermiq\Service\Backup\BackupSettings::class)]
#[UsesClass(\OCA\Hermiq\Service\Backup\RestorePoint::class)]
final class RestoreRunnerCoverageTest extends TestCase {

	/**
	 * A plan with nothing to write and two objects created after the point.
	 *
	 * @return array<string, mixed>
	 */
	private static function plan(): array {
		return [
			'point'        => ['kind' => 'backup', 'file' => 'b.json.gz'],
			'organisation' => 'tilburg',
			'refused'      => null,
			'schemas'      => ['agent' => ['putBack' => 0]],
			'writes'       => [],
			'createdAfter' => [['schema' => 'agent', 'uuid' => 'a-8'], ['schema' => 'agent', 'uuid' => 'a-9']],
		];
	}//end plan()

	/**
	 * A planner answering the plan.
	 *
	 * @return RestorePlanner
	 */
	private function planner(): RestorePlanner {
		$planner = $this->createMock(RestorePlanner::class);
		$planner->method('plan')->willReturn(self::plan());
		return $planner;
	}//end planner()

	/**
	 * Without a kill-switch record the organisation is engaged for the restore; a removal
	 * that throws or deletes nothing is a failure, so the switch stays on; a failing record
	 * is logged, and without an administrator nobody is notified.
	 *
	 * @return void
	 */
	public function testFailedRemovalsKeepTheSwitchOnAndNothingIsNotified(): void {
		$control = new ObjectEntity();
		$killSwitch = $this->createMock(OrganisationControlServiceInterface::class);
		$killSwitch->method('getForOrganisation')->willReturn(null);
		$killSwitch->expects($this->once())->method('toggle')->with('tilburg', true, RestoreRunner::REASON, '')->willReturn($control);

		$objects = $this->createMock(ObjectService::class);
		$objects->method('deleteObject')->willReturnCallback(
			static function (ObjectDeletion $deletion): bool {
				if ($deletion->uuid === 'a-8') {
					throw new RuntimeException('locked');
				}

				return false;
			}
		);
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willThrowException(new RuntimeException('db gone'));
		$notifications = $this->createMock(INotificationManager::class);
		$notifications->expects($this->never())->method('createNotification');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('[RestoreRunner] The restore record could not be written', $this->callback(static fn (array $context): bool => $context['exception'] === 'db gone'));

		$runner = new RestoreRunner(planner: $this->planner(), killSwitch: $killSwitch, objectService: $objects, auditTrail: $audit, notifications: $notifications, logger: $logger);
		$result = $runner->run(point: new RestorePoint(kind: 'backup', file: 'b.json.gz', removeCreatedAfter: true), settings: new BackupSettings(), adminUid: '');

		$this->assertSame(['agent a-8: locked', 'agent a-9: not deleted'], $result['failures']);
		$this->assertSame(0, $result['removed']);
		$this->assertFalse($result['released']);
		$this->assertSame('completed with 2 failures', $result['outcome']);
	}//end testFailedRemovalsKeepTheSwitchOnAndNothingIsNotified()

	/**
	 * An organisation already stopped whose record has gone is recorded against a fresh
	 * entity of that organisation, and a failing notification is logged.
	 *
	 * @return void
	 */
	public function testAVanishedRecordIsReplacedAndAFailedNotificationIsLogged(): void {
		$engaged = new ObjectEntity();
		$engaged->setObject(['engaged' => true]);
		$killSwitch = $this->createMock(OrganisationControlServiceInterface::class);
		$killSwitch->method('getForOrganisation')->willReturnOnConsecutiveCalls($engaged, null);
		$killSwitch->expects($this->never())->method('toggle');

		$recorded = null;
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willReturnCallback(
			static function (ObjectAuditEvent $event) use (&$recorded): AuditTrail {
				$recorded = $event;
				return new AuditTrail();
			}
		);
		$notifications = $this->createMock(INotificationManager::class);
		$notifications->method('createNotification')->willThrowException(new RuntimeException('no notifier'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[RestoreRunner] The restore notification could not be sent: no notifier');

		$runner = new RestoreRunner(planner: $this->planner(), killSwitch: $killSwitch, objectService: $this->createMock(ObjectService::class), auditTrail: $audit, notifications: $notifications, logger: $logger);
		$result = $runner->run(point: new RestorePoint(kind: 'backup', file: 'b.json.gz'), settings: new BackupSettings(), adminUid: 'admin');

		$this->assertSame('completed', $result['outcome']);
		$this->assertFalse($result['released']);
		$this->assertNotSame($engaged, $recorded->object);
		$this->assertSame('tilburg', $recorded->object->getOrganisation());
	}//end testAVanishedRecordIsReplacedAndAFailedNotificationIsLogged()
}//end class
