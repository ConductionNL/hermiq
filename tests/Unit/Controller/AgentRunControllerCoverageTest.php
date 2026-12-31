<?php

/**
 * Coverage tests for AgentRunController's edge paths: an anonymous caller, an
 * empty agent reference, a schema that cannot be resolved, a context that cannot
 * be encoded, and the optional skill / resultField parameters.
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

use OCA\Hermiq\Controller\AgentRunController;
use OCA\Hermiq\Kernel\Contracts\AgentContextBuilderInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\AgentRunRequestedEvent;
use OCA\OpenRegister\Mcp\Db\Agent;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge-path coverage for the run-on-object endpoint.
 */
#[CoversClass(\OCA\Hermiq\Controller\AgentRunController::class)]
class AgentRunControllerCoverageTest extends TestCase {

	private IRequest&MockObject $request;
	private ObjectService&MockObject $objectService;
	private AgentMapper&MockObject $agentMapper;
	private SchemaMapper&MockObject $schemaMapper;
	private AgentContextBuilderInterface&MockObject $contextBuilder;
	private LoggerInterface&MockObject $logger;
	private IUserSession&MockObject $session;
	private ?AgentRunRequestedEvent $dispatched = null;

	/**
	 * Alice may read obj-1 and run agent-1.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$object = new ObjectEntity();
		$object->setUuid('object-uuid-1');
		$object->setObject(['title' => 'Permit']);
		$this->objectService->method('find')->willReturn($object);

		$this->agentMapper = $this->createMock(AgentMapper::class);
		$agent = new Agent();
		$agent->setUuid('agent-1');
		$this->agentMapper->method('findByUuid')->willReturn($agent);
		$this->agentMapper->method('canUserAccessAgent')->willReturn(true);

		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->contextBuilder = $this->createMock(AgentContextBuilderInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($user);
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
	 * The controller under test, recording the dispatched event.
	 *
	 * @param IUserSession|null $session Override the session.
	 *
	 * @return AgentRunController
	 */
	private function controller(?IUserSession $session = null): AgentRunController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AgentRunRequestedEvent $event): void {
				$this->dispatched = $event;
			}
		);

		return new AgentRunController(
			$this->request,
			$this->objectService,
			$this->agentMapper,
			$this->schemaMapper,
			$this->contextBuilder,
			$dispatcher,
			($session ?? $this->session),
			$l10n,
			$this->logger
		);
	}//end controller()

	/**
	 * A schema whose configuration is the given array.
	 *
	 * @return void
	 */
	private function resolvableSchema(): void {
		$schema = $this->createMock(Schema::class);
		$schema->method('getConfiguration')->willReturn([]);
		$this->schemaMapper->method('find')->willReturn($schema);
	}//end resolvableSchema()

	public function testAnAnonymousCallerIs401(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$this->objectService->expects($this->never())->method('find');

		$response = $this->controller($session)->runOnObject('agent-1');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame('Authentication required', $response->getData()['error']);
	}//end testAnAnonymousCallerIs401()

	public function testAnEmptyAgentReferenceIsNotFoundWithoutALookup(): void {
		$this->params(['register' => 'reg', 'schema' => 'sch', 'objectId' => 'obj-1']);
		$this->agentMapper->expects($this->never())->method('findByUuid');

		$response = $this->controller()->runOnObject('');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('Agent not found', $response->getData()['error']);
	}//end testAnEmptyAgentReferenceIsNotFoundWithoutALookup()

	public function testAnUnresolvableSchemaRunsOnTheBarePromptWithNoContext(): void {
		$this->params(['register' => 'reg', 'schema' => 'sch', 'objectId' => 'obj-1', 'prompt' => 'Summarise']);
		$this->schemaMapper->method('find')->willThrowException(new RuntimeException('no schema'));
		$this->contextBuilder->expects($this->never())->method('build');
		$logged = [];
		$this->logger->method('info')->willReturnCallback(
			static function (string $message) use (&$logged): void {
				$logged[] = $message;
			}
		);

		$response = $this->controller()->runOnObject('agent-1');

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame('Summarise', $this->dispatched->getPrompt());
		$this->assertStringContainsString('schema not resolvable for context allowlist; using empty context: no schema', $logged[0]);
	}//end testAnUnresolvableSchemaRunsOnTheBarePromptWithNoContext()

	public function testAPromptIsFollowedByTheGroundingContext(): void {
		$this->params(
			[
				'register' => 'reg',
				'schema' => 'sch',
				'objectId' => 'obj-1',
				'prompt' => 'Summarise',
				'skill' => '  triage  ',
				'resultField' => 'summary',
			]
		);
		$this->resolvableSchema();
		$this->contextBuilder->method('build')->willReturn(['title' => 'Permit']);

		$this->controller()->runOnObject('agent-1');

		$this->assertSame(
			"Summarise\n\nObject context (allowlisted fields only):\n{\n    \"title\": \"Permit\"\n}",
			$this->dispatched->getPrompt()
		);
		$this->assertSame('triage', $this->dispatched->getSkill());
		$this->assertSame('summary', $this->dispatched->getResultField());
	}//end testAPromptIsFollowedByTheGroundingContext()

	public function testAContextThatCannotBeEncodedGroundsOnAnEmptyObject(): void {
		$this->params(['register' => 'reg', 'schema' => 'sch', 'objectId' => 'obj-1', 'skill' => '   ', 'resultField' => 7]);
		$this->resolvableSchema();
		$this->contextBuilder->method('build')->willReturn(['title' => "\xB1\x31"]);

		$this->controller()->runOnObject('agent-1');

		$this->assertSame("Object context (allowlisted fields only):\n{}", $this->dispatched->getPrompt());
		$this->assertNull($this->dispatched->getSkill());
		$this->assertSame('agentResult', $this->dispatched->getResultField());
	}//end testAContextThatCannotBeEncodedGroundsOnAnEmptyObject()
}//end class
