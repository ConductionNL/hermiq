<?php

/**
 * Unit tests for FederatedEngineLocator.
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
 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use Exception;
use OCA\Hermiq\Service\FederatedEngineLocator;
use OCA\OpenRegister\Service\Config\BrokerIdentity;
use OCA\OpenRegister\Service\Config\FederatedConfigService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The locator hands out OpenRegister's engine only when it is registered, builds and has the method.
 *
 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
 */
class FederatedEngineLocatorTest extends TestCase {

	/**
	 * Without a container there is no engine.
	 *
	 * @return void
	 */
	public function testNoContainerMeansNoEngine(): void {
		$locator = new FederatedEngineLocator(container: null, appId: 'hermiq');

		$this->assertNull($locator->engineWith(method: 'discoverOutcome'));
	}//end testNoContainerMeansNoEngine()

	/**
	 * An OpenRegister that does not register the engine yields none, and the engine is never fetched.
	 *
	 * @return void
	 */
	public function testAnUnregisteredEngineIsNotFetched(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->with(FederatedEngineLocator::ENGINE_CLASS)->willReturn(false);
		$container->expects($this->never())->method('get');

		$locator = new FederatedEngineLocator(container: $container, appId: 'hermiq');

		$this->assertNull($locator->engineWith(method: 'discoverOutcome'));
	}//end testAnUnregisteredEngineIsNotFetched()

	/**
	 * An engine that fails to build is treated as absent, not as an error.
	 *
	 * @return void
	 */
	public function testAnEngineThatFailsToBuildIsAbsent(): void {
		$container = $this->createStub(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->willThrowException(new Exception('cannot build'));

		$locator = new FederatedEngineLocator(container: $container, appId: 'hermiq');

		$this->assertNull($locator->engineWith(method: 'discoverOutcome'));
	}//end testAnEngineThatFailsToBuildIsAbsent()

	/**
	 * A registered engine is returned when it offers the method, and refused when it does not.
	 *
	 * @return void
	 */
	public function testARegisteredEngineIsReturnedOnlyForAMethodItOffers(): void {
		$engine = new FederatedConfigService();
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->with(FederatedEngineLocator::ENGINE_CLASS)->willReturn(true);
		$container->method('get')->with(FederatedEngineLocator::ENGINE_CLASS)->willReturn($engine);

		$locator = new FederatedEngineLocator(container: $container, appId: 'hermiq');

		$this->assertSame($engine, $locator->engineWith(method: 'discoverOutcome'));
		$this->assertNull($locator->engineWith(method: 'aMethodAnOlderEngineLacks'));
	}//end testARegisteredEngineIsReturnedOnlyForAMethodItOffers()

	/**
	 * The identity names this app and the acting user, and drops a missing user.
	 *
	 * @return void
	 */
	public function testTheIdentityNamesTheAppAndTheActingUser(): void {
		$locator = new FederatedEngineLocator(container: null, appId: 'hermiq');

		$named = $locator->identityFor(actingUserId: 'alice');
		$this->assertInstanceOf(BrokerIdentity::class, $named);
		$this->assertSame('hermiq', $named->appId);
		$this->assertSame('alice', $named->actingUserId);

		$anonymous = $locator->identityFor(actingUserId: null);
		$this->assertSame('hermiq', $anonymous->appId);
		$this->assertNull($anonymous->actingUserId);
	}//end testTheIdentityNamesTheAppAndTheActingUser()
}//end class
