<?php

/**
 * Hermiq GuardrailPolicyReader unit tests (agent-guardrails stored policy reading).
 *
 * The reader is lenient by design: a malformed stored policy degrades to the
 * safe default per field (off / auto / empty) instead of failing the run.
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
 * @spec openspec/specs/agent-guardrails/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\GuardrailPolicyReader;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for GuardrailPolicyReader.
 */
class GuardrailPolicyReaderTest extends TestCase {

	/**
	 * The package allowlist keeps trimmed, unique, non-empty strings only.
	 *
	 * @return void
	 */
	public function testPackageAllowlistKeepsTrimmedUniqueStrings(): void {
		$reader = new GuardrailPolicyReader();

		self::assertSame([], $reader->lenientPackageAllowlist('numpy'));
		self::assertSame(
			['numpy', 'pandas'],
			$reader->lenientPackageAllowlist([' numpy ', '', '   ', 42, null, 'pandas', 'numpy'])
		);
	}//end testPackageAllowlistKeepsTrimmedUniqueStrings()

	/**
	 * Input filters keep known actions and fall back to off for anything else.
	 *
	 * @return void
	 */
	public function testInputFiltersFallBackToOff(): void {
		$reader = new GuardrailPolicyReader();

		self::assertSame(
			['piiAction' => 'redact', 'promptInjectionAction' => 'block'],
			$reader->lenientInputFilters(['piiAction' => 'redact', 'promptInjectionAction' => 'block'])
		);
		self::assertSame(
			['piiAction' => 'off', 'promptInjectionAction' => 'off'],
			$reader->lenientInputFilters(['piiAction' => 'shred', 'promptInjectionAction' => 'redact'])
		);
		self::assertSame(['piiAction' => 'off', 'promptInjectionAction' => 'off'], $reader->lenientInputFilters('block'));
	}//end testInputFiltersFallBackToOff()

	/**
	 * Output filters keep a known PII action and fall back to off.
	 *
	 * @return void
	 */
	public function testOutputFiltersFallBackToOff(): void {
		$reader = new GuardrailPolicyReader();

		self::assertSame(['piiAction' => 'block'], $reader->lenientOutputFilters(['piiAction' => 'block']));
		self::assertSame(['piiAction' => 'off'], $reader->lenientOutputFilters(['piiAction' => 'BLOCK']));
		self::assertSame(['piiAction' => 'off'], $reader->lenientOutputFilters(null));
	}//end testOutputFiltersFallBackToOff()

	/**
	 * The tool policy drops entries without a tool id and defaults unknown classifications to auto.
	 *
	 * @return void
	 */
	public function testToolPolicyDropsBadEntriesAndDefaultsToAuto(): void {
		$reader = new GuardrailPolicyReader();

		self::assertSame([], $reader->lenientToolPolicy('deny'));
		self::assertSame(
			[
				['toolId' => 'mail.send', 'classification' => 'confirm'],
				['toolId' => 'files.delete', 'classification' => 'auto'],
				['toolId' => 'web.fetch', 'classification' => 'auto'],
			],
			$reader->lenientToolPolicy(
				[
					['toolId' => 'mail.send', 'classification' => 'confirm'],
					['toolId' => 'files.delete', 'classification' => 'nuke'],
					['toolId' => 'web.fetch'],
					['classification' => 'deny'],
					['toolId' => '', 'classification' => 'deny'],
					'calendar.read',
				]
			)
		);
	}//end testToolPolicyDropsBadEntriesAndDefaultsToAuto()
}//end class
