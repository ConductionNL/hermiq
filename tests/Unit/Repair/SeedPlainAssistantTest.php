<?php

/**
 * The plain Assistant seed (companion-starts-on-a-plain-assistant): one
 * organisation-shared agent with no tools and no skills, however often the
 * step runs, and an admin's edit is never overwritten.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\SeedPlainAssistant;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for SeedPlainAssistant.
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */
class SeedPlainAssistantTest extends TestCase {

	/**
	 * The agents in the store, by uuid.
	 *
	 * @var array<string, ObjectEntity>
	 */
	private array $agents = [];

	/**
	 * How many objects the step wrote.
	 *
	 * @var integer
	 */
	private int $writes = 0;

	/**
	 * A store whose saved agents are found on the next run.
	 *
	 * @return ObjectService
	 */
	private function store(): ObjectService {
		$store = $this->createMock(originalClassName: ObjectService::class);
		$store->method('setRegister')->willReturnSelf();
		$store->method('setSchema')->willReturnSelf();
		$store->method('runAsSystem')->willReturnCallback(callback: static fn (callable $work): mixed => $work());
		$store->method('findAll')->willReturnCallback(callback: fn (): array => array_values($this->agents));
		$store->method('saveObject')->willReturnCallback(
			callback: function (array $object): ObjectEntity {
				$this->writes++;
				$entity = new ObjectEntity();
				$entity->setUuid('seed-' . $this->writes);
				$entity->setObject($object);
				$this->agents[$entity->getUuid()] = $entity;
				return $entity;
			}
		);

		return $store;

	}//end store()

	/**
	 * Run the step against the store.
	 *
	 * @return void
	 */
	private function runStep(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn(value: $this->store());

		$step = new SeedPlainAssistant(container: $container, logger: new NullLogger());
		$step->run(output: $this->createMock(originalClassName: IOutput::class));

	}//end runStep()

	/**
	 * A stored agent.
	 *
	 * @param string               $uuid Its id.
	 * @param array<string, mixed> $data Its payload.
	 *
	 * @return void
	 */
	private function stored(string $uuid, array $data): void {
		$agent = new ObjectEntity();
		$agent->setUuid($uuid);
		$agent->setObject($data);
		$this->agents[$uuid] = $agent;

	}//end stored()

	/**
	 * Two runs leave one organisation-shared assistant with no tools and no skills.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testTwoRunsSeedOneSharedAssistantWithoutTools(): void {
		$this->runStep();
		$this->runStep();

		$this->assertSame(expected: 1, actual: $this->writes, message: 'A second run writes nothing.');
		$agent = array_values($this->agents)[0]->getObject();
		$this->assertSame(expected: SeedPlainAssistant::AGENT_NAME, actual: $agent['name']);
		$this->assertFalse(condition: $agent['isPrivate']);
		$this->assertTrue(condition: $agent['active']);
		$this->assertSame(expected: [], actual: $agent['tools']);
		$this->assertSame(expected: [], actual: $agent['skillInstalls']);
		$this->assertStringNotContainsString(needle: 'hermiq-agent-draft', haystack: $agent['prompt']);

	}//end testTwoRunsSeedOneSharedAssistantWithoutTools()

	/**
	 * An existing Assistant, edited or switched off by an admin, is left alone;
	 * another agent does not count as the assistant.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testAnExistingAssistantIsLeftAloneAndOthersDoNotCount(): void {
		$this->stored(uuid: 'agent-x', data: ['name' => SeedPlainAssistant::AGENT_NAME, 'active' => false]);
		$this->runStep();

		$this->assertSame(expected: 0, actual: $this->writes);
		$this->assertFalse(condition: $this->agents['agent-x']->getObject()['active']);

		$this->agents = [];
		$this->stored(uuid: 'agent-b', data: ['name' => 'Agent builder']);
		$this->runStep();

		$this->assertCount(expectedCount: 2, haystack: $this->agents);

	}//end testAnExistingAssistantIsLeftAloneAndOthersDoNotCount()

	/**
	 * The seeded agent passes the real Agent schema fragment.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testTheSeedPassesTheRealSchemaFragment(): void {
		$register = json_decode(json: (string)file_get_contents(filename: __DIR__ . '/../../../lib/Settings/hermiq_register.json'));
		$fragment = $register->components->schemas->Agent;
		unset($fragment->authorization);
		$fragment = json_decode(
			json: (string)preg_replace(pattern: '/,?\s*"\$ref":\s*"[^"]*"/', replacement: '', subject: (string)json_encode(value: $fragment))
		);

		$step = new SeedPlainAssistant(container: $this->createMock(originalClassName: ContainerInterface::class), logger: new NullLogger());
		$seed = json_decode(json: (string)json_encode(value: $step->agentObject()));

		$valid = (new Validator())->validate(data: $seed, schema: $fragment)->isValid();
		$control = (new Validator())->validate(data: json_decode(json: '{"name": 5}'), schema: $fragment)->isValid();

		$this->assertTrue(condition: $valid, message: 'Agent seed refused by its fragment');
		$this->assertFalse(condition: $control, message: 'negative control');

	}//end testTheSeedPassesTheRealSchemaFragment()

	/**
	 * Without OpenRegister the step warns and returns; the upgrade goes on.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testWithoutOpenRegisterTheStepWarnsAndWritesNothing(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(exception: new \RuntimeException('no openregister'));
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains(string: 'OpenRegister is not available'));

		$step = new SeedPlainAssistant(container: $container, logger: new NullLogger());
		$step->run(output: $output);

		$this->assertSame(expected: 0, actual: $this->writes);

	}//end testWithoutOpenRegisterTheStepWarnsAndWritesNothing()

	/**
	 * A failed write is a warning, never a failed upgrade.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testAFailedWriteIsAWarning(): void {
		$store = $this->createMock(originalClassName: ObjectService::class);
		$store->method('setRegister')->willReturnSelf();
		$store->method('setSchema')->willReturnSelf();
		$store->method('runAsSystem')->willReturnCallback(callback: static fn (callable $work): mixed => $work());
		$store->method('findAll')->willReturn(value: []);
		$store->method('saveObject')->willThrowException(exception: new \RuntimeException('write refused'));
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn(value: $store);
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains(string: 'write refused'));

		$step = new SeedPlainAssistant(container: $container, logger: new NullLogger());
		$step->run(output: $output);

	}//end testAFailedWriteIsAWarning()
}//end class
