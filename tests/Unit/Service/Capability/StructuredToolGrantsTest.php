<?php

/**
 * Hermiq-side proof of the structured-tool-grants scenarios against the real
 * OpenRegister ToolGrantSet that tests/bootstrap.php loads: identity, two
 * constrained grants, the legacy list and a map with a numeric key.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Capability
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
 * @spec openspec/specs/structured-tool-grants/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Capability;


use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\Capability\ToolGrantSet;
use PHPUnit\Framework\TestCase;

/**
 * The structured grant shape keeps every grant an agent was given.
 */
class StructuredToolGrantsTest extends TestCase {

	/**
	 * Stored and read back, a grant keeps its catalogue id, not its taxonomy.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/structured-tool-grants/spec.md#scenario-a-grant-round-trips-without-losing-its-identity
	 */
	public function testAGrantRoundTripsWithoutLosingItsIdentity(): void {
		$stored = ToolGrantSet::fromGrantStrings(ids: ['hermiq.listFiles'])->toStored();
		$back   = ToolGrantSet::fromStored(stored: $stored);

		self::assertSame(['hermiq.listFiles'], $back->toGrantStrings());
		self::assertSame(['hermiq.listFiles'], $back->toolIds());
		self::assertNotContains('hermiq.file.list', $back->toolIds());
	}//end testAGrantRoundTripsWithoutLosingItsIdentity()

	/**
	 * Two constrained grants for one tool both survive a store and read back.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/structured-tool-grants/spec.md#scenario-two-constrained-grants-for-one-tool-both-survive
	 */
	public function testTwoConstrainedGrantsForOneToolBothSurvive(): void {
		$grants = ['pipelinq.lead.search?status=open', 'pipelinq.lead.search?status=won'];
		$back   = ToolGrantSet::fromStored(stored: ToolGrantSet::fromGrantStrings(ids: $grants)->toStored());

		self::assertSame($grants, $back->toGrantStrings());
		$constraints = (new ToolGrantResolver())->argumentConstraints(grants: $back->toGrantStrings());
		self::assertSame(['open'], $constraints['pipelinq.lead.search'][0]['status']['values']);
		self::assertSame(['won'], $constraints['pipelinq.lead.search'][1]['status']['values']);
	}//end testTwoConstrainedGrantsForOneToolBothSurvive()

	/**
	 * A stored legacy list resolves as before and is not rewritten by being read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/structured-tool-grants/spec.md#scenario-a-legacy-list-is-honoured-unchanged
	 */
	public function testALegacyListIsHonouredUnchanged(): void {
		$legacy  = ['openregister.contact.read', 'hermiq.listFiles'];
		$catalog = [
			['name' => 'openregister_contact_read', 'mcpId' => 'openregister.contact.read'],
			['name' => 'hermiq_listFiles', 'mcpId' => 'hermiq.listFiles'],
		];
		$set = ToolGrantSet::fromStored(stored: $legacy);

		self::assertSame($legacy, $set->toGrantStrings());
		$resolver = new ToolGrantResolver();
		self::assertSame($legacy, $resolver->resolve(grants: $set->toGrantStrings(), catalog: $catalog));
	}//end testALegacyListIsHonouredUnchanged()

	/**
	 * A structured map holding a numeric key is still read as the structured shape.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/structured-tool-grants/spec.md#scenario-a-structured-map-with-a-numeric-key-is-not-mistaken-for-a-list
	 */
	public function testAStructuredMapWithANumericKeyIsNotMistakenForAList(): void {
		$stored    = ToolGrantSet::fromGrantStrings(ids: ['hermiq.listFiles', 'pipelinq.lead.search'])->toStored();
		$stored[0] = ['note' => ['read' => ['openregister.note.read']]];

		$set = ToolGrantSet::fromStored(stored: $stored);

		self::assertContains('hermiq.listFiles', $set->toolIds());
		self::assertContains('pipelinq.lead.search', $set->toolIds());
		self::assertFalse($set->isEmpty());
	}//end testAStructuredMapWithANumericKeyIsNotMistakenForAList()
}//end class
