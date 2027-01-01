<?php

/**
 * Hermiq ShareableConfigTypeListener unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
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
 * @spec openspec/specs/skills-marketplace/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Listener\ShareableConfigTypeListener;
use OCA\Hermiq\Service\Config\HermiqAgentTemplateShareableConfigType;
use OCA\Hermiq\Service\Config\HermiqSkillShareableConfigType;
use OCA\OpenRegister\Service\Config\IShareableConfigType;
use OCA\OpenRegister\Service\Config\RegisterShareableConfigTypesEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for ShareableConfigTypeListener.
 */
class ShareableConfigTypeListenerTest extends TestCase {

	/**
	 * Both types are registered, skill first, when the container can build them.
	 *
	 * @return void
	 */
	public function testRegistersBothTypes(): void {
		$skill    = $this->createStub(IShareableConfigType::class);
		$template = $this->createStub(IShareableConfigType::class);
		$logger   = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				[HermiqSkillShareableConfigType::class, $skill],
				[HermiqAgentTemplateShareableConfigType::class, $template],
			]
		);

		$event = new RegisterShareableConfigTypesEvent();
		(new ShareableConfigTypeListener($container, $logger))->handle($event);

		$this->assertSame([$skill, $template], $event->getTypes());
	}

	/**
	 * A type the container cannot build is logged and never keeps the other out.
	 *
	 * @return void
	 */
	public function testFailingTypeIsLoggedAndTheOtherStillRegisters(): void {
		$template = $this->createStub(IShareableConfigType::class);
		$logger   = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with(
				$this->stringContains('could not register the skill shareable-config type: boom'),
				['app' => 'hermiq']
			);

		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $class) use ($template) {
				if ($class === HermiqSkillShareableConfigType::class) {
					throw new RuntimeException('boom');
				}

				return $template;
			}
		);

		$event = new RegisterShareableConfigTypesEvent();
		(new ShareableConfigTypeListener($container, $logger))->handle($event);

		$this->assertSame([$template], $event->getTypes());
	}

	/**
	 * Any other event is ignored: the container is never asked for a type.
	 *
	 * @return void
	 */
	public function testOtherEventsAreIgnored(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		(new ShareableConfigTypeListener($container, $logger))->handle(new Event());
	}
}
