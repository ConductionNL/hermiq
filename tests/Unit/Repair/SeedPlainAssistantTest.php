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
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Contract\ObjectSaveOptions as PublishedObjectSaveOptions;

/**
 * Tests for SeedPlainAssistant.
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */
class SeedPlainAssistantTest extends TestCase {

	/**
	 * A stateful object store: what is saved is found on the next run.
	 *
	 * @return ObjectService
	 */
	private function store(): ObjectService {
		return new class() extends ObjectService {
			private string $schema = '';

			public array $objects = [];

			public int $writes = 0;

			public function __construct() {
			}

			public function setRegister(mixed $register): static {
				return $this;
			}

			public function setSchema(mixed $schema): static {
				$this->schema = (string)$schema;
				return $this;
			}

			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				return array_values($this->objects[$this->schema] ?? []);
			}

			public function saveObject(
				array|ObjectEntity $object,
				ObjectSaveOptions|PublishedObjectSaveOptions $options = new ObjectSaveOptions(),
				bool $_rbac = true,
				bool $_multitenancy = true
			): ObjectEntity {
				$this->writes++;
				$schema = (string)$options->target->schema;
				$id = 'seed-' . $this->writes;
				$entity = new ObjectEntity();
				$entity->setUuid($id);
				$entity->setObject(is_array($object) ? $object : $object->getObject());
				$this->objects[$schema][$id] = $entity;
				return $entity;
			}
		};
	}//end store()

	/**
	 * Run the step against the store.
	 *
	 * @param ObjectService $store The store.
	 *
	 * @return void
	 */
	private function runStep(ObjectService $store): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($store);

		(new SeedPlainAssistant(container: $container, logger: new NullLogger()))
			->run(output: $this->createMock(IOutput::class));
	}//end runStep()

	/**
	 * Two runs leave one organisation-shared assistant with no tools and no skills.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testTwoRunsSeedOneSharedAssistantWithoutTools(): void {
		$store = $this->store();
		$this->runStep(store: $store);
		$this->runStep(store: $store);

		$this->assertSame(1, $store->writes, 'A second run writes nothing.');
		$this->assertCount(1, $store->objects['agent']);

		$agent = array_values($store->objects['agent'])[0]->getObject();
		$this->assertSame(SeedPlainAssistant::AGENT_NAME, $agent['name']);
		$this->assertFalse($agent['isPrivate']);
		$this->assertTrue($agent['active']);
		$this->assertSame([], $agent['tools']);
		$this->assertSame([], $agent['skillInstalls']);
		$this->assertStringNotContainsString('hermiq-agent-draft', $agent['prompt']);

	}//end testTwoRunsSeedOneSharedAssistantWithoutTools()

	/**
	 * An existing Assistant, edited or switched off by an admin, is left alone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testAnExistingAssistantIsLeftAlone(): void {
		$store = $this->store();
		$existing = new ObjectEntity();
		$existing->setUuid('agent-x');
		$existing->setObject(['name' => SeedPlainAssistant::AGENT_NAME, 'active' => false]);
		$store->objects['agent'] = ['agent-x' => $existing];

		$this->runStep(store: $store);

		$this->assertSame(0, $store->writes);
		$this->assertFalse($store->objects['agent']['agent-x']->getObject()['active']);

	}//end testAnExistingAssistantIsLeftAlone()

	/**
	 * An agent with another name does not count as the assistant.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testAnotherAgentDoesNotStopTheSeed(): void {
		$store = $this->store();
		$builder = new ObjectEntity();
		$builder->setUuid('agent-b');
		$builder->setObject(['name' => 'Agent builder']);
		$store->objects['agent'] = ['agent-b' => $builder];

		$this->runStep(store: $store);

		$this->assertCount(2, $store->objects['agent']);

	}//end testAnotherAgentDoesNotStopTheSeed()

	/**
	 * The seeded agent passes the real Agent schema fragment.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testTheSeedPassesTheRealSchemaFragment(): void {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'));
		$fragment = $register->components->schemas->Agent;
		unset($fragment->authorization);
		$fragment = json_decode((string)preg_replace('/,?\s*"\$ref":\s*"[^"]*"/', '', (string)json_encode($fragment)));

		$step = new SeedPlainAssistant(container: $this->createMock(ContainerInterface::class), logger: new NullLogger());
		$result = (new Validator())->validate(json_decode((string)json_encode($step->agentObject())), $fragment);

		$this->assertTrue($result->isValid(), 'Agent seed refused by its fragment');
		$this->assertFalse((new Validator())->validate(json_decode('{"name": 5}'), $fragment)->isValid(), 'negative control');

	}//end testTheSeedPassesTheRealSchemaFragment()
}//end class
