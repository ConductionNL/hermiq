<?php

/**
 * RecordSummaryService: missing references, unreadable agents and the guardrail filters.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Assistant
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

namespace OCA\Hermiq\Tests\Unit\Service\Assistant;

use OCA\Hermiq\Service\AiFeature\AiFeatureLookup;
use OCA\Hermiq\Service\AppAssistantResolver;
use OCA\Hermiq\Service\Assistant\AssistantPromptLibrary;
use OCA\Hermiq\Service\Assistant\RecordSummaryService;
use OCA\Hermiq\Service\Engine\AppRegisterScope;
use OCA\Hermiq\Service\Engine\ResponseGenerationHandler;
use OCA\Hermiq\Service\GuardrailBlockedException;
use OCA\Hermiq\Service\GuardrailPolicyService;
use OCA\Hermiq\Tests\Support\ResponseTurnArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Assistant\RecordSummaryService::class)]
#[UsesClass(\OCA\Hermiq\Service\Agent\AgentAvailability::class)]
#[UsesClass(\OCA\Hermiq\Service\Assistant\SummaryWrite::class)]
#[UsesClass(\OCA\Hermiq\Service\GuardrailBlockedException::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ResponseTurnRun::class)]
final class RecordSummaryServiceCoverageTest extends TestCase {

	private const AGENT = 'agent-1';

	/**
	 * What reading the agent gives (an exception is thrown).
	 *
	 * @var mixed
	 */
	private mixed $agentRead = null;

	/**
	 * The text the model was given.
	 *
	 * @var string|null
	 */
	private ?string $modelText = null;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Fresh state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$agent = new ObjectEntity();
		$agent->setUuid(self::AGENT);
		$agent->setOrganisation('org-1');
		$agent->setObject(['name' => 'Helper', 'active' => true]);
		$this->agentRead = $agent;
	}//end setUp()

	/**
	 * The service.
	 *
	 * @param GuardrailPolicyService|null $guardrails The guardrail service.
	 *
	 * @return RecordSummaryService
	 */
	private function service(?GuardrailPolicyService $guardrails = null): RecordSummaryService {
		$record = new ObjectEntity();
		$record->setUuid('rec-1');
		$record->setRegister('12');
		$record->setVersion('1.0.0');
		$record->setObject(['title' => 'Playground']);

		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturn([]);
		$objects->method('find')->willReturnCallback(
			function (int|string $id) use ($record): mixed {
				if ((string)$id !== self::AGENT) {
					return $record;
				}

				if ($this->agentRead instanceof \Throwable) {
					throw $this->agentRead;
				}

				return $this->agentRead;
			}
		);
		$objects->method('saveObject')->willReturnCallback(static fn (array $object): ObjectEntity => new ObjectEntity());

		$feature = new ObjectEntity();
		$feature->setObject(['lifecycle' => 'enabled']);
		$features = $this->createMock(AiFeatureLookup::class);
		$features->method('findBySlugForGate')->willReturn($feature);

		$resolver = $this->createMock(AppAssistantResolver::class);
		$resolver->method('resolve')->willReturn(self::AGENT);

		$model = $this->createMock(ResponseGenerationHandler::class);
		$model->method('generateResponse')->willReturnCallback(ResponseTurnArgs::spread(
			function (string $userMessage, array $context): string {
				$this->modelText = (string)$context['text'];
				return ' raw reply ';
			}
		));

		return new RecordSummaryService(
			objectService: $objects,
			resolver: $resolver,
			registerScope: $this->createMock(AppRegisterScope::class),
			features: $features,
			prompts: $this->createMock(AssistantPromptLibrary::class),
			responseHandler: $model,
			logger: $this->logger,
			guardrailPolicyService: $guardrails,
		);
	}//end service()

	/**
	 * Summarise the fixed record.
	 *
	 * @param RecordSummaryService $service The service.
	 *
	 * @return array<string, mixed>
	 */
	private static function summarise(RecordSummaryService $service): array {
		return $service->summarise(userId: 'alice', register: 'subsidies', schema: 'application', objectId: 'rec-1');
	}//end summarise()

	/**
	 * A missing reference is a 400.
	 *
	 * @return void
	 */
	public function testAMissingReferenceIsA400(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(400);
		$this->expectExceptionMessage('register, schema and objectId are required');
		$this->service()->status(userId: 'alice', register: 'subsidies', schema: '', objectId: 'rec-1');
	}//end testAMissingReferenceIsA400()

	/**
	 * An agent that cannot be read is logged and means no agent answers.
	 *
	 * @return void
	 */
	public function testAnUnreadableAgentIsLoggedAndAnswersNothing(): void {
		$this->agentRead = new RuntimeException('db down');
		$this->logger->expects($this->once())->method('warning')->with('[RecordSummaryService] Agent agent-1 could not be read: db down');

		$status = $this->service()->status(userId: 'alice', register: 'subsidies', schema: 'application', objectId: 'rec-1');

		$this->assertTrue($status['enabled']);
		$this->assertNull($status['agent']);
	}//end testAnUnreadableAgentIsLoggedAndAnswersNothing()

	/**
	 * An agent that no longer exists means no agent, so summarising is a 409.
	 *
	 * @return void
	 */
	public function testAMissingAgentIsNoAgent(): void {
		$this->agentRead = null;
		$this->logger->expects($this->never())->method('warning');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(409);
		self::summarise(service: $this->service());
	}//end testANonObjectAgentIsNoAgent()

	/**
	 * The guardrail filters the record text going in and the reply coming out.
	 *
	 * @return void
	 */
	public function testTheGuardrailFiltersTheRecordAndTheReply(): void {
		$guardrails = $this->createMock(GuardrailPolicyService::class);
		$guardrails->method('effectivePolicyFor')->with('org-1')->willReturn(['pii' => true]);
		$guardrails->expects($this->once())->method('filterInput')->willReturn(['blocked' => false, 'text' => 'FILTERED RECORD']);
		$guardrails->expects($this->once())->method('filterOutput')->with(['pii' => true], ' raw reply ')->willReturn(['text' => ' clean reply ']);

		$view = self::summarise(service: $this->service(guardrails: $guardrails));

		$this->assertSame('FILTERED RECORD', $this->modelText);
		$this->assertSame('clean reply', $view['summary']);
	}//end testTheGuardrailFiltersTheRecordAndTheReply()

	/**
	 * A record the guardrail blocks never reaches the model.
	 *
	 * @return void
	 */
	public function testABlockedRecordNeverReachesTheModel(): void {
		$guardrails = $this->createMock(GuardrailPolicyService::class);
		$guardrails->method('effectivePolicyFor')->willReturn(['pii' => true]);
		$guardrails->method('filterInput')->willReturn(['blocked' => true, 'reason' => 'pii', 'text' => '']);

		try {
			self::summarise(service: $this->service(guardrails: $guardrails));
			$this->fail('expected the guardrail to block');
		} catch (GuardrailBlockedException $e) {
			$this->assertSame(422, $e->getCode());
			$this->assertStringContainsString('(pii)', $e->getMessage());
		}

		$this->assertNull($this->modelText);
	}//end testABlockedRecordNeverReachesTheModel()
}//end class
