<?php

/**
 * Unit tests for the SavesRefreshedSeedSkill trait.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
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

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\SavesRefreshedSeedSkill;
use OCA\Hermiq\Repair\Seed\RefreshedSeedSkill;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * The refreshed payload is saved over the stored skill, under its uuid, in system context.
 */
class SavesRefreshedSeedSkillTest extends TestCase {

	/**
	 * The save carries the payload, the stored uuid, the register and schema, and no RBAC or multitenancy.
	 *
	 * @return void
	 */
	public function testSavesThePayloadUnderTheStoredUuidInSystemContext(): void {
		$existing = new ObjectEntity();
		$existing->setUuid('uuid-123');

		$service = new class {
			/** @var array<string, mixed> */
			public array $call = [];

			public function saveObject(array $object, object $options, bool $_rbac, bool $_multitenancy): void {
				$this->call = [
					'object' => $object,
					'uuid' => $options->uuid,
					'register' => $options->target->register,
					'schema' => $options->target->schema,
					'rbac' => $_rbac,
					'multitenancy' => $_multitenancy,
				];
			}
		};

		$step = new class {
			use SavesRefreshedSeedSkill;

			private const REGISTER_SLUG = 'hermiq';
			private const SKILL_SCHEMA = 'agentskill';

			public function save(object $service, ObjectEntity $existing, array $payload): void {
				$this->saveRefreshedSkill(objectService: $service, refreshed: new RefreshedSeedSkill(skill: $existing, payload: $payload));
			}
		};

		$step->save($service, $existing, ['name' => 'tender-summary', 'lastActivityAt' => '2026-12-28']);

		$this->assertSame(['name' => 'tender-summary', 'lastActivityAt' => '2026-12-28'], $service->call['object']);
		$this->assertSame('uuid-123', $service->call['uuid']);
		$this->assertSame('hermiq', $service->call['register']);
		$this->assertSame('agentskill', $service->call['schema']);
		$this->assertFalse($service->call['rbac']);
		$this->assertFalse($service->call['multitenancy']);
	}//end testSavesThePayloadUnderTheStoredUuidInSystemContext()
}//end class
