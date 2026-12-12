<?php

/**
 * Hermiq Seed AiFeatures Repair Step.
 *
 * Idempotently seeds a small set of realistic `AiFeature` governance objects (EU AI Act
 * registration inventory) on install/upgrade. Each object is written through
 * OpenRegister's ObjectService single write-path (ADR-001, ADR-004) — never a bespoke
 * insert — so tenancy and the hash-chained AuditTrail are inherited. Re-running is safe:
 * a feature whose `slug` already exists is skipped. Runs after InitializeSettings (which
 * imports the `aifeature` schema); OpenRegister is resolved lazily so the step no-ops
 * gracefully when OpenRegister is not installed.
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
 * @spec openspec/changes/archive/2026-09-06-ai-feature-governance-register/tasks.md#5-seed-data-adr-001-adr-003-single-write-path
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\Hermiq\Repair\Support\AiFeatureRows;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Seed the realistic AiFeature governance objects via ObjectService (idempotent).
 *
 * @spec openspec/changes/archive/2026-09-06-ai-feature-governance-register/tasks.md#task-5-1
 */
class SeedAiFeatures implements IRepairStep {
	use \OCA\Hermiq\Repair\Support\RunsUnderSystemIdentity;

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for AiFeature objects.
	 *
	 * @var string
	 */
	private const AIFEATURE_SCHEMA = 'agentaifeature';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server container for lazy ObjectService resolution.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Repair-step name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-09-06-ai-feature-governance-register/tasks.md#task-5-1
	 */
	public function getName(): string {
		return 'Seed AI-feature governance register (ai-feature-governance-register)';
	}//end getName()

	/**
	 * Seed the AiFeature objects that do not yet exist (by slug).
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-ai-feature-governance-register/tasks.md#task-5-1
	 */
	public function run(IOutput $output): void {
		try {
			$objectService = $this->container->get(ObjectService::class);
		} catch (Throwable $e) {
			$output->warning('OpenRegister not available — skipping AI-feature seed.');
			$this->logger->warning('[hermiq] AiFeature seed skipped: ' . $e->getMessage());
			return;
		}

		// Under a system identity: an upgrade has no session, and OpenRegister
		// refuses `create` for 'Anonymous'. The per-call `_rbac: false` below is
		// NOT sufficient on its own — measured in a sibling app, a step with a
		// flag on every one of its own writes still failed eight times, because
		// the refusals arrive from writes further down the call chain where no
		// per-call flag reaches.
		$this->withSystemIdentity(
			objectService: $objectService,
			work: function () use ($objectService, $output): void {
				$this->seedFeatureRows(objectService: $objectService, output: $output);
			}
		);
	}//end run()

	/**
	 * Seed the AI features that are not present yet.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param IOutput $output Progress reporting.
	 *
	 * @return void
	 */
	private function seedFeatureRows(object $objectService, IOutput $output): void {
		$seeded = 0;
		foreach ($this->seedFeatures() as $feature) {
			try {
				if ($this->slugExists(objectService: $objectService, slug: $feature['slug']) === true) {
					continue;
				}

				$objectService->saveObject(
					object: $feature,
					options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AIFEATURE_SCHEMA)),
					_rbac: false,
					_multitenancy: false
				);
				$seeded++;
			} catch (Throwable $e) {
				$output->warning('Could not seed AI feature "' . $feature['slug'] . '": ' . $e->getMessage());
				$this->logger->error('[hermiq] AiFeature seed failed for ' . $feature['slug'] . ': ' . $e->getMessage());
			}//end try
		}//end foreach

		$output->info('AI-feature seed complete (' . $seeded . ' new).');

	}//end seedFeatureRows()

	/**
	 * The realistic AiFeature seed payloads.
	 *
	 * @return array<int, array<string, mixed>> The seed objects.
	 *
	 * @spec openspec/changes/archive/2026-09-06-ai-feature-governance-register/tasks.md#task-5-1
	 * @spec openspec/changes/archive/2026-12-06-chat-translate-a-recording/tasks.md#task-2-the-feature-its-residency-and-the-pre-start-notice
	 */
	private function seedFeatures(): array {
		return [
			[
				'slug' => 'autonomous-agent-run',
				'name' => 'Autonomous agent run',
				'description' => 'An agent runs autonomously on a schedule and may act without a per-run human prompt.',
				'riskCategory' => 'high',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				'slug' => 'skill-code-execution',
				'name' => 'Skill code execution',
				'description' => 'An installed skill executes code as part of an agent run.',
				'riskCategory' => 'high',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				'slug' => 'agent-code-execution',
				'name' => 'Agent code execution',
				'description' => 'An agent runs code it wrote in an isolated sandbox.',
				'riskCategory' => 'high',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				'slug' => 'chat-companion',
				'name' => 'Chat companion',
				'description' => 'A conversational assistant that answers user questions with limited autonomy.',
				'riskCategory' => 'limited',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				// Registered separately from the chat companion on purpose. That one
				// helps the person behind the desk; this one stands in front of it and
				// files on a citizen's behalf, which is not a minimal-risk act and the
				// register has to be able to say so independently.
				'slug' => 'conversational-intake',
				'name' => 'Conversational intake',
				'description' => 'A conversation with a citizen who has no record yet, which either answers them '
					. 'or files a request on their behalf through the owning app.',
				'riskCategory' => 'high',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				// Chat-attachments-and-images D7: off until the organisation's DPO
				// acknowledges it, like every other seeded feature.
				'slug' => 'image-generation',
				'name' => 'Create images in chat',
				'description' => 'Creates an image from a description through the instance\'s text-to-image provider. '
					. 'Every image is saved in the requester\'s Files and tagged Agent authored.',
				'riskCategory' => 'limited',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				// Chat-translate-a-recording D2: off until the organisation's DPO
				// acknowledges it. Its binding and required residency govern the one
				// step that may leave the instance, the translation of the transcript.
				'slug' => 'speech-translation',
				'name' => 'Translate a recording',
				'description' => 'Transcribes a recording on this server, translates the text with the model bound to this '
					. 'feature, and speaks the translation. The spoken result is saved in the requester\'s Files and '
					. 'tagged Agent authored.',
				'riskCategory' => 'limited',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				// Tools-browser-and-computer-use D4: a screen can show anything, and
				// it goes to the model provider, so high-risk and off until the DPO
				// acknowledges it. A tool grant alone never unlocks it.
				'slug' => 'computer-use',
				'name' => 'Computer use',
				'description' => 'An agent operates a desktop application on a registered machine by looking at its screen and clicking.',
				'riskCategory' => 'high',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
			[
				// Delivery-public-web-chat D5: an organisation decides to go public,
				// so the public chat channel stays off until the DPO acknowledges it.
				'slug' => 'public-chat',
				'name' => 'Public web chat',
				'description' => 'An agent answers visitors of a public website or portal who have not signed in, '
					. 'only from content the organisation declared public, without tools.',
				'riskCategory' => 'limited',
				'lifecycle' => 'disabled',
				'tenantId' => '',
			],
		];

	}//end seedFeatures()

	/**
	 * Whether an AiFeature with the given slug already exists (system context, no RBAC).
	 *
	 * @param ObjectService $objectService The OpenRegister object service.
	 * @param string $slug The feature slug.
	 *
	 * @return bool True when a matching object exists.
	 *
	 * @spec openspec/changes/archive/2026-09-06-ai-feature-governance-register/tasks.md#task-5-1
	 */
	private function slugExists(ObjectService $objectService, string $slug): bool {
		return (new AiFeatureRows(objectService: $objectService))->exists(slug: $slug);
	}//end slugExists()
}//end class
