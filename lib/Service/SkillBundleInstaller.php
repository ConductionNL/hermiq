<?php

/**
 * Hermiq SkillBundleInstaller
 *
 * Installs a published skill bundle, either from repository coordinates
 * (fetch → parse → install) or from an already-parsed bundle.
 *
 * This logic previously lived as a PRIVATE method on SkillController, which meant
 * the only way to install a bundle was to be an HTTP request. OpenBuild needs to
 * install the `skills/` channel of a published app repo as part of applying that
 * app, and must NOT reimplement skill installation to do it: frontmatter
 * byte-fidelity, aux-file placement and the ADR-068 §3 rule that
 * `learning-candidates.md` never leaves the instance all have to keep living in
 * exactly one implementation. Extracting the seam is what keeps that true.
 *
 * SkillController now delegates here, so the HTTP route and the cross-app caller
 * run identical code rather than two copies that drift.
 *
 * Installing is per-skill best effort: one skill that fails to persist never
 * aborts the rest, and every skill appears in the returned outcomes.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-skill-bundle-publish/specs/skills-marketplace/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\Contracts\SkillBundleInstallerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Installs published skill bundles.
 *
 * @spec openspec/changes/archive/2026-09-06-skill-bundle-publish/specs/skills-marketplace/spec.md#requirement-a-bundle-installs-as-many-individually-quarantined-skills
 *
 * @psalm-api Reached through SkillBundleInstallerInterface, so psalm sees no caller of its public methods.
 */
class SkillBundleInstaller implements SkillBundleInstallerInterface {
	/**
	 * Register slug for Agent objects — matches AgentsController::REGISTER_SLUG.
	 *
	 * @var string
	 */
	private const AGENT_REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for Agent objects — matches AgentsController::AGENT_SCHEMA.
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Constructor.
	 *
	 * @param FederatedStoreCatalog $catalogService Bundle fetch.
	 * @param SkillBundleSerializer $bundleSerializer Bundle parse.
	 * @param SkillMarketplaceService $marketplaceService Per-skill install.
	 * @param SkillIdentityResolver $identityResolver Canonical skill identity.
	 * @param ObjectService $objectService OpenRegister object read/write, for the agents
	 *                                     channel — the same concrete dependency
	 *                                     AgentsController uses for this register/schema.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly FederatedStoreCatalog $catalogService,
		private readonly SkillBundleSerializer $bundleSerializer,
		private readonly SkillMarketplaceService $marketplaceService,
		private readonly SkillIdentityResolver $identityResolver,
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Fetch, parse and install a bundle from repository coordinates.
	 *
	 * @param string $owner Repo owner.
	 * @param string $repo Repo name.
	 * @param string|null $ref Optional git ref.
	 * @param string|null $actingUserId The acting user (broker identity + owner).
	 * @param string|null $credentialId Optional broker credential UUID.
	 *
	 * @return array{installed:int,updated:int,unchanged:int,skipped:int,failed:int,truncated:bool,skills:array<int,array<string,mixed>>}
	 *
	 * @throws RuntimeException When the repository does not carry a bundle.
	 *
	 * @spec openspec/changes/archive/2026-09-06-skill-bundle-publish/specs/skills-marketplace/spec.md#requirement-a-bundle-installs-as-many-individually-quarantined-skills
	 */
	public function installFromRepo(
		string $owner,
		string $repo,
		?string $ref = null,
		?string $actingUserId = null,
		?string $credentialId = null,
	): array {
		$bundle = $this->catalogService->fetchBundle(
			owner: $owner,
			repo: $repo,
			ref: $ref,
			actingUserId: $actingUserId,
			credentialId: $credentialId
		);

		if ($bundle === null) {
			throw new RuntimeException('Hermiq bundle install: "' . $owner . '/' . $repo . '" does not carry a skill bundle.');
		}

		$parsed = $this->bundleSerializer->fromBundle(files: $bundle['files']);
		$result = $this->installParsed(
			parsed: $parsed,
			createdBy: (string)$actingUserId,
			owner: $owner,
			repo: $repo
		);

		$agents = $this->bundleSerializer->agentsFromBundle(files: $bundle['files']);
		$agentResult = $this->installAgents(parsed: $agents);

		return [
			'installed' => $result['counts']['installed'],
			'updated' => $result['counts']['updated'],
			'unchanged' => $result['counts']['unchanged'],
			'skipped' => $result['counts']['skipped'],
			'failed' => $result['counts']['failed'],
			// A FLAG, not a count — fetchBundle knows truncation happened but not
			// how many blobs it did not read. Passed through as the bool it is,
			// exactly as the HTTP route already reported it; coercing it to 1
			// would claim a precise "one skill dropped" that nobody measured.
			'truncated' => $bundle['truncated'],
			'skills' => $result['outcomes'],
			'agents' => $agentResult['outcomes'],
		];

	}//end installFromRepo()

	/**
	 * Install every agent of an already-parsed bundle.
	 *
	 * An agent is a reasoning persona with real operational authority (tools,
	 * approval gates) — unlike a skill, this installer never OVERWRITES one that
	 * already exists by name: a live-tuned agent's prompt/tools are exactly the
	 * kind of hand edit a silent re-import must not clobber. An existing match
	 * is reported `unchanged`; only a genuinely new name is created.
	 *
	 * @param array<int,array<string,mixed>> $parsed The parsed bundle agents.
	 *
	 * @return array{outcomes:array<int,array<string,mixed>>,counts:array<string,int>}
	 *
	 * @spec openspec/specs/skills-marketplace/spec.md#requirement-a-skill-bundle-may-additionally-carry-agent-definitions
	 */
	public function installAgents(array $parsed): array {
		$outcomes = [];
		$counts = ['installed' => 0, 'unchanged' => 0, 'failed' => 0];

		foreach ($parsed as $agent) {
			$name = (string)($agent['name'] ?? ($agent['bundleName'] ?? ''));
			$outcome = $this->installAgent(agent: $agent, name: $name);
			$outcomes[] = ['name' => $name, 'outcome' => $outcome];
			$counts[$outcome]++;
		}

		return ['outcomes' => $outcomes, 'counts' => $counts];
	}//end installAgents()

	/**
	 * Install one bundled agent unless one with that name exists.
	 *
	 * @param array<string, mixed> $agent The parsed agent definition.
	 * @param string               $name  The agent's name; empty fails it.
	 *
	 * @return string One of installed, unchanged or failed.
	 */
	private function installAgent(array $agent, string $name): string {
		try {
			if ($name === '') {
				return 'failed';
			}

			if ($this->agentExists(name: $name) === true) {
				return 'unchanged';
			}

			$this->saveAgent(agent: $agent);

			return 'installed';
		} catch (Throwable $e) {
			$this->logger->error('Hermiq bundle install: agent "' . $name . '" failed: ' . $e->getMessage(), ['exception' => $e]);
			return 'failed';
		}
	}//end installAgent()

	/**
	 * Save a bundled agent definition as an agent object, without its bundle marker.
	 *
	 * @param array<string, mixed> $agent The parsed agent definition.
	 *
	 * @return void
	 */
	private function saveAgent(array $agent): void {
		unset($agent['bundleName']);
		$this->objectService->saveObject(
			object: $agent,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::AGENT_REGISTER_SLUG, schema: self::AGENT_SCHEMA))
		);
	}//end saveAgent()

	/**
	 * Whether an Agent with this name already exists on this instance.
	 *
	 * System-context lookup (no RBAC/multitenancy scoping) — same shape as
	 * {@see \OCA\Hermiq\Repair\SeedHydraTriageAgent::agentExists()}, which this
	 * mirrors rather than reimplements independently.
	 *
	 * @param string $name The agent's `name` property.
	 *
	 * @return bool True when a matching object exists.
	 */
	private function agentExists(string $name): bool {
		$objects = $this->objectService
			->setRegister(self::AGENT_REGISTER_SLUG)
			->setSchema(self::AGENT_SCHEMA)
			->findAll(
				config: ['filters' => ['name' => $name], 'limit' => 50],
				_rbac: false,
				_multitenancy: false
			);

		return (new NamedObjectRows(objects: $objects))->first(name: $name) !== null;
	}//end agentExists()

	/**
	 * Install every skill of an already-parsed bundle.
	 *
	 * Per-skill best effort: a skill that cannot be persisted is recorded as
	 * failed and the remaining skills are still installed.
	 *
	 * @param array<int,array<string,mixed>> $parsed The parsed bundle skills.
	 * @param string $createdBy The owning user id.
	 * @param string $owner Repo owner, for skill identity.
	 * @param string $repo Repo name, for skill identity.
	 *
	 * @return array{outcomes:array<int,array<string,mixed>>,counts:array<string,int>}
	 *
	 * @spec openspec/changes/archive/2026-09-06-skill-bundle-publish/specs/skills-marketplace/spec.md#requirement-a-bundle-installs-as-many-individually-quarantined-skills
	 */
	public function installParsed(array $parsed, string $createdBy, string $owner = '', string $repo = ''): array {
		$outcomes = [];
		$counts = ['installed' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];

		foreach ($parsed as $skill) {
			$entry      = $this->installOne(skill: $skill, createdBy: $createdBy, owner: $owner, repo: $repo);
			$outcomes[] = $entry;

			// An unrecognised verdict counts as an install rather than being
			// dropped: a count that silently loses an item is the defect this
			// whole change exists to remove.
			$verdict = $entry['outcome'];
			if (array_key_exists($verdict, $counts) === false) {
				$verdict = 'installed';
			}

			$counts[$verdict]++;
		}//end foreach

		return ['outcomes' => $outcomes, 'counts' => $counts];
	}//end installParsed()

	/**
	 * Install one skill of a bundle; a failure is an outcome, never an exception.
	 *
	 * @param array<string, mixed> $skill     The parsed skill.
	 * @param string               $createdBy The uid the install is attributed to.
	 * @param string               $owner     Repo owner, for skill identity.
	 * @param string               $repo      Repo name, for skill identity.
	 *
	 * @return array<string, mixed> The outcome entry: name, outcome and, when installed, its state and scan severity.
	 *
	 * @spec openspec/changes/archive/2026-09-06-skill-bundle-publish/specs/skills-marketplace/spec.md#requirement-a-bundle-installs-as-many-individually-quarantined-skills
	 */
	private function installOne(array $skill, string $createdBy, string $owner, string $repo): array {
		$name = (string)($skill['bundleName'] ?? ($skill['name'] ?? ''));

		// The canonical identity of this skill. Without it installFromSource
		// cannot tell a re-install from a new skill and duplicates it.
		$sourceUrl = $this->identityResolver->canonicalUrl(
			owner: $owner,
			repo: $repo,
			bundleName: $name
		);

		$outcome = null;

		try {
			$installed = $this->marketplaceService->installFromSource(
				package: $this->bundleSerializer->packageOf(skill: $skill),
				source: 'hub',
				createdBy: $createdBy,
				auxFiles: ($skill['files'] ?? []),
				sourceUrl: $sourceUrl,
				outcome: $outcome
			);

			$object = $installed->getObject();
			$verdict = (string)($outcome['outcome'] ?? 'installed');

			return [
				'name' => $name,
				'outcome' => $verdict,
				'state' => (string)($object['state'] ?? ''),
				'severity' => (string)(($object['scanReport'] ?? [])['severity'] ?? ''),
				'learningsKept' => (bool)($outcome['learningsKept'] ?? false),
				'matchedBy' => (string)($outcome['matchedBy'] ?? ''),
				'sourceUrl' => (string)($outcome['sourceUrl'] ?? ''),
			];
		} catch (DoesNotExistException $e) {
			// OpenRegister re-throws this from the write path when the hermiq
			// register/schema cannot be resolved. Recorded per skill so one
			// failure never aborts the remaining installs.
			$this->logger->error(
				'Hermiq bundle install: skill "' . $name . '" could not be persisted: ' . $e->getMessage(),
				['exception' => $e]
			);
			return ['name' => $name, 'outcome' => 'failed'];
		} catch (Throwable $e) {
			$this->logger->error(
				'Hermiq bundle install: skill "' . $name . '" failed: ' . $e->getMessage(),
				['exception' => $e]
			);
			return ['name' => $name, 'outcome' => 'failed'];
		}//end try
	}//end installOne()
}//end class
