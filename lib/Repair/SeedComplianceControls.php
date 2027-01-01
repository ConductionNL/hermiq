<?php

/**
 * Hermiq Seed Compliance Controls Repair Step.
 *
 * Idempotently seeds the compliance-control-packs catalogue on install/upgrade: 3
 * `ControlFramework` rows (EU AI Act, ISO/IEC 42001, NIST AI RMF) and their ~10
 * `Control` rows, each written through OpenRegister's ObjectService single write-path
 * (ADR-001, ADR-004) — never a bespoke insert. Re-running is safe: a framework/control
 * whose `slug`/`controlId` already exists is skipped. Runs after InitializeSettings
 * (which imports the `agentcontrolframework`/`agentcompliancecontrol` schemas);
 * OpenRegister is resolved lazily so the step no-ops gracefully when OpenRegister is
 * not installed, mirroring SeedAiFeatures.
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
 * @spec openspec/changes/archive/2026-07-13-compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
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
 * Seed the compliance-control-packs catalogue via ObjectService (idempotent).
 *
 * @spec openspec/changes/archive/2026-07-13-compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
 */
class SeedComplianceControls implements IRepairStep {
	use \OCA\Hermiq\Repair\Support\RunsUnderSystemIdentity;

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for ControlFramework objects.
	 *
	 * @var string
	 */
	private const FRAMEWORK_SCHEMA = 'agentcontrolframework';

	/**
	 * Schema slug for Control objects.
	 *
	 * @var string
	 */
	private const CONTROL_SCHEMA = 'agentcompliancecontrol';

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
	 * @spec openspec/changes/archive/2026-07-13-compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
	 */
	public function getName(): string {
		return 'Seed compliance-control-packs catalogue (EU AI Act, ISO/IEC 42001, NIST AI RMF)';
	}//end getName()

	/**
	 * Seed the ControlFramework and Control objects that do not yet exist.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-13-compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
	 */
	public function run(IOutput $output): void {
		try {
			$objectService = $this->container->get(ObjectService::class);
		} catch (Throwable $e) {
			$output->warning('OpenRegister not available — skipping compliance-control-packs seed.');
			$this->logger->warning('[hermiq] Compliance control seed skipped: ' . $e->getMessage());
			return;
		}

		// Under a system identity: an upgrade has no session, and OpenRegister
		// refuses `create` for 'Anonymous'. A per-call `_rbac: false` is NOT
		// sufficient on its own — measured in a sibling app, a step with a flag
		// on every one of its own writes still failed eight times, because the
		// refusals arrive from writes further down the call chain.
		$this->withSystemIdentity(
			objectService: $objectService,
			work: function () use ($objectService, $output): void {
				$this->seedPacks(objectService: $objectService, output: $output);
			}
		);
	}//end run()

	/**
	 * Seed the frameworks and controls that are not present yet.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param IOutput $output Progress reporting.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-the-latest-bias-check-is-visible-as-evidence-req-biaseval-004
	 */
	private function seedPacks(object $objectService, IOutput $output): void {
		$frameworksSeeded = $this->seedFrameworkRows(objectService: $objectService, output: $output);
		$controlsSeeded   = $this->seedControlRows(objectService: $objectService, output: $output);

		$output->info(
			'Compliance-control-packs seed complete (' . $frameworksSeeded . ' framework(s), ' . $controlsSeeded . ' control(s) new).'
		);
	}//end seedPacks()

	/**
	 * Seed every missing control framework; one failure is reported and the others continue.
	 *
	 * @param object  $objectService OpenRegister's ObjectService.
	 * @param IOutput $output        Progress reporting.
	 *
	 * @return int How many frameworks were new.
	 */
	private function seedFrameworkRows(object $objectService, IOutput $output): int {
		$seeded = 0;
		foreach ($this->seedFrameworks() as $framework) {
			try {
				if ($this->seedFramework(objectService: $objectService, framework: $framework) === true) {
					$seeded++;
				}
			} catch (Throwable $e) {
				$output->warning('Could not seed control framework "' . $framework['slug'] . '": ' . $e->getMessage());
				$this->logger->error('[hermiq] ControlFramework seed failed for ' . $framework['slug'] . ': ' . $e->getMessage());
			}
		}

		return $seeded;
	}//end seedFrameworkRows()

	/**
	 * Save one control framework unless its slug exists.
	 *
	 * @param object               $objectService OpenRegister's ObjectService.
	 * @param array<string, mixed> $framework     The framework row.
	 *
	 * @return bool Whether it was new.
	 */
	private function seedFramework(object $objectService, array $framework): bool {
		if ($this->frameworkSlugExists(objectService: $objectService, slug: $framework['slug']) === true) {
			return false;
		}

		$objectService->saveObject(
			object: $framework,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::FRAMEWORK_SCHEMA)),
			_rbac: false,
			_multitenancy: false
		);
		return true;
	}//end seedFramework()

	/**
	 * Seed every missing control, the bias-testing ones included; one failure is reported and the others continue.
	 *
	 * @param object  $objectService OpenRegister's ObjectService.
	 * @param IOutput $output        Progress reporting.
	 *
	 * @return int How many controls were new.
	 */
	private function seedControlRows(object $objectService, IOutput $output): int {
		$seeded = 0;
		foreach ([...$this->seedControls(), ...$this->biasTestingControls()] as $control) {
			try {
				if ($this->seedControl(objectService: $objectService, control: $control) === true) {
					$seeded++;
				}
			} catch (Throwable $e) {
				$name = $control['frameworkSlug'] . '/' . $control['controlId'];
				$output->warning('Could not seed control "' . $name . '": ' . $e->getMessage());
				$this->logger->error('[hermiq] Control seed failed for ' . $name . ': ' . $e->getMessage());
			}
		}

		return $seeded;
	}//end seedControlRows()

	/**
	 * Save one control unless its framework already holds its control id.
	 *
	 * @param object               $objectService OpenRegister's ObjectService.
	 * @param array<string, mixed> $control       The control row.
	 *
	 * @return bool Whether it was new.
	 */
	private function seedControl(object $objectService, array $control): bool {
		$slug = $control['frameworkSlug'];
		if ($this->controlExists(objectService: $objectService, frameworkSlug: $slug, controlId: $control['controlId']) === true) {
			return false;
		}

		$objectService->saveObject(
			object: $control,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONTROL_SCHEMA)),
			_rbac: false,
			_multitenancy: false
		);
		return true;
	}//end seedControl()

	/**
	 * The seed ControlFramework rows (design.md Seed Data).
	 *
	 * @return array<int, array<string, mixed>> The seed objects.
	 */
	private function seedFrameworks(): array {
		return [
			[
				'slug' => 'eu-ai-act',
				'name' => 'EU AI Act',
				'edition' => 'Regulation (EU) 2024/1689',
				'sourceUrl' => 'https://artificialintelligenceact.eu/',
				'description' => 'EU regulation on AI, risk-tiered obligations.',
			],
			[
				'slug' => 'iso-42001',
				'name' => 'ISO/IEC 42001',
				'edition' => 'ISO/IEC 42001:2023',
				'sourceUrl' => 'https://www.iso.org/standard/81230.html',
				'description' => 'AI management system (AIMS) standard.',
			],
			[
				'slug' => 'nist-ai-rmf',
				'name' => 'NIST AI RMF',
				'edition' => 'AI RMF 1.0 (Jan 2023)',
				'sourceUrl' => 'https://www.nist.gov/itl/ai-risk-management-framework',
				'description' => 'Voluntary US risk-management framework.',
			],
		];

	}//end seedFrameworks()

	/**
	 * The seed Control rows (design.md Seed Data): 3 EU AI Act + 3 ISO/IEC 42001 + 4
	 * NIST AI RMF, each mapped to exactly one of the seven evidenceSource seams.
	 *
	 * @return array<int, array<string, mixed>> The seed objects.
	 */
	private function seedControls(): array {
		return array_merge(
			$this->euAiActControls(),
			$this->isoControls(),
			$this->nistControls(),
		);

	}//end seedControls()

	/**
	 * The seed Control rows of EU AI Act (design.md Seed Data).
	 *
	 * @return array<int, array<string, mixed>> The seed objects.
	 */
	private function euAiActControls(): array {
		return [
			[
				'frameworkSlug' => 'eu-ai-act',
				'controlId' => 'art.4',
				'title' => 'AI literacy',
				'description' => 'Providers and deployers of AI systems must ensure, to their best extent, a sufficient level '
					. 'of AI literacy of their staff and other persons dealing with the operation and use of AI systems.',
				'sourceUrl' => 'https://artificialintelligenceact.eu/article/4/',
				'evidenceSource' => 'ai-literacy-completion',
				'evidenceDescription' => 'Satisfied when every person who used an agent in the last 90 days completed '
					. 'the current lessons of Working with AI; partial when some did.',
			],
			[
				'frameworkSlug' => 'eu-ai-act',
				'controlId' => 'art.12',
				'title' => 'Record-keeping',
				'description' => 'High-risk AI systems must automatically log events over their '
					. 'lifetime to enable an appropriate level of traceability.',
				'sourceUrl' => 'https://artificialintelligenceact.eu/article/12/',
				'evidenceSource' => 'audit-trail-recordkeeping',
				'evidenceDescription' => 'Satisfied when at least one audited run record exists for the '
					. 'organisation in the hash-chained AuditTrail.',
			],
			[
				'frameworkSlug' => 'eu-ai-act',
				'controlId' => 'art.14',
				'title' => 'Human oversight',
				'description' => 'High-risk AI systems must be designed so natural persons can '
					. 'effectively oversee their operation, including the ability to decide not to act on an output.',
				'sourceUrl' => 'https://artificialintelligenceact.eu/article/14/',
				'evidenceSource' => 'approval-gate-oversight',
				'evidenceDescription' => 'Satisfied when at least one human-approval-gate decision '
					. '(approved or denied) has been recorded for the organisation.',
			],
			[
				'frameworkSlug' => 'eu-ai-act',
				'controlId' => 'art.26',
				'title' => 'Deployer duties',
				'description' => 'Deployers of high-risk AI systems must take appropriate technical '
					. 'and organisational measures, including the ability to suspend use.',
				'sourceUrl' => 'https://artificialintelligenceact.eu/article/26/',
				'evidenceSource' => 'kill-switch-stop-mechanism',
				'evidenceDescription' => 'Satisfied when the organisation has a provisioned stop mechanism '
					. '(kill-switch), regardless of whether it is currently engaged.',
			],
		];

	}//end euAiActControls()

	/**
	 * The seed Control rows of ISO/IEC 42001 (design.md Seed Data).
	 *
	 * @return array<int, array<string, mixed>> The seed objects.
	 */
	private function isoControls(): array {
		return [
			[
				'frameworkSlug' => 'iso-42001',
				'controlId' => '9.1',
				'title' => 'Monitoring, measurement, analysis and evaluation',
				'description' => 'The organisation shall determine what needs to be monitored and '
					. 'evaluated, including AI system performance and impacts.',
				'sourceUrl' => 'https://www.iso.org/standard/81230.html',
				'evidenceSource' => 'capability-review-least-privilege',
				'evidenceDescription' => 'Satisfied when every agent in the organisation has a current '
					. '(non-stale) periodic access review.',
			],
			[
				'frameworkSlug' => 'iso-42001',
				'controlId' => '6.1.2',
				'title' => 'AI risk assessment',
				'description' => 'The organisation shall define and apply an AI risk assessment '
					. 'process, addressed at design time before a feature is enabled.',
				'sourceUrl' => 'https://www.iso.org/standard/81230.html',
				'evidenceSource' => 'dpo-ack-design-time-gate',
				'evidenceDescription' => 'Satisfied when at least one registered AI feature has been '
					. 'enabled after its required DPO acknowledgement.',
			],
			[
				'frameworkSlug' => 'iso-42001',
				'controlId' => '8.2',
				'title' => 'AI system impact assessment',
				'description' => 'The organisation shall perform AI system impact assessments, '
					. 'evaluating potential consequences to individuals and groups.',
				'sourceUrl' => 'https://www.iso.org/standard/81230.html',
				'evidenceSource' => 'capability-review-least-privilege',
				'evidenceDescription' => 'Satisfied when every agent in the organisation has a current '
					. '(non-stale) periodic access review.',
			],
		];

	}//end isoControls()

	/**
	 * The seed Control rows of NIST AI RMF (design.md Seed Data).
	 *
	 * @return array<int, array<string, mixed>> The seed objects.
	 */
	private function nistControls(): array {
		return [
			[
				'frameworkSlug' => 'nist-ai-rmf',
				'controlId' => 'GOVERN-1.1',
				'title' => 'Governance policies and processes',
				'description' => 'Legal and regulatory requirements involving AI are understood, '
					. 'managed, and documented, including a design-time review gate.',
				'sourceUrl' => 'https://www.nist.gov/itl/ai-risk-management-framework',
				'evidenceSource' => 'dpo-ack-design-time-gate',
				'evidenceDescription' => 'Satisfied when at least one registered AI feature has been '
					. 'enabled after its required DPO acknowledgement.',
			],
			[
				'frameworkSlug' => 'nist-ai-rmf',
				'controlId' => 'MAP-1.1',
				'title' => 'Context mapping',
				'description' => 'Context and risk of the AI system are established and understood '
					. 'before the system is put into operation.',
				'sourceUrl' => 'https://www.nist.gov/itl/ai-risk-management-framework',
				'evidenceSource' => 'dpo-ack-design-time-gate',
				'evidenceDescription' => 'Satisfied when at least one registered AI feature has been '
					. 'enabled after its required DPO acknowledgement.',
			],
			[
				'frameworkSlug' => 'nist-ai-rmf',
				'controlId' => 'MEASURE-2.1',
				'title' => 'Risk controls tested',
				'description' => 'Test sets, metrics, and details about the tools used during AI '
					. 'system risk measurement are documented, including model/provider restrictions.',
				'sourceUrl' => 'https://www.nist.gov/itl/ai-risk-management-framework',
				'evidenceSource' => 'model-policy-risk-control',
				'evidenceDescription' => 'Satisfied when the organisation has its own model-provider '
					. 'allowlist (ModelPolicy) with at least one allowed provider.',
			],
			[
				'frameworkSlug' => 'nist-ai-rmf',
				'controlId' => 'MANAGE-4.1',
				'title' => 'Risk treatment and monitoring',
				'description' => 'Risk treatments, including response and recovery, are documented, '
					. 'including the ability to halt an AI system\'s operation.',
				'sourceUrl' => 'https://www.nist.gov/itl/ai-risk-management-framework',
				'evidenceSource' => 'kill-switch-stop-mechanism',
				'evidenceDescription' => 'Satisfied when the organisation has a provisioned stop mechanism '
					. '(kill-switch), regardless of whether it is currently engaged.',
			],
		
		];

	}//end nistControls()

	/**
	 * The two bias-testing controls (reuse-scheduled-bias-evals): ISO/IEC 42001
	 * A.6.2.4 and NIST AI RMF MEASURE 2.11, both on `bias-eval-recency`.
	 *
	 * @return array<int, array<string, mixed>> The seed objects.
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-the-latest-bias-check-is-visible-as-evidence-req-biaseval-004
	 */
	private function biasTestingControls(): array {
		$evidence = 'Satisfied when every agent with a scheduled bias check had a completed bias check in the last 45 days.';

		return [
			[
				'frameworkSlug' => 'iso-42001',
				'controlId' => 'A.6.2.4',
				'title' => 'AI system verification and validation',
				'description' => 'The organisation shall define and document verification and validation '
					. 'measures for the AI system, including the test data and the criteria used.',
				'sourceUrl' => 'https://www.iso.org/standard/81230.html',
				'evidenceSource' => 'bias-eval-recency',
				'evidenceDescription' => $evidence,
			],
			[
				'frameworkSlug' => 'nist-ai-rmf',
				'controlId' => 'MEASURE-2.11',
				'title' => 'Fairness and bias evaluated',
				'description' => 'Fairness and bias, as identified in the MAP function, are evaluated and '
					. 'the results are documented.',
				'sourceUrl' => 'https://www.nist.gov/itl/ai-risk-management-framework',
				'evidenceSource' => 'bias-eval-recency',
				'evidenceDescription' => $evidence,
			],
		];
	}//end biasTestingControls()

	/**
	 * Whether a ControlFramework with the given slug already exists (system context,
	 * no RBAC).
	 *
	 * @param ObjectService $objectService The OpenRegister object service.
	 * @param string $slug The framework slug.
	 *
	 * @return bool True when a matching object exists.
	 */
	private function frameworkSlugExists(ObjectService $objectService, string $slug): bool {
		$objects = $objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::FRAMEWORK_SCHEMA)
			->findAll(
				config: ['filters' => ['slug' => $slug], 'limit' => 50],
				_rbac: false,
				_multitenancy: false
			);

		foreach ($objects as $object) {
			if (($object instanceof ObjectEntity) === false) {
				continue;
			}

			if ((string)($object->getObject()['slug'] ?? '') === $slug) {
				return true;
			}
		}

		return false;
	}//end frameworkSlugExists()

	/**
	 * Whether a Control with the given (frameworkSlug, controlId) pair already
	 * exists (system context, no RBAC).
	 *
	 * @param ObjectService $objectService The OpenRegister object service.
	 * @param string $frameworkSlug The owning framework slug.
	 * @param string $controlId The control's own identifier within its framework.
	 *
	 * @return bool True when a matching object exists.
	 */
	private function controlExists(ObjectService $objectService, string $frameworkSlug, string $controlId): bool {
		$objects = $objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::CONTROL_SCHEMA)
			->findAll(
				config: ['filters' => ['frameworkSlug' => $frameworkSlug, 'controlId' => $controlId], 'limit' => 200],
				_rbac: false,
				_multitenancy: false
			);

		foreach ($objects as $object) {
			if (($object instanceof ObjectEntity) === false) {
				continue;
			}

			$data = $object->getObject();
			if ((string)($data['frameworkSlug'] ?? '') === $frameworkSlug
				&& (string)($data['controlId'] ?? '') === $controlId
			) {
				return true;
			}
		}

		return false;
	}//end controlExists()
}//end class
