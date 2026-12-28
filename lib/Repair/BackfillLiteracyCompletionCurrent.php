<?php

/**
 * Hermiq Backfill Literacy Completion Current Repair Step.
 *
 * The `ai-literacy` report counts the completions that have `current: true`.
 * The flag is written with every completion and cleared when a lesson's version
 * rises, but the schema default only applies on a write: a completion stored
 * before the flag existed has no `current` property and matches no filter, so
 * the article 4 figures would drop to zero after the upgrade.
 *
 * This is the one-time, idempotent backfill. A completion without the flag gets
 * `current: true` when its `lessonVersion` is at least its lesson's version, and
 * `current: false` when it is older. A completion that already has the flag, set
 * by a write or by an earlier run, is never touched. A completion whose lesson
 * no longer exists counts as current, as it did in the former report.
 *
 * The write is a patch, never a save: a save replaces the object and would clear
 * every other field of the completion.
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
 * @spec openspec/changes/literacy-report-on-engine/design.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\Hermiq\Service\Literacy\LiteracyCourse;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectPatch;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sets `current` on the literacy completions stored before the flag existed.
 *
 * @spec openspec/changes/literacy-report-on-engine/design.md
 */
class BackfillLiteracyCompletionCurrent implements IRepairStep {
	use \OCA\Hermiq\Repair\Support\RunsUnderSystemIdentity;

	/**
	 * Objects read per page.
	 *
	 * @var int
	 */
	public const PAGE_SIZE = 500;

	/**
	 * OpenRegister's ObjectService while a run is going.
	 *
	 * @var ObjectService|null
	 */
	private ?ObjectService $objects = null;

	/**
	 * The lessons' versions by `slug|locale`, read at the start of a run.
	 *
	 * @var array<string, int>
	 */
	private array $versions = [];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server container for lazy ObjectService
	 *                                      resolution (OpenRegister may not be
	 *                                      installed yet).
	 * @param LoggerInterface    $logger    PSR-3 logger.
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
	 * @spec openspec/changes/literacy-report-on-engine/design.md
	 */
	public function getName(): string {
		return 'Backfill current on the literacy completions stored before the flag (literacy-report-on-engine)';
	}//end getName()

	/**
	 * Set `current` on every completion that has no flag yet.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/literacy-report-on-engine/design.md
	 */
	public function run(IOutput $output): void {
		try {
			$this->objects = $this->container->get(ObjectService::class);
		} catch (Throwable $e) {
			$output->warning('OpenRegister not available, skipping the literacy completion backfill.');
			$this->logger->warning('[hermiq] Literacy completion backfill skipped: ' . $e->getMessage());
			return;
		}

		// An upgrade has no session; OpenRegister refuses the write for 'Anonymous'.
		$this->withSystemIdentity(
			objectService: $this->objects,
			work: function () use ($output): void {
				$this->backfill(output: $output);
			}
		);
	}//end run()

	/**
	 * Read the lessons and the completions, then backfill each completion.
	 *
	 * @param IOutput $output Progress reporting.
	 *
	 * @return void
	 */
	private function backfill(IOutput $output): void {
		try {
			$this->versions = $this->lessonVersions();
			$completions = $this->readAll(schema: LiteracyCourse::COMPLETION_SCHEMA);
		} catch (Throwable $e) {
			$output->warning('Could not read the literacy completions, skipping the backfill.');
			$this->logger->warning('[hermiq] Literacy completion backfill could not read: ' . $e->getMessage());
			return;
		}

		$written = count(array_filter(array_map([$this, 'backfillOne'], $completions)));
		$output->info('Literacy completion backfill: ' . $written . ' completion(s) got the current flag.');
	}//end backfill()

	/**
	 * Set `current` on one completion that has none.
	 *
	 * @param ObjectEntity $completion The stored completion.
	 *
	 * @return bool True when a write was issued.
	 */
	private function backfillOne(ObjectEntity $completion): bool {
		$data = $completion->getObject();
		$uuid = trim((string)$completion->getUuid());
		if (isset($data['current']) === true || $uuid === '') {
			return false;
		}

		try {
			$this->patchCurrent(uuid: $uuid, current: $this->isCurrent(data: $data));
			return true;
		} catch (Throwable $e) {
			// Non-fatal: the next repair run tries again.
			$this->logger->warning('[hermiq] Could not backfill current onto completion ' . $uuid . ': ' . $e->getMessage());
			return false;
		}
	}//end backfillOne()

	/**
	 * Patch `current` onto a completion; a patch leaves its other fields alone.
	 *
	 * @param string $uuid    The completion's uuid.
	 * @param bool   $current The flag to set.
	 *
	 * @return void
	 *
	 * @throws Throwable When the write fails.
	 */
	private function patchCurrent(string $uuid, bool $current): void {
		$this->objects->patchObject(
			new ObjectPatch(
				objectId: $uuid,
				data: ['current' => $current],
				target: new ObjectFindTarget(register: LiteracyCourse::REGISTER_SLUG, schema: LiteracyCourse::COMPLETION_SCHEMA)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end patchCurrent()

	/**
	 * Whether the completed version is at least the lesson's version.
	 *
	 * A completion of a lesson that is gone is not current: the former report only
	 * counted a completion whose lesson still exists, and the engine template counts
	 * every current completion, so flagging it would raise the figures.
	 *
	 * @param array<string, mixed> $data The completion's data.
	 *
	 * @return bool
	 */
	private function isCurrent(array $data): bool {
		$key = (string)($data['lessonSlug'] ?? '') . '|' . (string)($data['locale'] ?? '');
		if (isset($this->versions[$key]) === false) {
			return false;
		}

		return (int)($data['lessonVersion'] ?? 0) >= $this->versions[$key];
	}//end isCurrent()

	/**
	 * Every lesson's version by `slug|locale`, 1 when unset.
	 *
	 * @return array<string, int>
	 */
	private function lessonVersions(): array {
		$versions = [];
		foreach ($this->readAll(schema: LiteracyCourse::LESSON_SCHEMA) as $lesson) {
			$data = $lesson->getObject();
			$versions[(string)($data['slug'] ?? '') . '|' . (string)($data['locale'] ?? '')] = max(1, (int)($data['version'] ?? 1));
		}

		return $versions;
	}//end lessonVersions()

	/**
	 * Every object of a schema of hermiq's register, read page by page.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return array<int, ObjectEntity>
	 */
	private function readAll(string $schema): array {
		$all = [];
		$offset = 0;
		do {
			$page = $this->objects->setRegister(LiteracyCourse::REGISTER_SLUG)->setSchema($schema)
				->findAll(config: ['limit' => self::PAGE_SIZE, 'offset' => $offset], _rbac: false, _multitenancy: false);
			$entities = array_filter($page, static fn (mixed $object): bool => $object instanceof ObjectEntity);
			$all = array_merge($all, $entities);
			$offset += self::PAGE_SIZE;
			$more = array_key_last($page) !== null && count($page) >= self::PAGE_SIZE;
		} while ($more === true);

		return $all;
	}//end readAll()
}//end class
