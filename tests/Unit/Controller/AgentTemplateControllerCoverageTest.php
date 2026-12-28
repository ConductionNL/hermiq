<?php

/**
 * Coverage tests for AgentTemplateController: every endpoint rethrows an unknown
 * OpenRegister object so the API middleware answers 404 instead of a 400/500.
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

use OCA\Hermiq\Controller\AgentTemplateController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentTemplateServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplateCatalogServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplatePushServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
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
 * Unknown-object coverage for the agent-template controller.
 */
#[CoversClass(\OCA\Hermiq\Controller\AgentTemplateController::class)]
#[UsesClass(\OCA\Hermiq\Service\AgentTemplateGithubRequest::class)]
#[UsesClass(\OCA\Hermiq\Service\AgentTemplateOwnership::class)]
class AgentTemplateControllerCoverageTest extends TestCase {

	private AgentTemplateServiceInterface&MockObject $templates;
	private GitHubTemplateCatalogServiceInterface&MockObject $catalog;
	private GitHubTemplatePushServiceInterface&MockObject $push;
	private AgentAccessServiceInterface&MockObject $agentAccess;
	private SeedCustodyServiceInterface&MockObject $custody;
	private ObjectService&MockObject $objectService;
	private IRequest&MockObject $request;

	/**
	 * Fresh collaborator mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->templates = $this->createMock(AgentTemplateServiceInterface::class);
		$this->catalog = $this->createMock(GitHubTemplateCatalogServiceInterface::class);
		$this->push = $this->createMock(GitHubTemplatePushServiceInterface::class);
		$this->agentAccess = $this->createMock(AgentAccessServiceInterface::class);
		$this->custody = $this->createMock(SeedCustodyServiceInterface::class);
		$this->objectService = $this->createMock(ObjectService::class);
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
		$this->request->method('getParams')->willReturn($params);
	}//end params()

	/**
	 * Alice owns template tpl-1 and agent agent-1.
	 *
	 * @return void
	 */
	private function owned(): void {
		$template = new ObjectEntity();
		$template->setOwner('alice');
		$this->objectService->method('find')->willReturn($template);
		$this->custody->method('actsAsOwner')->willReturn(true);
		$this->agentAccess->method('loadAccessibleAgent')->willReturn(new ObjectEntity());
		$this->agentAccess->method('canUserModifyAgent')->willReturn(true);
	}//end owned()

	/**
	 * The controller for signed-in alice.
	 *
	 * @return AgentTemplateController
	 */
	private function controller(): AgentTemplateController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new AgentTemplateController(
			$this->request,
			$this->templates,
			$this->createMock(ActionAuthServiceInterface::class),
			$session,
			$this->createMock(OrganisationMapper::class),
			$this->createMock(LoggerInterface::class),
			$this->catalog,
			$this->push,
			$this->custody,
			$this->agentAccess,
			$this->objectService
		);
	}//end controller()

	/**
	 * Each endpoint, with the collaborator call that throws an unknown object.
	 *
	 * @return array<string, array{0: callable(self): void, 1: callable(AgentTemplateController): mixed}>
	 */
	public static function unknownObjectCases(): array {
		$gone = new DoesNotExistException('gone');
		return [
			'index' => [
				static fn (self $t) => $t->templates->method('list')->willThrowException($gone),
				static fn (AgentTemplateController $c) => $c->index(),
			],
			'create' => [
				static fn (self $t) => $t->templates->method('create')->willThrowException($gone),
				static fn (AgentTemplateController $c) => $c->create(),
			],
			'update' => [
				static function (self $t) use ($gone): void {
					$t->owned();
					$t->templates->method('update')->willThrowException($gone);
				},
				static fn (AgentTemplateController $c) => $c->update('tpl-1'),
			],
			'destroy' => [
				static function (self $t) use ($gone): void {
					$t->owned();
					$t->objectService->method('deleteObject')->willThrowException($gone);
				},
				static fn (AgentTemplateController $c) => $c->destroy('tpl-1'),
			],
			'export' => [
				static function (self $t) use ($gone): void {
					$t->owned();
					$t->templates->method('exportFromAgent')->willThrowException($gone);
				},
				static fn (AgentTemplateController $c) => $c->export('agent-1'),
			],
			'saveFromAgent' => [
				static function (self $t) use ($gone): void {
					$t->owned();
					$t->templates->method('saveAgentAsTemplate')->willThrowException($gone);
				},
				static fn (AgentTemplateController $c) => $c->saveFromAgent('agent-1'),
			],
			'exportPackage' => [
				static fn (self $t) => $t->templates->method('exportTemplate')->willThrowException($gone),
				static fn (AgentTemplateController $c) => $c->exportPackage('tpl-1'),
			],
			'import' => [
				static function (self $t) use ($gone): void {
					$t->params(['package' => '{"name":"x"}']);
					$t->templates->method('importPackage')->willThrowException($gone);
				},
				static fn (AgentTemplateController $c) => $c->import(),
			],
			'approve' => [
				static fn (self $t) => $t->templates->method('approveQuarantined')->willThrowException($gone),
				static fn (AgentTemplateController $c) => $c->approve('tpl-1'),
			],
			'instantiate' => [
				static fn (self $t) => $t->templates->method('instantiate')->willThrowException($gone),
				static fn (AgentTemplateController $c) => $c->instantiate('tpl-1'),
			],
			'githubSearch' => [
				static fn (self $t) => $t->catalog->method('search')->willThrowException($gone),
				static fn (AgentTemplateController $c) => $c->githubSearch(),
			],
			'githubInstall' => [
				static function (self $t) use ($gone): void {
					$t->params(['owner' => 'acme', 'repo' => 'templates']);
					$t->catalog->method('fetchTemplateFile')->willThrowException($gone);
				},
				static fn (AgentTemplateController $c) => $c->githubInstall(),
			],
			'publishGithub' => [
				static function (self $t) use ($gone): void {
					$t->params(['owner' => 'acme', 'repo' => 'templates', 'credentialId' => 'cred-1']);
					$t->templates->method('exportTemplate')->willReturn('{"name":"x"}');
					$t->push->method('isBrokerAvailable')->willReturn(true);
					$t->push->method('push')->willThrowException($gone);
				},
				static fn (AgentTemplateController $c) => $c->publishGithub('tpl-1'),
			],
		];
	}//end unknownObjectCases()

	/**
	 * An unknown OpenRegister object is rethrown, never turned into a 400/422/500.
	 *
	 * @param callable $arrange Sets up the throwing collaborator.
	 * @param callable $act     Calls the endpoint.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('unknownObjectCases')]
	public function testAnUnknownObjectIsRethrown(callable $arrange, callable $act): void {
		$arrange($this);

		$this->expectException(DoesNotExistException::class);
		$act($this->controller());
	}//end testAnUnknownObjectIsRethrown()
}//end class
