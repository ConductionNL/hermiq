<?php

/**
 * Coverage tests for EvalRunController's ownership guards: a dataset that is not
 * an object, a missing or unloadable agent, a malformed skill list and an
 * unreadable linked skill all refuse the run without starting it.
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

use OCA\Hermiq\Controller\EvalRunController;
use OCA\Hermiq\Kernel\Contracts\EvalRunServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Db\Agent;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Guard coverage for starting an eval run.
 */
#[CoversClass(\OCA\Hermiq\Controller\EvalRunController::class)]
class EvalRunControllerCoverageTest extends TestCase {

	private ObjectService&MockObject $objectService;
	private AgentMapper&MockObject $agents;
	private EvalRunServiceInterface&MockObject $runs;

	/**
	 * Alice owns everything she can load; the run service must never start.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->agents = $this->createMock(AgentMapper::class);
		$this->runs = $this->createMock(EvalRunServiceInterface::class);
		$this->runs->expects($this->never())->method('run');
	}//end setUp()

	/**
	 * The controller for alice with the given request parameters.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return EvalRunController
	 */
	private function controller(array $params): EvalRunController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));
		$custody = $this->createMock(SeedCustodyServiceInterface::class);
		$custody->method('actsAsOwner')->willReturn(true);

		return new EvalRunController(
			$request,
			$this->objectService,
			$this->agents,
			$session,
			$this->runs,
			$custody,
			$this->createMock(LoggerInterface::class)
		);
	}//end controller()

	/**
	 * Serve the dataset (ds-1) and, for every other id, the given answer.
	 *
	 * @param array<string, mixed> $data  The dataset object data.
	 * @param mixed                $other Callable for other ids.
	 *
	 * @return void
	 */
	private function dataset(array $data, ?callable $other = null): void {
		$dataset = new ObjectEntity();
		$dataset->setUuid('ds-1');
		$dataset->setOwner('alice');
		$dataset->setObject($data);
		$this->objectService->method('find')->willReturnCallback(
			static fn (mixed $id): mixed => ($id === 'ds-1' ? $dataset : ($other === null ? null : $other($id)))
		);
	}//end dataset()

	/**
	 * Agent agent-1 loads.
	 *
	 * @return void
	 */
	private function agent(): void {
		$agent = new Agent();
		$agent->setUuid('agent-1');
		$agent->setOwner('alice');
		$this->agents->method('findByUuid')->willReturn($agent);
	}//end agent()

	public function testADatasetThatIsNotAnObjectIsNotFound(): void {
		$this->objectService->method('find')->willReturn(null);

		$response = $this->controller(['agentId' => 'agent-1'])->run('ds-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Dataset not found'], $response->getData());
	}//end testADatasetThatIsNotAnObjectIsNotFound()

	public function testARunWithoutAnAgentIsNotFoundWithoutALookup(): void {
		$this->dataset([]);
		$this->agents->expects($this->never())->method('findByUuid');

		$response = $this->controller([])->run('ds-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Agent not found'], $response->getData());
	}//end testARunWithoutAnAgentIsNotFoundWithoutALookup()

	public function testAnAgentThatCannotBeLoadedIsNotFound(): void {
		$this->dataset([]);
		$this->agents->method('findByUuid')->willThrowException(new RuntimeException('no agent'));

		$response = $this->controller(['agentId' => 'agent-9'])->run('ds-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Agent not found'], $response->getData());
	}//end testAnAgentThatCannotBeLoadedIsNotFound()

	public function testABaselineOverAMalformedSkillListIsRefused(): void {
		$this->dataset(['skillRefs' => 'skill-1']);
		$this->agent();

		$response = $this->controller(['agentId' => 'agent-1', 'baseline' => 'true'])->run('ds-1');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => 'Baseline mode requires a dataset with linked skills'], $response->getData());
	}//end testABaselineOverAMalformedSkillListIsRefused()

	public function testABaselineOverAnUnreadableSkillIsNotFound(): void {
		$this->dataset(
			['skillRefs' => ['skill-1']],
			static function (): never {
				throw new RuntimeException('skill gone');
			}
		);
		$this->agent();

		$response = $this->controller(['agentId' => 'agent-1', 'baseline' => true])->run('ds-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Not found'], $response->getData());
	}//end testABaselineOverAnUnreadableSkillIsNotFound()
}//end class
