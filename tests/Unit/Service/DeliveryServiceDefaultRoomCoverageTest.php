<?php

/**
 * Coverage tests for DeliveryService: the default delivery room's failure paths
 * and a container that resolves something other than an ApprovalTaskNotice.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\DeliveryService;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\ScheduleWebhookSecretService;
use OCA\Hermiq\Service\Talk\TalkApprovalNotifier;
use OCA\Hermiq\Service\Talk\TalkRoomBinding;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager as INotificationManager;
use OCP\Talk\IBroker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;
use stdClass;

#[CoversClass(\OCA\Hermiq\Service\DeliveryService::class)]
class DeliveryServiceDefaultRoomCoverageTest extends TestCase {

	/**
	 * Build a DeliveryService over the given collaborators.
	 *
	 * @param ContainerInterface $container The server container.
	 * @param IConfig            $config    The config.
	 * @param IUserManager       $users     The user manager.
	 * @param LoggerInterface    $logger    The logger.
	 *
	 * @return DeliveryService
	 */
	private function service(ContainerInterface $container, IConfig $config, IUserManager $users, LoggerInterface $logger): DeliveryService {
		return new DeliveryService(
			notificationManager: $this->createMock(INotificationManager::class),
			talkBroker: $this->createMock(IBroker::class),
			urlGenerator: $this->createMock(IURLGenerator::class),
			container: $container,
			config: $config,
			userManager: $users,
			mailer: $this->createMock(IMailer::class),
			clientService: $this->createMock(IClientService::class),
			redactionService: $this->createMock(RedactionService::class),
			scheduleWebhookSecretService: $this->createMock(ScheduleWebhookSecretService::class),
			logger: $logger,
			talkRoomBinding: $this->createMock(TalkRoomBinding::class),
			talkApprovalNotifier: $this->createMock(TalkApprovalNotifier::class),
		);
	}//end service()

	/**
	 * Call the private default-room resolver.
	 *
	 * @param DeliveryService $service The service.
	 * @param string          $owner   The owner uid.
	 *
	 * @return string
	 */
	private static function resolve(DeliveryService $service, string $owner): string {
		return (string)(new ReflectionMethod($service, 'resolveDefaultRoom'))->invoke($service, $owner);
	}//end resolve()

	/**
	 * A config without a stored room.
	 *
	 * @param bool $expectsWrite Whether the room token may be stored.
	 *
	 * @return IConfig
	 */
	private function emptyConfig(bool $expectsWrite = false): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('');
		$config->expects($expectsWrite === true ? $this->once() : $this->never())->method('setUserValue');
		return $config;
	}//end emptyConfig()

	/**
	 * An unknown owner has no default room and none is created.
	 *
	 * @return void
	 */
	public function testAnUnknownOwnerHasNoDefaultRoom(): void {
		$users = $this->createMock(IUserManager::class);
		$users->expects($this->once())->method('get')->with('ghost')->willReturn(null);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');

		$service = $this->service(container: $container, config: $this->emptyConfig(), users: $users, logger: $this->createMock(LoggerInterface::class));
		$this->assertSame('', self::resolve(service: $service, owner: 'ghost'));
	}//end testAnUnknownOwnerHasNoDefaultRoom()

	/**
	 * A schedule without an owner has no default room and nothing is looked up.
	 *
	 * @return void
	 */
	public function testNoOwnerHasNoDefaultRoom(): void {
		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())->method('getUserValue');
		$users = $this->createMock(IUserManager::class);
		$users->expects($this->never())->method('get');

		$service = $this->service(container: $this->createMock(ContainerInterface::class), config: $config, users: $users, logger: $this->createMock(LoggerInterface::class));
		$this->assertSame('', self::resolve(service: $service, owner: ''));
	}//end testNoOwnerHasNoDefaultRoom()

	/**
	 * A created room without a token is not stored.
	 *
	 * @return void
	 */
	public function testACreatedRoomWithoutATokenIsNotStored(): void {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$room = new class {

			/**
			 * The room token.
			 *
			 * @return string
			 */
			public function getToken(): string {
				return '';
			}//end getToken()
		};
		$roomService = new class ($room) {

			/**
			 * Constructor.
			 *
			 * @param object $room The room to hand out.
			 */
			public function __construct(private readonly object $room) {
			}//end __construct()

			/**
			 * Create a conversation.
			 *
			 * @param int    $type  The room type.
			 * @param string $name  The name.
			 * @param IUser  $owner The owner.
			 *
			 * @return object
			 */
			public function createConversation(int $type, string $name, IUser $owner): object {
				return $this->room;
			}//end createConversation()
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('OCA\\Talk\\Service\\RoomService')->willReturn($roomService);

		$service = $this->service(container: $container, config: $this->emptyConfig(), users: $users, logger: $this->createMock(LoggerInterface::class));
		$this->assertSame('', self::resolve(service: $service, owner: 'alice'));
	}//end testACreatedRoomWithoutATokenIsNotStored()

	/**
	 * A failing room creation is logged and leaves no default room.
	 *
	 * @return void
	 */
	public function testAFailingRoomCreationIsLoggedAndEmpty(): void {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no spreed'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with('[Hermiq] default Talk room creation failed: no spreed');

		$service = $this->service(container: $container, config: $this->emptyConfig(), users: $users, logger: $logger);
		$this->assertSame('', self::resolve(service: $service, owner: 'alice'));
	}//end testAFailingRoomCreationIsLoggedAndEmpty()

	/**
	 * A container that resolves something other than an ApprovalTaskNotice leaves hermiq notifying everyone.
	 *
	 * @return void
	 */
	public function testANonNoticeFromTheContainerNotifiesEveryone(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->willReturn(new stdClass());
		$service = $this->service(
			container: $container,
			config: $this->createMock(IConfig::class),
			users: $this->createMock(IUserManager::class),
			logger: $this->createMock(LoggerInterface::class)
		);
		$approval = new ObjectEntity();
		$approval->setObject(['taskUuid' => 'task-1']);

		$this->assertNull((new ReflectionMethod($service, 'taskNotified'))->invoke($service, $approval));
	}//end testANonNoticeFromTheContainerNotifiesEveryone()
}//end class
