<?php

/**
 * Coverage tests for SkillMergeController's failure paths: an unknown object is
 * rethrown for the API middleware, any other failure is a logged 500.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SkillMergeController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMergeServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure-path coverage for the skill-merge review routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\SkillMergeController::class)]
class SkillMergeControllerCoverageTest extends TestCase {

	private SkillMergeServiceInterface&MockObject $merges;
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->merges = $this->createMock(SkillMergeServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for an allowed reviewer.
	 *
	 * @return SkillMergeController
	 */
	private function controller(): SkillMergeController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('olga');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new SkillMergeController(
			request: $this->createMock(IRequest::class),
			mergeService: $this->merges,
			actionAuth: $this->createMock(ActionAuthServiceInterface::class),
			userSession: $session,
			logger: $this->logger
		);
	}//end controller()

	/**
	 * Each route with its service method and the 500 message.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function routes(): array {
		return [
			'index' => ['index', 'pendingMerges', 'skill merge proposals could not be read: boom', 'Could not read the merge proposals'],
			'approve' => ['approve', 'approveMerge', 'skill merge failed: boom', 'Could not merge the skills'],
			'reject' => ['reject', 'rejectMerge', 'skill merge rejection failed: boom', 'Could not reject the merge'],
		];
	}//end routes()

	/**
	 * The route and service method of every route, the first two columns of routes().
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function routeServices(): array {
		return array_map(static fn (array $row): array => [$row[0], $row[1]], self::routes());
	}//end routeServices()

	/**
	 * Call a route by name.
	 *
	 * @param string $route The route method.
	 *
	 * @return mixed
	 */
	private function call(string $route): mixed {
		if ($route === 'index') {
			return $this->controller()->index();
		}

		return $this->controller()->{$route}('dup-1');
	}//end call()

	/**
	 * An unknown object is rethrown.
	 *
	 * @param string $route   The route method.
	 * @param string $service The service method.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('routeServices')]
	public function testAnUnknownObjectIsRethrown(string $route, string $service): void {
		$this->merges->method($service)->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(DoesNotExistException::class);
		$this->call($route);
	}//end testAnUnknownObjectIsRethrown()

	/**
	 * Any other failure is a logged 500.
	 *
	 * @param string $route   The route method.
	 * @param string $service The service method.
	 * @param string $logged  The logged fragment.
	 * @param string $error   The answered error.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('routes')]
	public function testAFailureIsALogged500(string $route, string $service, string $logged, string $error): void {
		$this->merges->method($service)->willThrowException(new RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error')->with($this->stringContains($logged), $this->arrayHasKey('exception'));

		$response = $this->call($route);

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => $error], $response->getData());
	}//end testAFailureIsALogged500()
}//end class
