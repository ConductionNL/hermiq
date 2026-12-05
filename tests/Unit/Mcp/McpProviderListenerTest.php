<?php

/**
 * Tests for McpProviderListener and McpRegistrar's event registration.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\HermiqToolProvider;
use OCA\Hermiq\Mcp\McpProviderListener;
use OCA\Hermiq\Mcp\McpRegistrar;
use OCA\OpenRegister\Mcp\RegisterMcpToolProvidersEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;

/**
 * Hermiq announces its tool provider on OpenRegister's registration event.
 */
class McpProviderListenerTest extends TestCase {

	/**
	 * The listener puts Hermiq's provider on the collector.
	 *
	 * @return void
	 */
	public function testTheProviderIsRegisteredOnTheEvent(): void {
		$provider = $this->createMock(HermiqToolProvider::class);
		$event = new RegisterMcpToolProvidersEvent();

		(new McpProviderListener($provider))->handle($event);

		$this->assertSame([$provider], $event->getProviders());
	}//end testTheProviderIsRegisteredOnTheEvent()

	/**
	 * Another event is ignored.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$provider = $this->createMock(HermiqToolProvider::class);

		(new McpProviderListener($provider))->handle(new Event());

		$this->addToAssertionCount(1);
	}//end testAnotherEventIsIgnored()

	/**
	 * With the event available, the registrar wires the listener and no container alias.
	 *
	 * @return void
	 */
	public function testTheRegistrarAnnouncesThroughTheEvent(): void {
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())
			->method('registerEventListener')
			->with(RegisterMcpToolProvidersEvent::class, McpProviderListener::class);
		$context->expects($this->never())->method('registerServiceAlias');

		(new McpRegistrar())->register($context);
	}//end testTheRegistrarAnnouncesThroughTheEvent()
}//end class
