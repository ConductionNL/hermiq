<?php

/**
 * Hermiq SeedPlainAssistant repair step.
 *
 * Seeds one plain "Assistant" agent: shared with the organisation, no tools,
 * no skills. The AI companion in every app starts on the first agent hermiq
 * lists, so a fresh instance answers an ordinary question plainly instead of
 * with the Agent builder's draft block.
 *
 * Idempotent by name: an existing agent named "Assistant" is left as it is, so
 * an admin's edit or switch-off survives every upgrade.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Seed the plain Assistant agent.
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */
class SeedPlainAssistant implements IRepairStep {
	use \OCA\Hermiq\Repair\Support\RunsUnderSystemIdentity;

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * The agent schema slug.
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * The seeded agent's name.
	 */
	public const AGENT_NAME = 'Assistant';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container OpenRegister's services, resolved lazily.
	 * @param LoggerInterface    $logger    PSR-3 logger.
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The repair step's name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function getName(): string {
		return 'Seed the plain Assistant agent (companion-starts-on-a-plain-assistant)';
	}//end getName()

	/**
	 * Seed the assistant when it is missing; never fails the upgrade.
	 *
	 * @param IOutput $output Progress reporting.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function run(IOutput $output): void {
		try {
			$objectService = $this->container->get(ObjectService::class);
		} catch (Throwable $e) {
			$output->warning('OpenRegister not available, skipping the Assistant seed.');
			$this->logger->warning('[hermiq] Assistant seed skipped: ' . $e->getMessage());
			return;
		}

		$this->withSystemIdentity(
			objectService: $objectService,
			work: function () use ($objectService, $output): void {
				$this->seed(objectService: $objectService, output: $output);
			}
		);
	}//end run()

	/**
	 * The seeded agent: shared with the organisation, no tools, no skills.
	 *
	 * Public so a test can assert the posture without a live OpenRegister.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function agentObject(): array {
		return [
			'name' => self::AGENT_NAME,
			'description' => 'Answers your questions and helps with writing. Uses no tools.',
			'icon' => 'ChatOutline',
			'active' => true,
			'isPrivate' => false,
			'tools' => [],
			'delegationAllowlist' => [],
			'maxToolCalls' => 5,
			'skillInstalls' => [],
			'prompt' => 'You are a helpful assistant in this Nextcloud. Answer the question plainly and briefly. '
				. 'You have no tools: when a question needs data you cannot see, say so and suggest where to look.',
			'enableRag' => false,
			'searchObjects' => false,
			'searchFiles' => false,
		];
	}//end agentObject()

	/**
	 * Seed the agent unless one with its name exists.
	 *
	 * @param ObjectService $objectService OpenRegister's ObjectService.
	 * @param IOutput       $output        Progress reporting.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	private function seed(ObjectService $objectService, IOutput $output): void {
		try {
			if ($this->exists(objectService: $objectService) === true) {
				$output->info('Assistant already present, left as it is.');
				return;
			}

			$objectService->saveObject(
				object: $this->agentObject(),
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA)),
				_rbac: false,
				_multitenancy: false
			);

			$output->info('Assistant seeded.');
		} catch (Throwable $e) {
			$output->warning('Could not seed the Assistant: ' . $e->getMessage());
			$this->logger->error('[hermiq] Assistant seed failed: ' . $e->getMessage());
		}
	}//end seed()

	/**
	 * Whether an agent with the seeded name exists (system context, no RBAC).
	 *
	 * @param ObjectService $objectService The object service.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	private function exists(ObjectService $objectService): bool {
		$objects = $objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::AGENT_SCHEMA)
			->findAll(
				config: ['filters' => ['name' => self::AGENT_NAME], 'limit' => 50],
				_rbac: false,
				_multitenancy: false
			);

		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity && (string)($object->getObject()['name'] ?? '') === self::AGENT_NAME) {
				return true;
			}
		}

		return false;
	}//end exists()
}//end class
