<?php

/**
 * Unit tests for DraftRejection.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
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
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\DraftRejection;
use PHPUnit\Framework\TestCase;

/**
 * A draft rejection carries the draft, the curator, their note and the learnings marked bad.
 *
 * @covers \OCA\Hermiq\Controller\DraftRejection
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
 */
final class DraftRejectionTest extends TestCase {

	/**
	 * Every constructor argument is readable under its own name.
	 *
	 * @return void
	 */
	public function testKeepsEveryValueItWasBuiltWith(): void {
		$refs      = ['learning-1', 'learning-2'];
		$rejection = new DraftRejection('draft-uuid', 'curator', 'Too vague', $refs);

		$this->assertSame('draft-uuid', $rejection->draftId);
		$this->assertSame('curator', $rejection->deciderUid);
		$this->assertSame('Too vague', $rejection->note);
		$this->assertSame($refs, $rejection->refs);
	}//end testKeepsEveryValueItWasBuiltWith()

	/**
	 * A rejection without marked learnings holds an empty list, not null.
	 *
	 * @return void
	 */
	public function testAcceptsNoMarkedLearnings(): void {
		$rejection = new DraftRejection('d', 'u', '', []);

		$this->assertSame([], $rejection->refs);
		$this->assertSame('', $rejection->note);
	}//end testAcceptsNoMarkedLearnings()

	/**
	 * The values cannot be changed after construction.
	 *
	 * @return void
	 */
	public function testValuesAreReadOnly(): void {
		$rejection = new DraftRejection('d', 'u', 'n', []);

		$this->expectException(\Error::class);
		$rejection->note = 'changed';
	}//end testValuesAreReadOnly()
}//end class
