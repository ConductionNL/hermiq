<?php

/**
 * Tests for EvalRunTrigger: the dataset's linked skills and cases.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Hermiq\Service\EvalRunTrigger;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The triggered run reads the dataset's linked skills and cases.
 */
#[CoversClass(EvalRunTrigger::class)]
final class EvalRunTriggerTest extends TestCase {

	/**
	 * Linked skills keep only non-empty strings, once each, reindexed.
	 *
	 * @return void
	 */
	public function testLinkedSkillsAreNonEmptyUniqueStrings(): void {
		$trigger = $this->trigger(object: ['skillRefs' => ['s-1', '', 7, 's-2', 's-1', null]]);

		self::assertSame(expected: ['s-1', 's-2'], actual: $trigger->linkedSkillIds());
	}//end testLinkedSkillsAreNonEmptyUniqueStrings()

	/**
	 * A dataset without a skillRefs list links no skills and has no cases.
	 *
	 * @return void
	 */
	public function testMissingOrMalformedListsReadAsEmpty(): void {
		self::assertSame(expected: [], actual: $this->trigger(object: [])->linkedSkillIds());
		self::assertSame(expected: [], actual: $this->trigger(object: ['skillRefs' => 'not-a-list'])->linkedSkillIds());
		self::assertSame(expected: [], actual: $this->trigger(object: ['cases' => 'not-a-list'])->cases());
	}//end testMissingOrMalformedListsReadAsEmpty()

	/**
	 * The cases are returned as the dataset holds them.
	 *
	 * @return void
	 */
	public function testCasesAreReturnedAsStored(): void {
		$cases = [['input' => 'hi', 'expected' => 'hello'], ['input' => 'bye']];

		self::assertSame(expected: $cases, actual: $this->trigger(object: ['cases' => $cases])->cases());
	}//end testCasesAreReturnedAsStored()

	/**
	 * A trigger over a dataset holding the given object.
	 *
	 * @param array<string, mixed> $object The dataset's object.
	 *
	 * @return EvalRunTrigger
	 */
	private function trigger(array $object): EvalRunTrigger {
		$dataset = new ObjectEntity();
		$dataset->setObject($object);

		return new EvalRunTrigger(dataset: $dataset, startedAt: new DateTimeImmutable());
	}//end trigger()
}//end class
