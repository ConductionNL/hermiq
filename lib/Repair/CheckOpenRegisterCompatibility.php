<?php

/**
 * Hermiq Check OpenRegister Compatibility Repair Step.
 *
 * Hermiq's agent engine (AgentsController, Engine, ToolLoop, ContextRetrievalHandler,
 * FacadeToolInvoker, AgentRunRequestedListener chain) hard-depends on two OpenRegister
 * classes that only exist from a specific OpenRegister commit onward:
 *  - `OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade` (OpenRegister #297)
 *  - `OCA\OpenRegister\Event\AgentRunRequestedEvent` (OpenRegister #306)
 *
 * NC's info.xml `<dependencies>` element has no way to pin the version of another
 * Nextcloud app (only php/nextcloud/database/lib/architecture/backend — see the
 * upstream app-info.xsd), so a fleet instance whose OpenRegister is even a few
 * commits behind silently breaks the entire agent engine: NC's DI container throws
 * a bare ReflectionException the moment it tries to construct AgentsController (or
 * any other class type-hinting `ToolRegistryFacade`), with nothing pointing an
 * operator at the real cause. This repair step runs on install/upgrade and turns
 * that into a clear, actionable warning instead — both in the `occ upgrade`/
 * `occ app:install` console output and in the Nextcloud log.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec exclude Live e2e verification finding (2026-07-07): OpenRegister was an
 * undeclared hard dependency, so AgentsController/Engine/ToolLoop failed to
 * construct on a fleet instance running an older OpenRegister. No design change
 * exists for this hotfix; the openspec/architecture ADR set does not cover
 * cross-app dependency declarations.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\OpenRegister\Event\AgentRunRequestedEvent;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Config\RepoFilesPublish;
use OCA\OpenRegister\Service\Flow\Timer\FlowTimerService;
use OCA\OpenRegister\Service\Object\BulkWriteEvents;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Verifies OpenRegister provides the classes Hermiq's agent engine requires.
 *
 * @spec exclude See file-level docblock — live e2e verification finding, no design change.
 */
class CheckOpenRegisterCompatibility implements IRepairStep {
	/**
	 * The OpenRegister `appinfo/info.xml` `<version>` at the commit that first
	 * contains BOTH required classes (OpenRegister #297 + #306). Documented here
	 * only — NC has no mechanism to enforce it (see file docblock). Bumped for
	 * agent-credentials: 0.2.17-unstable.14 is also the version that ships
	 * OpenRegister's organisation-scope credential broker
	 * (`credential-broker-organisation-scope`), which the "Agent credentials"
	 * Settings section and `CredentialScopeResolver`'s organisation branch
	 * depend on. Bumped for the approval-waiver audit: the first tag holding
	 * OpenRegister 959be02f8, which reads `fireEventsOnBulkWrites`. An older
	 * version drops that setting, so a bulk save of agents leaves no waiver record.
	 * Bumped for the store and schedule cutovers: 2.2.0-dev.20261125024057 is the
	 * first published tag holding both the federated config engine's multi-file
	 * publish (`RepoFilesPublish`, with `discoverOutcome()` and `fetchPackage()`)
	 * and the flow timer service (`FlowTimerService::arm()`), so the store and the
	 * schedule clock no longer need hermiq's own GitHub and nextRun fallbacks.
	 *
	 * @spec openspec/changes/store-through-federated-config/tasks.md#task-3-4
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-3-2
	 *
	 * @var string
	 */
	public const MIN_OPENREGISTER_VERSION = '2.2.0-dev.20261125024057';

	/**
	 * FQCN => human-readable label (with the OpenRegister PR that introduced it),
	 * checked by run(). Exposed via getRequiredClasses() so tests can substitute a
	 * fake, guaranteed-absent class list without needing to actually remove
	 * OpenRegister's classes from the autoloader.
	 *
	 * @var array<string,string>
	 */
	private const REQUIRED_CLASSES = [
		ToolRegistryFacade::class => 'OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade (OpenRegister #297)',
		AgentRunRequestedEvent::class => 'OCA\OpenRegister\Event\AgentRunRequestedEvent (OpenRegister #306)',
		// 🔴 ADDED WITH THE ADR-099 §5 RELOCATION. The capability grammar used to
		// live in this app, so no version of OpenRegister could be too old to
		// supply it. Now it can — and without this entry a stale instance would
		// surface as a bare "Class ... not found" from inside a TOOL CALL, at
		// whatever hour an agent next ran, rather than as a clear message at
		// upgrade time. `ToolGrantResolver` is the one to name: every other moved
		// class arrived in the same commit, and listing five would suggest they
		// can be present independently.
		ToolGrantResolver::class => 'OCA\OpenRegister\Service\Capability\ToolGrantResolver (ADR-099 §5 relocation)',
		BulkWriteEvents::class => 'OCA\OpenRegister\Service\Object\BulkWriteEvents (without it a bulk save of agents leaves no waiver record)',
		RepoFilesPublish::class => 'OCA\OpenRegister\Service\Config\RepoFilesPublish (without it the store cannot search, install or publish through the federated config engine)',
		FlowTimerService::class => 'OCA\OpenRegister\Service\Flow\Timer\FlowTimerService (without it one-off and timer-driven schedules have no engine clock)',
	];

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR-3 logger for the persistent nextcloud.log trail.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Get the name of this repair step.
	 *
	 * @return string
	 *
	 * @spec exclude Trivial IRepairStep display-name accessor; no behavioural contract.
	 */
	public function getName(): string {
		return "Verify OpenRegister provides Hermiq's agent-engine classes";
	}//end getName()

	/**
	 * The FQCN => label map to verify present. A protected seam so tests can
	 * override it with a deliberately-absent class without touching the
	 * autoloader or the real OpenRegister install.
	 *
	 * @return array<string,string>
	 */
	protected function getRequiredClasses(): array {
		return self::REQUIRED_CLASSES;
	}//end getRequiredClasses()

	/**
	 * Run the repair step: class_exists() every required class and, if any are
	 * missing, surface an actionable warning (console + log) naming the minimum
	 * OpenRegister version and the missing classes. Never throws — a missing
	 * OpenRegister dependency is a deployment misconfiguration to flag loudly,
	 * not a reason to abort the calling `occ upgrade`/`occ app:install` run.
	 *
	 * @param IOutput $output The output interface for progress reporting.
	 *
	 * @return void
	 *
	 * @spec exclude See file-level docblock — live e2e verification finding, no design change.
	 */
	public function run(IOutput $output): void {
		$missing = [];
		foreach ($this->getRequiredClasses() as $fqcn => $label) {
			if (class_exists($fqcn) === false) {
				$missing[] = $label;
			}
		}

		if ($missing === []) {
			$output->info("OpenRegister provides the classes Hermiq's agent engine requires.");
			return;
		}

		$message = sprintf(
			'Hermiq requires OpenRegister >= %s but the following required classes are missing: %s. '
			. 'The agent engine (chat, scheduled runs, flow-triggered agent actions) can fail, '
			. 'and bulk saves can go unaudited, until OpenRegister is upgraded on this instance.',
			self::MIN_OPENREGISTER_VERSION,
			implode(', ', $missing)
		);

		$output->warning($message);
		$this->logger->error($message);
	}//end run()
}//end class
