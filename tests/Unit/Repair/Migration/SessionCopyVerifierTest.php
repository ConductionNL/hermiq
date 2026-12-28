<?php

/**
 * Tests for SessionCopyVerifier.
 *
 * @license EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair\Migration;

use OCA\Hermiq\Repair\Migration\SessionCopyVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SessionCopyVerifier::class)]
final class SessionCopyVerifierTest extends TestCase {

	/**
	 * A faithful session copy has no differing property.
	 */
	public function testAFaithfulSessionCopyHasNoFindings(): void {
		$source = ['title' => 'Plan', 'archived' => false];
		$copy = ['title' => 'Plan', 'archived' => false, 'triggerOrigin' => 'human', '@self' => ['id' => 'x']];

		self::assertSame([], (new SessionCopyVerifier())->differences(source: $source, copy: $copy, isTurn: false));
	}//end testAFaithfulSessionCopyHasNoFindings()

	/**
	 * An altered or dropped property is named.
	 */
	public function testAnAlteredCopyNamesTheProperty(): void {
		$source = ['title' => 'Plan', 'summary' => 'Quarter'];
		$copy = ['title' => 'Changed', 'triggerOrigin' => 'human'];

		self::assertSame(['summary', 'title'], (new SessionCopyVerifier())->differences(source: $source, copy: $copy, isTurn: false));
	}//end testAnAlteredCopyNamesTheProperty()

	/**
	 * A turn carries its parent under the session name, not the conversation name.
	 */
	public function testATurnIsExpectedUnderTheSessionParentName(): void {
		$source = ['conversationId' => 'c-1', 'content' => 'Hello'];

		self::assertEqualsCanonicalizing(
			['sessionId' => 'c-1', 'content' => 'Hello'],
			(new SessionCopyVerifier())->expectedCopy(source: $source, isTurn: true)
		);
		self::assertSame(
			[],
			(new SessionCopyVerifier())->differences(source: $source, copy: ['sessionId' => 'c-1', 'content' => 'Hello'], isTurn: true)
		);
		self::assertSame(
			['sessionId'],
			(new SessionCopyVerifier())->differences(source: $source, copy: ['conversationId' => 'c-1', 'content' => 'Hello'], isTurn: true)
		);
	}//end testATurnIsExpectedUnderTheSessionParentName()

	/**
	 * Findings name the corrupted object by uuid, a missing copy as `*`, and leave intact copies out.
	 */
	public function testFindingsNameTheCorruptedObjectOnly(): void {
		$sources = [
			'u-1' => ['title' => 'One'],
			'u-2' => ['title' => 'Two'],
			'u-3' => ['title' => 'Three'],
		];
		$copies = [
			'u-1' => ['title' => 'One', 'triggerOrigin' => 'human'],
			'u-2' => ['title' => '', 'triggerOrigin' => 'human'],
		];

		self::assertSame(
			['u-2' => ['title'], 'u-3' => ['*']],
			(new SessionCopyVerifier())->findings(sources: $sources, copies: $copies, isTurn: false)
		);
	}//end testFindingsNameTheCorruptedObjectOnly()

	/**
	 * An untouched set of copies yields no findings, so an empty result is evidence of a check.
	 */
	public function testUntouchedCopiesYieldNoFindings(): void {
		$sources = ['u-1' => ['title' => 'One']];
		$copies = ['u-1' => ['title' => 'One', 'triggerOrigin' => 'human']];

		self::assertSame([], (new SessionCopyVerifier())->findings(sources: $sources, copies: $copies, isTurn: false));
	}//end testUntouchedCopiesYieldNoFindings()
}//end class
