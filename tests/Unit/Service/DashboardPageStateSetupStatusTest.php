<?php

/**
 * Unit tests for the setup status the page carries (DashboardPageState).
 *
 * An administrator's page carries the document GET /api/setup/status answers,
 * so the shell skips that request; anyone else keeps asking the endpoint.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Controller\SetupController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Service\DashboardPageState;
use OCA\Hermiq\Tenant\ManageableOrganisations;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The page's lazy `setup_status` state.
 *
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */
#[CoversClass(\OCA\Hermiq\Service\DashboardPageState::class)]
final class DashboardPageStateSetupStatusTest extends TestCase {

	/**
	 * Provide the page state and return the lazy `setup_status` answer.
	 *
	 * @param bool         $isAdmin  Whether the signed-in user is an administrator.
	 * @param JSONResponse $status   What the setup controller answers.
	 * @param bool         $signedIn Whether anybody is signed in.
	 *
	 * @return mixed What the page hands the shell under `setup_status`.
	 */
	private function setupStatusState(bool $isAdmin, JSONResponse $status, bool $signedIn=true): mixed {
		$user = null;
		if ($signedIn === true) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('sanne');
		}

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);
		$tenants = $this->createMock(ManageableOrganisations::class);
		$tenants->method('forUser')->willReturn([]);
		$setup = $this->createMock(SetupController::class);
		$setup->method('status')->willReturn($status);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(SetupController::class)->willReturn($setup);

		$lazy         = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideLazyInitialState')->willReturnCallback(
			static function (string $key, \Closure $fn) use (&$lazy): void {
				$lazy[$key] = $fn;
			}
		);

		(new DashboardPageState(
			$initialState,
			$session,
			$groups,
			$tenants,
			$this->createMock(IAppManager::class),
			$this->createMock(ActionAuthServiceInterface::class),
			null,
			null,
			$container
		))->provide();

		return $lazy['setup_status']();
	}//end setupStatusState()

	/**
	 * An administrator's page carries the setup status document.
	 *
	 * @return void
	 */
	public function testAnAdministratorsPageCarriesTheSetupStatus(): void {
		$document = ['version' => 1, 'completed' => false, 'steps' => ['welcome' => ['done' => true]]];

		$this->assertSame($document, $this->setupStatusState(isAdmin: true, status: new JSONResponse($document)));
	}//end testAnAdministratorsPageCarriesTheSetupStatus()

	/**
	 * Anyone else, nobody signed in and a failed read carry null: the shell asks the endpoint.
	 *
	 * @return void
	 */
	public function testAnyoneElseOrAFailedReadCarriesNoSetupStatus(): void {
		$ok = new JSONResponse(['version' => 1]);

		$this->assertNull($this->setupStatusState(isAdmin: false, status: $ok));
		$this->assertNull($this->setupStatusState(isAdmin: true, status: $ok, signedIn: false));
		$this->assertNull($this->setupStatusState(isAdmin: true, status: new JSONResponse(['message' => 'no'], 500)));
	}//end testAnyoneElseOrAFailedReadCarriesNoSetupStatus()
}//end class
