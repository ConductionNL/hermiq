<?php

/**
 * Coverage tests for ReportSubscriptionJob's hourly run: it sends every due
 * active subscription it finds, skips rows that are not objects, treats an empty
 * or unparsable lastSent as never sent, and logs (without stopping) a
 * subscription that fails to send.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use DateTimeImmutable;
use OCA\Hermiq\BackgroundJob\ReportSubscriptionJob;
use OCA\Hermiq\Service\ReportSubscriptionSchedule;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The hourly run over every active subscription.
 */
#[CoversClass(\OCA\Hermiq\BackgroundJob\ReportSubscriptionJob::class)]
#[UsesClass(\OCA\Hermiq\Service\ReportSubscriptionSchedule::class)]
#[UsesClass(\OCA\Hermiq\Service\ObjectSaver::class)]
class ReportSubscriptionJobCoverageTest extends TestCase {

	/**
	 * A subscription owned by and for fenna.
	 *
	 * @param string $uuid     The subscription uuid.
	 * @param mixed  $lastSent The stored lastSent value.
	 *
	 * @return ObjectEntity
	 */
	private static function subscription(string $uuid, mixed $lastSent): ObjectEntity {
		$subscription = new ObjectEntity();
		$subscription->setUuid($uuid);
		$subscription->setOwner('fenna');
		$subscription->setObject(
			['person' => 'fenna', 'report' => 'AiOversight', 'frequency' => 'weekly', 'status' => 'active', 'lastSent' => $lastSent]
		);
		return $subscription;
	}//end subscription()

	public function testTheRunSendsEachDueSubscriptionAndLogsOneThatFails(): void {
		$now = new DateTimeImmutable('2026-11-13T09:00:00+00:00');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn($now->getTimestamp());

		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->with('hermiq')->willReturnSelf();
		$objects->method('setSchema')->with('reportsubscription')->willReturnSelf();
		$objects->expects($this->once())->method('findAll')
			->with(['filters' => ['status' => 'active'], 'limit' => 1000], false, false)
			->willReturn([self::subscription('sub-empty', ''), 'not an object', self::subscription('sub-broken', 'last tuesday')]);
		$saved = [];
		$objects->method('saveObject')->willReturnCallback(
			static function (array $object, ObjectSaveOptions $options) use (&$saved): ObjectEntity {
				if ($options->uuid === 'sub-broken') {
					throw new RuntimeException('register offline');
				}

				$saved[(string)$options->uuid] = $object['lastSent'];
				return new ObjectEntity();
			}
		);

		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setSubject', 'setLink'] as $setter) {
			$notification->method($setter)->willReturnSelf();
		}

		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->expects($this->exactly(2))->method('notify');

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/apps/hermiq/');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'[hermiq] A report subscription could not be sent: register offline',
			['subscription' => 'sub-broken']
		);

		$job = new ReportSubscriptionJob($time, $objects, $manager, $urls, $logger, new ReportSubscriptionSchedule());
		(new ReflectionMethod(ReportSubscriptionJob::class, 'run'))->invoke($job, null);

		$this->assertSame(['sub-empty' => '2026-11-13T09:00:00+00:00'], $saved);
	}//end testTheRunSendsEachDueSubscriptionAndLogsOneThatFails()
}//end class
