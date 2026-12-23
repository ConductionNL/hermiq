<?php

/**
 * Hermiq: tests for one agent's answer cache setting.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\AnswerCache
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\AnswerCache;

use OCA\Hermiq\Service\AnswerCache\AnswerCacheSetting;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The setting reads the agent's `answerCache` block and clamps its lifetime.
 */
#[CoversClass(AnswerCacheSetting::class)]
class AnswerCacheSettingTest extends TestCase {

	/**
	 * A missing or non-object block reads as empty, so every key gives its default.
	 *
	 * @return void
	 */
	public function testMissingOrInvalidBlockGivesDefaults(): void {
		foreach ([[], ['answerCache' => 'on']] as $agentData) {
			$setting = new AnswerCacheSetting(agentData: $agentData);
			$this->assertFalse(condition: $setting->value(key: 'enabled', default: false));
			$this->assertSame(expected: 'off', actual: $setting->value(key: 'similarity', default: 'off'));
			$this->assertSame(expected: 1440, actual: $setting->ttlMinutes(default: 1440, max: 43200));
		}
	}//end testMissingOrInvalidBlockGivesDefaults()

	/**
	 * Stored values are returned as they are.
	 *
	 * @return void
	 */
	public function testStoredValuesAreReturned(): void {
		$setting = new AnswerCacheSetting(agentData: ['answerCache' => ['enabled' => true, 'similarity' => 'user', 'ttlMinutes' => 60]]);

		$this->assertTrue(condition: $setting->value(key: 'enabled', default: false));
		$this->assertSame(expected: 'user', actual: $setting->value(key: 'similarity', default: 'off'));
		$this->assertSame(expected: 60, actual: $setting->ttlMinutes(default: 1440, max: 43200));
	}//end testStoredValuesAreReturned()

	/**
	 * A lifetime below 1 or not a number falls back to the default; one above the cap is capped.
	 *
	 * @return void
	 */
	public function testLifetimeIsClamped(): void {
		foreach ([0, -5, '60', null] as $minutes) {
			$setting = new AnswerCacheSetting(agentData: ['answerCache' => ['ttlMinutes' => $minutes]]);
			$this->assertSame(expected: 1440, actual: $setting->ttlMinutes(default: 1440, max: 43200));
		}

		$setting = new AnswerCacheSetting(agentData: ['answerCache' => ['ttlMinutes' => 99999]]);
		$this->assertSame(expected: 43200, actual: $setting->ttlMinutes(default: 1440, max: 43200));
	}//end testLifetimeIsClamped()
}//end class
