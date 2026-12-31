<?php

/**
 * Coverage tests for SkillController: every endpoint rethrows an unknown
 * OpenRegister object so the API middleware answers 404, and a session that
 * loses its user between the authentication check and an ownership check is
 * refused as not found.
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

use OCA\Hermiq\Controller\SkillController;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplateCatalogServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplatePushServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillBundleInstallerInterface;
use OCA\Hermiq\Kernel\Contracts\SkillBundleSerializerInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMarketplaceServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unknown-object and session-race coverage for the skill controller.
 */
#[CoversClass(\OCA\Hermiq\Controller\SkillController::class)]
#[UsesClass(\OCA\Hermiq\Controller\GitHubSkillStore::class)]
#[UsesClass(\OCA\Hermiq\Controller\GitHubSkillTarget::class)]
#[UsesClass(\OCA\Hermiq\Controller\BundlePublishRun::class)]
#[UsesClass(\OCA\Hermiq\Controller\BundleInstallRun::class)]
#[UsesClass(\OCA\Hermiq\Controller\SkillBundleAnswers::class)]
#[UsesClass(\OCA\Hermiq\Controller\PublishableSkills::class)]
class SkillControllerCoverageTest extends TestCase {

	private SkillServiceInterface&MockObject $skills;
	private GitHubTemplateCatalogServiceInterface&MockObject $catalog;
	private SkillBundleSerializerInterface&MockObject $serializer;
	private AgentAccessServiceInterface&MockObject $agentAccess;
	private SeedCustodyServiceInterface&MockObject $custody;
	private IRequest&MockObject $request;
	private IUserSession&MockObject $session;
	private IUser&MockObject $user;

	/**
	 * Alice is signed in.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->skills = $this->createMock(SkillServiceInterface::class);
		$this->catalog = $this->createMock(GitHubTemplateCatalogServiceInterface::class);
		$this->serializer = $this->createMock(SkillBundleSerializerInterface::class);
		$this->agentAccess = $this->createMock(AgentAccessServiceInterface::class);
		$this->custody = $this->createMock(SeedCustodyServiceInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
		$this->session = $this->createMock(IUserSession::class);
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
		$this->request->method('getParams')->willReturn($params);
	}//end params()

	/**
	 * The controller under test.
	 *
	 * @return SkillController
	 */
	private function controller(): SkillController {
		return new SkillController(
			$this->request,
			$this->skills,
			$this->session,
			$this->createMock(LoggerInterface::class),
			$this->catalog,
			$this->createMock(SkillMarketplaceServiceInterface::class),
			$this->serializer,
			$this->createMock(GitHubTemplatePushServiceInterface::class),
			$this->createMock(SkillBundleInstallerInterface::class),
			$this->custody,
			$this->agentAccess
		);
	}//end controller()

	/**
	 * Each endpoint, with the collaborator call that throws an unknown object.
	 *
	 * @return array<string, array{0: callable(self): void, 1: callable(SkillController): mixed}>
	 */
	public static function unknownObjectCases(): array {
		$owned = static function (self $test): void {
			$skill = new ObjectEntity();
			$skill->setOwner('alice');
			$test->skills->method('getSkill')->willReturn($skill);
			$test->custody->method('actsAsOwner')->willReturn(true);
			$test->agentAccess->method('loadModifiableAgent')->willReturn(new ObjectEntity());
		};

		return [
			'index' => [
				static fn (self $t) => $t->skills->method('listSkills')->willThrowException(new DoesNotExistException('x')),
				static fn (SkillController $c) => $c->index(),
			],
			'import' => [
				static function (self $t): void {
					$t->params(['package' => '{"name":"x"}']);
					$t->skills->method('importSkill')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->import(),
			],
			'export' => [
				static fn (self $t) => $t->skills->method('exportSkill')->willThrowException(new DoesNotExistException('x')),
				static fn (SkillController $c) => $c->export('skill-1'),
			],
			'update' => [
				static function (self $t) use ($owned): void {
					$owned($t);
					$t->params(['title' => 'New']);
					$t->skills->method('updateSkill')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->update('skill-1'),
			],
			'install' => [
				static function (self $t) use ($owned): void {
					$owned($t);
					$t->params(['agentId' => 'agent-1']);
					$t->skills->method('installOnAgent')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->install('skill-1'),
			],
			'uninstall' => [
				static function (self $t) use ($owned): void {
					$owned($t);
					$t->skills->method('uninstallFromAgent')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->uninstall('skill-1', 'agent-1'),
			],
			'githubSearch' => [
				static fn (self $t) => $t->catalog->method('search')->willThrowException(new DoesNotExistException('x')),
				static fn (SkillController $c) => $c->githubSearch(),
			],
			'githubInstall' => [
				static function (self $t): void {
					$t->params(['owner' => 'acme', 'repo' => 'skills']);
					$t->catalog->method('fetchPackageFile')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->githubInstall(),
			],
			'bundlePublish' => [
				static function (self $t): void {
					$t->params(['owner' => 'acme', 'repo' => 'bundle', 'agentIds' => ['agent-1']]);
					$agent = new ObjectEntity();
					$agent->setObject(['name' => 'Clerk']);
					$t->agentAccess->method('loadAccessibleAgent')->willReturn($agent);
					$t->serializer->method('toBundle')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->bundlePublish(),
			],
			'bundleInstall fetch' => [
				static function (self $t): void {
					$t->params(['owner' => 'acme', 'repo' => 'bundle']);
					$t->catalog->method('fetchBundle')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->bundleInstall(),
			],
			'bundleInstall parse' => [
				static function (self $t): void {
					$t->params(['owner' => 'acme', 'repo' => 'bundle']);
					$t->catalog->method('fetchBundle')->willReturn(['files' => ['skills/x/SKILL.md' => '---']]);
					$t->serializer->method('fromBundle')->willThrowException(new DoesNotExistException('x'));
				},
				static fn (SkillController $c) => $c->bundleInstall(),
			],
		];
	}//end unknownObjectCases()

	/**
	 * An unknown OpenRegister object is rethrown, never swallowed into a 500.
	 *
	 * @param callable $arrange Sets up the throwing collaborator.
	 * @param callable $act     Calls the endpoint.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('unknownObjectCases')]
	public function testAnUnknownObjectIsRethrown(callable $arrange, callable $act): void {
		$this->session->method('getUser')->willReturn($this->user);
		$arrange($this);

		$this->expectException(DoesNotExistException::class);
		$act($this->controller());
	}//end testAnUnknownObjectIsRethrown()

	public function testAnUpdateWhoseUserVanishesBeforeTheOwnershipCheckIs404(): void {
		$this->session->method('getUser')->willReturnOnConsecutiveCalls($this->user, null);
		$this->skills->expects($this->never())->method('getSkill');
		$this->skills->expects($this->never())->method('updateSkill');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->update('skill-1')->getStatus());
	}//end testAnUpdateWhoseUserVanishesBeforeTheOwnershipCheckIs404()

	public function testAnUninstallWhoseUserVanishesBeforeTheOwnershipCheckIs404(): void {
		$this->session->method('getUser')->willReturnOnConsecutiveCalls($this->user, null);
		$this->agentAccess->expects($this->never())->method('loadModifiableAgent');
		$this->skills->expects($this->never())->method('uninstallFromAgent');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->uninstall('skill-1', 'agent-1')->getStatus());
	}//end testAnUninstallWhoseUserVanishesBeforeTheOwnershipCheckIs404()
}//end class
