<?php

/**
 * Hermiq Migrate Conversations To Sessions Repair Step.
 *
 * Copies every `conversation` object onto the `agentsession` schema, and every `message`
 * onto `agentsessionturn`, so the app can move to one vocabulary. This is the only spec
 * in the session chain that touches data, and the only one that can lose any.
 *
 * 🔴 COPY SEMANTICS, NOT MOVE. Source objects are never modified and never deleted, so
 * rollback is deleting the copies. `session-api-rename` and `session-frontend-rename`
 * read sessions; until they land, the app still reads conversations and is unaffected by
 * this step having run.
 *
 * 🔴 THE UUID IS PRESERVED, AND THAT IS WHAT KEEPS TURNS ATTACHED. A turn points at its
 * session by uuid. Writing a session under a fresh uuid orphans every turn that belonged
 * to it, silently, and the symptom is an empty thread rather than an error.
 *
 * 🔴 ARCHIVED OBJECTS NEED A DIFFERENT READ PATH, AND THIS IS THE WHOLE REASON THE STEP
 * IS WRITTEN THE WAY IT IS. `ObjectService`'s read excludes soft-deleted rows, and the
 * `_includeDeleted` flag does NOT fix it: measured on the dev instance 2026-09-07, it
 * moved the reported total from 1 to 10 while the result set stayed at 1 row, because the
 * flag reaches the count query only. The table held 10 conversations, 9 of them archived.
 * Reading through `ObjectService` alone would therefore have migrated 1 of 10 and emptied
 * the Archive tab, which is exactly the failure the spec's task 3.4 names.
 * `ObjectEntityMapper::findDeletedAcrossAllMagicTables()` is the path that returns them,
 * and it is what `DeletedController::index()` itself uses.
 *
 * 🔴 IDEMPOTENT BY UUID. A partial failure is re-run, not hand-repaired. An existing
 * session with the same uuid is left alone rather than overwritten, so a re-run cannot
 * undo a later edit made through the UI.
 *
 * ⚠️ A uuid collision with a soft-deleted tombstone is REPORTED, never auto-purged. The
 * `_uuid` unique index carries no `WHERE _deleted IS NULL`, so a tombstone holds its uuid
 * forever; a collision means something unexpected exists and a person should look at it.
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
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\Hermiq\Repair\Migration\FamilyMigration;
use OCA\Hermiq\Repair\Migration\MigratedConversation;
use OCA\Hermiq\Repair\Migration\ProvenanceColumns;
use OCA\Hermiq\Repair\Migration\ProvenanceTarget;
use OCA\Hermiq\Repair\Migration\SessionCopyComparison;
use OCA\Hermiq\Repair\Migration\SessionCopyPayload;
use OCA\Hermiq\Repair\Support\RegisterScopedSchema;
use OCA\OpenRegister\Db\MagicMapper\MagicIdentifierFind;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterSchema;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Copies conversation/message objects onto the session/session-turn schemas.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A one-shot data migration touches both
 *   worlds by design: OpenRegister's object layer and its mapper for the archived read,
 *   user resolution for the ownership-preserving write, and the repair-step framework
 *   types. Same rationale MigrateAgentData records, and the register-scoped slug lookup
 *   has already been extracted to RegisterScopedSchema rather than suppressed away.
 */
class MigrateConversationsToSessions implements IRepairStep {
	use \OCA\Hermiq\Repair\Support\RunsUnderSystemIdentity;

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	public const REGISTER_SLUG = 'hermiq';

	/**
	 * Source schema slugs.
	 *
	 * @var string
	 */
	public const CONVERSATION_SCHEMA = 'conversation';

	/**
	 * Source schema slug for a single chat turn.
	 *
	 * @var string
	 */
	public const MESSAGE_SCHEMA = 'message';

	/**
	 * Target schema slugs.
	 *
	 * ⚠️ `agentsession`, NOT `session`. The bare slug resolves to another app's schema
	 * (scholiq's "a scheduled occurrence of a Cohort meeting"), and this register already
	 * prefixes for exactly that reason. See session-schema-declaration/design.md.
	 *
	 * @var string
	 */
	public const SESSION_SCHEMA = 'agentsession';

	/**
	 * Target schema slug for a single turn.
	 *
	 * @var string
	 */
	public const SESSION_TURN_SCHEMA = 'agentsessionturn';

	/**
	 * App-config key recording the outcome, so a later run and an e2e test can read what
	 * happened rather than inferring it from the object counts.
	 *
	 * @var string
	 */
	public const OUTCOME_KEY = 'session_migration';

	/**
	 * App-config key carrying the counts the outcome is based on.
	 *
	 * @var string
	 */
	public const OUTCOME_DETAIL_KEY = 'session_migration_detail';

	/**
	 * Reads and writes the provenance columns the object API does not carry.
	 *
	 * @var ProvenanceColumns
	 */
	private readonly ProvenanceColumns $columns;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container   Server container for lazy OpenRegister
	 *                                        resolution (it may not be installed).
	 * @param \OCP\App\IAppManager $appManager Answers whether OpenRegister is installed.
	 * @param \OCP\IAppConfig    $appConfig   Records the outcome breadcrumb.
	 * @param RegisterScopedSchema $schemas   Resolves a schema slug inside hermiq's register.
	 * @param \OCP\IDBConnection $db          Writes the archive marker the object API cannot.
	 * @param LoggerInterface    $logger      PSR-3 logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly \OCP\App\IAppManager $appManager,
		private readonly \OCP\IAppConfig $appConfig,
		private readonly RegisterScopedSchema $schemas,
		\OCP\IDBConnection $db,
		private readonly LoggerInterface $logger,
	) {
		$this->columns = new ProvenanceColumns(container: $container, schemas: $schemas, db: $db);
	}//end __construct()

	/**
	 * Repair-step name.
	 *
	 * @return string
	 *
	 * @spec exclude Trivial IRepairStep display-name accessor; no behavioural spec.
	 */
	public function getName(): string {
		return 'Copy hermiq conversations onto the session schema (session-data-migration)';
	}//end getName()

	/**
	 * Copy conversations and messages onto the session schemas.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function run(IOutput $output): void {
		// Ask before reaching. Every OpenRegister class this step uses is resolved
		// from the container at the point of use, and each of those reaches used to
		// declare its optionality only by the shape of its own catch. Establishing
		// availability once, here, states it where a reader and a gate can both see
		// it, and it costs one lookup instead of one thrown exception per call site.
		if ($this->appManager->isInstalled('openregister') === false) {
			$output->warning('OpenRegister is not installed. Skipping the session migration.');
			$this->recordOutcome(outcome: 'unavailable', detail: 'openregister is not installed');
			return;
		}

		try {
			$objectService = $this->container->get(ObjectService::class);
		} catch (Throwable $e) {
			$output->warning('OpenRegister not available — skipping session migration.');
			$this->logger->warning('[hermiq] session-data-migration skipped: ' . $e->getMessage());
			$this->recordOutcome(outcome: 'unavailable', detail: $e->getMessage());
			return;
		}

		// An upgrade has no session and OpenRegister refuses the write for 'Anonymous',
		// so without this the migration copies nothing and says so only in a warning,
		// which does not fail an upgrade.
		$this->withSystemIdentity(
			objectService: $objectService,
			work: function () use ($objectService, $output): void {
				$this->runInner(objectService: $objectService, output: $output);
			}
		);
	}//end run()

	/**
	 * The migration itself, already under a system identity.
	 *
	 * @param ObjectService $objectService OpenRegister's object read/write path.
	 * @param IOutput       $output        Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function runInner(ObjectService $objectService, IOutput $output): void {
		$sessions = $this->migrateFamily(
			objectService: $objectService,
			family: new FamilyMigration(
				output: $output,
				sourceSchema: self::CONVERSATION_SCHEMA,
				targetSchema: self::SESSION_SCHEMA
			)
		);

		$turns = $this->migrateFamily(
			objectService: $objectService,
			family: new FamilyMigration(
				output: $output,
				sourceSchema: self::MESSAGE_SCHEMA,
				targetSchema: self::SESSION_TURN_SCHEMA
			)
		);

		$differing = $this->verifyAll(objectService: $objectService, output: $output);

		$detail = sprintf(
			'sessions: %d copied, %d already present, %d failed; turns: %d copied, %d already present, %d failed',
			$sessions['copied'],
			$sessions['present'],
			$sessions['failed'],
			$turns['copied'],
			$turns['present'],
			$turns['failed']
		);

		$detail .= $this->verificationDetail(differing: $differing);
		$output->info('Hermiq session migration — ' . $detail);
		$this->logger->info('[hermiq] session-data-migration: ' . $detail);

		$outcome = $this->outcomeOf(failed: ($sessions['failed'] + $turns['failed']), differing: $differing);

		$this->recordOutcome(outcome: $outcome, detail: $detail);
	}//end runInner()

	/**
	 * Verify both families and print what differs.
	 *
	 * @param ObjectService $objectService OpenRegister's object read path.
	 * @param IOutput       $output        Repair output channel.
	 *
	 * @return list<string> One line per copy that differs.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function verifyAll(ObjectService $objectService, IOutput $output): array {
		$pairs = [
			new FamilyMigration(output: $output, sourceSchema: self::CONVERSATION_SCHEMA, targetSchema: self::SESSION_SCHEMA),
			new FamilyMigration(output: $output, sourceSchema: self::MESSAGE_SCHEMA, targetSchema: self::SESSION_TURN_SCHEMA),
		];
		$found = [];
		foreach ($pairs as $family) {
			$found = array_merge($found, $this->verifyFamily(objectService: $objectService, family: $family));
		}

		foreach ($found as $line) {
			$output->warning('Verification: ' . $line);
		}

		return $found;
	}//end verifyAll()

	/**
	 * The outcome to record: partial when a copy failed or differs, else migrated.
	 *
	 * @param int          $failed    How many copies failed.
	 * @param list<string> $differing The lines of the copies that differ.
	 *
	 * @return string The outcome.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function outcomeOf(int $failed, array $differing): string {
		if ($failed > 0 || $differing !== []) {
			return 'partial';
		}

		return 'migrated';
	}//end outcomeOf()

	/**
	 * The detail suffix that says how many copies differ, or nothing.
	 *
	 * @param list<string> $differing The lines of the copies that differ.
	 *
	 * @return string The suffix.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function verificationDetail(array $differing): string {
		if ($differing === []) {
			return '';
		}

		return sprintf('; verification: %d object(s) differ from their source', count($differing));
	}//end verificationDetail()

	/**
	 * Compare every migrated object with its source, property by property.
	 *
	 * A source without a readable copy is not listed: the copy pass counts it as failed.
	 *
	 * @param ObjectService   $objectService OpenRegister's object read path.
	 * @param FamilyMigration $family        The source and target schema.
	 *
	 * @return list<string> One line per copy that differs: the schema, the uuid and the properties.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function verifyFamily(ObjectService $objectService, FamilyMigration $family): array {
		$copies = [];
		foreach ($this->readSource(objectService: $objectService, schema: $family->targetSchema) as $copy) {
			$copies[trim((string) $copy->getUuid())] = $copy;
		}

		$found = [];
		foreach ($this->readSource(objectService: $objectService, schema: $family->sourceSchema) as $source) {
			$uuid = trim((string) $source->getUuid());
			$line = $this->differenceOf(pair: [$source, ($copies[$uuid] ?? null)], targetSchema: $family->targetSchema);
			if ($line !== null) {
				$found[] = $line;
			}
		}

		return $found;
	}//end verifyFamily()

	/**
	 * The line naming what differs between a source and its copy, or null when they match or there is no copy.
	 *
	 * @param array{0: ObjectEntity, 1: ObjectEntity|null} $pair The source and its copy.
	 * @param string                           $targetSchema The copy's schema.
	 *
	 * @return string|null The line, or null.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function differenceOf(array $pair, string $targetSchema): ?string {
		$uuid = trim((string) $pair[0]->getUuid());
		if ($uuid === '' || $pair[1] === null) {
			return null;
		}

		$differing = (new SessionCopyComparison())->differences(source: $pair[0]->getObject(), copy: $pair[1]->getObject(), targetSchema: $targetSchema);
		if ($differing === []) {
			return null;
		}

		return $targetSchema . ' ' . $uuid . ': ' . implode(', ', $differing);
	}//end differenceOf()

	/**
	 * Copy one source schema onto its target, live rows and archived rows alike.
	 *
	 * @param ObjectService $objectService OpenRegister's object read/write path.
	 * @param FamilyMigration $family One schema family being moved, and where progress is reported.
	 *
	 * @return array{copied: int, present: int, failed: int} The per-family counts.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function migrateFamily(ObjectService $objectService, FamilyMigration $family): array {
		$counts = ['copied' => 0, 'present' => 0, 'failed' => 0];
		foreach ($this->readSource(objectService: $objectService, schema: $family->sourceSchema) as $source) {
			$migrated = new MigratedConversation(
				sourceSchema: $family->sourceSchema,
				targetSchema: $family->targetSchema,
				uuid: trim((string) $source->getUuid()),
				source: $source
			);
			$counts[$this->migrateRow(objectService: $objectService, migrated: $migrated)]++;
		}

		$family->output->info(
			sprintf('  %s → %s: %d copied, %d already present, %d failed', $family->sourceSchema, $family->targetSchema, ...array_values($counts))
		);

		return $counts;
	}//end migrateFamily()

	/**
	 * Copy one row unless the target already has it.
	 *
	 * @param ObjectService        $objectService The object service.
	 * @param MigratedConversation $migrated      The row, its uuid and both schemas.
	 *
	 * @return string The count it lands in: copied, present or failed (also for a row without a uuid).
	 */
	private function migrateRow(ObjectService $objectService, MigratedConversation $migrated): string {
		if ($migrated->uuid === '') {
			$this->logger->error(
				'[hermiq] session-data-migration: a ' . $migrated->sourceSchema . ' row carries no uuid and was skipped.'
			);
			return 'failed';
		}

		if ($this->objectExists(schema: $migrated->targetSchema, uuid: $migrated->uuid) === true) {
			return 'present';
		}

		if ($this->persist(objectService: $objectService, migrated: $migrated) === true) {
			return 'copied';
		}

		return 'failed';
	}//end migrateRow()

	/**
	 * Every source object of one schema, INCLUDING the soft-deleted ones.
	 *
	 * 🔴 Two reads, deliberately. `ObjectService` returns live rows only, and its
	 * `_includeDeleted` parameter does not change that — measured 2026-09-07, it moved the
	 * reported total from 1 to 10 while the result set stayed at 1 row, because the flag
	 * reaches the count query and not the row query. Nine of ten conversations on that
	 * instance were archived. A migration reading only the first path silently leaves them
	 * behind and empties the Archive tab.
	 *
	 * `findDeletedAcrossAllMagicTables()` is the read that returns them; it is what
	 * `DeletedController::index()` uses. It has no schema filter, so the rows are filtered
	 * here.
	 *
	 * @param ObjectService $objectService OpenRegister's object read path.
	 * @param string        $schema        Source schema slug.
	 *
	 * @return array<int, ObjectEntity> Source objects, live first then archived.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function readSource(ObjectService $objectService, string $schema): array {
		$rows = $this->liveRows(objectService: $objectService, schema: $schema);

		return array_values($this->withArchivedRows(rows: $rows, schema: $schema));
	}//end readSource()

	/**
	 * The live objects of a source schema, by uuid; a failed read is logged and yields none.
	 *
	 * @param ObjectService $objectService OpenRegister's object service.
	 * @param string $schema The source schema slug.
	 *
	 * @return array<string, ObjectEntity> The live objects by uuid.
	 */
	private function liveRows(ObjectService $objectService, string $schema): array {
		try {
			$live = $objectService->setRegister(self::REGISTER_SLUG)->setSchema($schema)
				->searchObjectsPaginated(query: ['_limit' => 10000]);
		} catch (Throwable $e) {
			$this->logger->error(
				'[hermiq] session-data-migration: live read of ' . $schema . ' failed: ' . $e->getMessage()
			);
			return [];
		}

		return $this->entitiesByUuid(objects: ($live['results'] ?? []));

	}//end liveRows()

	/**
	 * The object entities among the read results, by uuid.
	 *
	 * @param iterable<mixed> $objects The read results.
	 *
	 * @return array<string, ObjectEntity> The entities by uuid.
	 */
	private function entitiesByUuid(iterable $objects): array {
		$rows = [];
		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity) {
				$rows[(string) $object->getUuid()] = $object;
			}
		}

		return $rows;

	}//end entitiesByUuid()

	/**
	 * Add the archived (soft-deleted) objects of the source schema; an archived copy
	 * replaces a live one with the same uuid in place. A failed read is logged loudly.
	 *
	 * @param array<string, ObjectEntity> $rows The objects read so far, by uuid.
	 * @param string $schema The source schema slug.
	 *
	 * @return array<string, ObjectEntity> The objects by uuid.
	 */
	private function withArchivedRows(array $rows, string $schema): array {
		try {
			$rows = array_replace($rows, $this->archivedRows(schema: $schema));
		} catch (Throwable $e) {
			// Loud, not swallowed: without this read the archived objects are simply
			// absent, and a migration that quietly drops nine tenths of the data is the
			// exact failure this method exists to prevent.
			$this->logger->error(
				'[hermiq] session-data-migration: ARCHIVED read of ' . $schema
				. ' failed, archived objects were NOT migrated: ' . $e->getMessage()
			);
		}

		return $rows;

	}//end withArchivedRows()

	/**
	 * The archived objects of the source schema, by uuid; none when the schema is unknown.
	 *
	 * @param string $schema The source schema slug.
	 *
	 * @return array<string, ObjectEntity> The archived objects by uuid.
	 */
	private function archivedRows(string $schema): array {
		$schemaId = $this->schemas->idFor(registerSlug: self::REGISTER_SLUG, schemaSlug: $schema);
		if ($schemaId === null) {
			return [];
		}

		$mapper = $this->container->get(\OCA\OpenRegister\Db\MagicMapper::class);
		$deleted = $mapper->findDeletedAcrossAllMagicTables(limit: 10000, offset: 0);

		return $this->entitiesByUuid(
			objects: array_filter(
				$deleted,
				static fn (mixed $object): bool => $object instanceof ObjectEntity && (string) $object->getSchema() === $schemaId
			)
		);

	}//end archivedRows()

	/**
	 * Whether a target object already exists under this uuid.
	 *
	 * @param string $schema Target schema slug.
	 * @param string $uuid   The uuid to look for.
	 *
	 * @return bool True when it exists.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function objectExists(string $schema, string $uuid): bool {
		try {
			$registerMapper = $this->container->get(\OCA\OpenRegister\Db\RegisterMapper::class);
			$schemaMapper = $this->container->get(\OCA\OpenRegister\Db\SchemaMapper::class);
			$mapper = $this->container->get(\OCA\OpenRegister\Db\MagicMapper::class);

			$schemaId = $this->schemas->idFor(registerSlug: self::REGISTER_SLUG, schemaSlug: $schema);
			if ($schemaId === null) {
				return false;
			}

			// 🔴 `includeDeleted: true`, AND THE MAPPER RATHER THAN ObjectService. Two
			// separate traps, both measured on this step:
			//
			//   - `ObjectService::find()` excludes soft-deleted rows, so an ARCHIVED
			//     session reads as absent. A re-run then reported "8 copied, 2 already
			//     present" when all ten existed, and rewrote nine archived objects —
			//     which is exactly the overwrite the idempotency guarantee forbids,
			//     because it would undo an edit made through the UI afterwards.
			//   - passing `schema:` to `ObjectService::find()` does not guarantee the
			//     answer belongs to it: it returned the SOURCE conversation when asked
			//     for a session with the same uuid, so the one live conversation was
			//     reported "already present" and never migrated at all.
			//
			// The mapper, given register and schema explicitly, reads one table.
			$register = $registerMapper->find(id: self::REGISTER_SLUG, _rbac: false, _multitenancy: false);
			$mapper->findObject(
				find: new MagicIdentifierFind(identifier: $uuid, includeDeleted: true, registerIdScope: $register->getId()),
				table: new RegisterSchema(register: $register, schema: $schemaMapper->find((int) $schemaId)),
				_rbac: false,
				_multitenancy: false
			);
			return true;
		} catch (Throwable) {
			// The mapper throws when it finds nothing, which is the ordinary case on a
			// first run rather than a fault.
			return false;
		}
	}//end objectExists()

	/**
	 * Write one target object, carrying the source's identity and provenance across.
	 *
	 * 🔴 The object is built in FULL. `saveObject()` is PUT-semantic, so a property left
	 * out of the payload is written away rather than left alone.
	 *
	 * @param ObjectService $objectService OpenRegister's object write path.
	 * @param MigratedConversation $migrated One conversation being moved to a session, and its source and target schemas.
	 *
	 * @return bool True when the write succeeded.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function persist(ObjectService $objectService, MigratedConversation $migrated): bool {
		$sourceSchema = $migrated->sourceSchema;
		$targetSchema = $migrated->targetSchema;
		$uuid = $migrated->uuid;
		$source = $migrated->source;
		// `getObject()` is declared `: array`, so no shape guard is needed here.
		$data = $source->getObject();

		// A message's `conversationId` becomes a turn's `sessionId` and every migrated session
		// is opened by a person; the verification pass reads the same mapping.
		$data = (new SessionCopyPayload())->build(source: $data, targetSchema: $targetSchema);

		$self = $this->buildSelf(source: $source);
		if ($self !== []) {
			$data['@self'] = $self;
		}

		try {
			$objectService->saveObject(
				object: $data,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: $targetSchema),
					uuid: $uuid
				),
				_rbac: false,
				_multitenancy: false
			);

			$this->carryProvenance(
				sourceSchema: $sourceSchema,
				target: new ProvenanceTarget(
					targetSchema: $targetSchema,
					uuid: $uuid
				)
			);
			return true;
		} catch (Throwable $e) {
			// A uuid collision with a soft-deleted tombstone lands here. It is reported
			// and never auto-purged: the unique index has no `WHERE _deleted IS NULL`, so
			// a tombstone holds its uuid forever, and a collision means something
			// unexpected exists that a person should look at.
			$this->logger->error(
				'[hermiq] session-data-migration: failed to write ' . $targetSchema . ' ' . $uuid
				. ' (a soft-deleted tombstone may hold this uuid; it is NOT purged automatically): '
				. $e->getMessage()
			);
			return false;
		}//end try
	}//end persist()

	/**
	 * Copy the source row's provenance onto the object just written.
	 *
	 * 🔴 THE WRITE PATH DOES NOT PRESERVE ANY OF IT, and each failure is silent:
	 * `saveObject()` ignores `@self.deleted` so an archived object arrives live, stamps
	 * `_owner` from the acting identity, and stamps `_created`/`_updated` with now. All
	 * three were measured on this step before this method existed.
	 *
	 * @param string $sourceSchema Source schema slug, read for the original values.
	 * @param ProvenanceTarget $target The object whose provenance is carried to its new schema.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function carryProvenance(string $sourceSchema, ProvenanceTarget $target): void {
		$targetSchema = $target->targetSchema;
		$uuid = $target->uuid;
		try {
			$sourceTable = $this->columns->tableFor(schemaSlug: $sourceSchema);
			$targetTable = $this->columns->tableFor(schemaSlug: $targetSchema);
			if ($sourceTable === null || $targetTable === null) {
				throw new RuntimeException('a magic table could not be resolved');
			}

			$row = $this->columns->read(sourceTable: $sourceTable, uuid: $uuid);
			$this->columns->write(targetTable: $targetTable, uuid: $uuid, row: $row);
		} catch (Throwable $e) {
			// Loud. An archived object silently arriving live, or history re-dated to
			// today, is the failure this method exists to stop, and neither is visible
			// from the counts alone.
			$this->logger->error(
				'[hermiq] session-data-migration: ' . $uuid . ' was migrated but its PROVENANCE '
				. '(owner/created/updated/archive marker) could not be carried across: ' . $e->getMessage()
			);
		}//end try
	}//end carryProvenance()

	/**
	 * The provenance block that travels with a migrated object.
	 *
	 * 🔴 THE ARCHIVE MARKER IS PART OF IT. Without `deleted`, every archived conversation
	 * arrives as a LIVE session: the chat list fills with threads the user archived and
	 * the Archive tab empties. That is the visible symptom the spec's task 3.4 names, and
	 * it is a data-shape bug rather than a crash, so nothing reports it.
	 *
	 * @param ObjectEntity $source The source object.
	 *
	 * @return array<string, mixed> The `@self` block, or [] when nothing is worth carrying.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function buildSelf(ObjectEntity $source): array {
		$carry = [
			'organisation' => $this->stringOrNull(value: $source->getOrganisation()),
			'created' => $this->stringOrNull(value: $source->getCreated()),
			'updated' => $this->stringOrNull(value: $source->getUpdated()),
		];

		$self = array_filter($carry, static fn (?string $value): bool => $value !== null);

		// `deleted` is deliberately NOT set here. `saveObject()` ignores it, so putting it
		// on `@self` reads as if the archive state travels when it does not.
		// carryProvenance() writes the columns afterwards.
		return $self;
	}//end buildSelf()

	/**
	 * A non-empty string, or null.
	 *
	 * @param mixed $value The candidate.
	 *
	 * @return string|null The trimmed string, or null when empty or not stringable.
	 *
	 * @spec exclude Local scalar coercion helper; no behavioural spec.
	 */
	private function stringOrNull(mixed $value): ?string {
		if ($value instanceof \DateTimeInterface) {
			return $value->format('c');
		}

		if (is_scalar($value) === false) {
			return null;
		}

		$string = trim((string) $value);
		if ($string === '') {
			return null;
		}

		return $string;
	}//end stringOrNull()

	/**
	 * Record what the step did, so it can be read back rather than inferred.
	 *
	 * @param string $outcome One of migrated|partial|unavailable.
	 * @param string $detail  The counts, or the failure cause.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function recordOutcome(string $outcome, string $detail = ''): void {
		try {
			$this->appConfig->setValueString(\OCA\Hermiq\Kernel\AppIdentity::APP_ID, self::OUTCOME_KEY, $outcome);
			$this->appConfig->setValueString(
				\OCA\Hermiq\Kernel\AppIdentity::APP_ID,
				self::OUTCOME_DETAIL_KEY,
				$detail
			);
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] session-data-migration: could not record outcome: ' . $e->getMessage());
		}
	}//end recordOutcome()
}//end class
