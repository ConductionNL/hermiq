<?php

/**
 * Hermiq SavesRefreshedSeedSkill trait.
 *
 * The write the skill seed repair steps share when a stored seed skill gets its
 * freshness payload back: one save of the existing object under its own uuid.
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
 * @spec openspec/specs/skill-maturity/spec.md#requirement-seeded-example-skills-demonstrate-distinct-maturity-levels
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\Hermiq\Repair\Seed\RefreshedSeedSkill;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Saves a refreshed seed skill; the using class defines REGISTER_SLUG and SKILL_SCHEMA.
 */
trait SavesRefreshedSeedSkill {

	/**
	 * Save the freshness payload over the stored skill, in system context (no RBAC, no multitenancy).
	 *
	 * @param object             $objectService OpenRegister's ObjectService.
	 * @param RefreshedSeedSkill $refreshed     The stored skill and the payload from the freshness service.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-seeded-example-skills-demonstrate-distinct-maturity-levels
	 */
	private function saveRefreshedSkill(object $objectService, RefreshedSeedSkill $refreshed): void {
		$objectService->saveObject(
			object: $refreshed->payload,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SKILL_SCHEMA),
				uuid: (string)$refreshed->skill->getUuid()
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveRefreshedSkill()

	/**
	 * Save a new seed skill in system context (no RBAC, no multitenancy).
	 *
	 * @param object               $objectService OpenRegister's ObjectService.
	 * @param array<string, mixed> $skill         The skill payload to create.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-seeded-example-skills-demonstrate-distinct-maturity-levels
	 */
	private function saveNewSkill(object $objectService, array $skill): void {
		$objectService->saveObject(
			object: $skill,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SKILL_SCHEMA)),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveNewSkill()
}//end trait
