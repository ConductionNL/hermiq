<?php

/**
 * Hermiq SessionCopyReads
 *
 * How the read-back reaches the migrated data: the source objects of a schema and the stored
 * copy of one object.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Migration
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

namespace OCA\Hermiq\Repair\Migration;

use Closure;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The two reads a read-back needs.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
final class SessionCopyReads {

	/**
	 * The uuids this run copied, by source schema slug.
	 *
	 * @var array<string, list<string>>
	 */
	private array $copied = [];

	/**
	 * Constructor.
	 *
	 * @param Closure                    $sourcesOf Takes a source schema slug; returns its source objects (ObjectEntity list).
	 * @param Closure                    $copyOf    Takes a target schema slug and a uuid; returns the stored ObjectEntity or null.
	 */
	public function __construct(
		private readonly Closure $sourcesOf,
		private readonly Closure $copyOf,
	) {
	}//end __construct()

	/**
	 * Limit the read-back to the rows this run copied.
	 *
	 * @param array<string, list<string>> $copied The uuids this run copied, by source schema slug.
	 *
	 * @return static This instance.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function copiedIn(array $copied): static {
		$this->copied = $copied;

		return $this;
	}//end copiedIn()

	/**
	 * The source objects of a schema that this run copied; rows copied by an earlier run, and
	 * possibly edited since, are not compared.
	 *
	 * @param string $schema The source schema slug.
	 *
	 * @return array<int, ObjectEntity> The source objects copied in this run.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function sources(string $schema): array {
		$copied = $this->copied[$schema] ?? [];

		return array_values(
			array_filter(
				($this->sourcesOf)($schema),
				static fn (ObjectEntity $source): bool => in_array(trim((string) $source->getUuid()), $copied, true)
			)
		);
	}//end sources()

	/**
	 * The stored copy of one object, or null.
	 *
	 * @param string $schema The target schema slug.
	 * @param string $uuid   The uuid.
	 *
	 * @return ObjectEntity|null The stored copy.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function copy(string $schema, string $uuid): ?ObjectEntity {
		return ($this->copyOf)($schema, $uuid);
	}//end copy()
}//end class
