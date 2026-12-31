<?php

/**
 * Coverage tests for SkillMarketplaceController: every write rethrows an unknown
 * OpenRegister object so the API middleware answers 404.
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

use OCA\Hermiq\Controller\SkillMarketplaceController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplatePushServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMarketplaceServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unknown-object coverage for the skill marketplace routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\SkillMarketplaceController::class)]
#[UsesClass(\OCA\Hermiq\Controller\SkillInstallRun::class)]
#[UsesClass(\OCA\Hermiq\Controller\SkillGithubPublishRun::class)]
class SkillMarketplaceControllerCoverageTest extends TestCase {

	private SkillMarketplaceServiceInterface&MockObject $marketplace;
	private SkillServiceInterface&MockObject $skills;
	private GitHubTemplatePushServiceInterface&MockObject $push;
	private IRequest&MockObject $request;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->marketplace = $this->createMock(SkillMarketplaceServiceInterface::class);
		$this->skills = $this->createMock(SkillServiceInterface::class);
		$this->push = $this->createMock(GitHubTemplatePushServiceInterface::class);
		$this->request = $this->createMock(IRequest::class);
	}//end setUp()

	/**
	 * Answer request parameters from the given map.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return void
	 */
	private function params(array $params): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default)
		);
	}//end params()

	/**
	 * The controller for alice, allowed every action.
	 *
	 * @return SkillMarketplaceController
	 */
	private function controller(): SkillMarketplaceController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new SkillMarketplaceController(
			$this->request,
			$this->marketplace,
			$this->createMock(ActionAuthServiceInterface::class),
			$session,
			$this->createMock(LoggerInterface::class),
			$this->skills,
			$this->push
		);
	}//end controller()

	public function testInstallingRethrowsAnUnknownObject(): void {
		$this->params(['package' => '{"name":"x"}']);
		$this->marketplace->method('installFromSource')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(DoesNotExistException::class);
		$this->controller()->installFromSource();
	}//end testInstallingRethrowsAnUnknownObject()

	public function testApprovingRethrowsAnUnknownObject(): void {
		$this->marketplace->method('approveQuarantined')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(DoesNotExistException::class);
		$this->controller()->approve('skill-1');
	}//end testApprovingRethrowsAnUnknownObject()

	public function testPublishingToAHubRethrowsAnUnknownObject(): void {
		$this->marketplace->method('publishToHub')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(DoesNotExistException::class);
		$this->controller()->publish('skill-1');
	}//end testPublishingToAHubRethrowsAnUnknownObject()

	public function testPublishingToGithubRethrowsAnUnknownObject(): void {
		$this->params(['owner' => 'acme', 'repo' => 'skills', 'credentialId' => 'cred-1']);
		$this->skills->method('exportSkill')->willReturn('{"name":"x"}');
		$this->push->method('isBrokerAvailable')->willReturn(true);
		$this->push->method('push')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(DoesNotExistException::class);
		$this->controller()->githubPublish('skill-1');
	}//end testPublishingToGithubRethrowsAnUnknownObject()
}//end class
