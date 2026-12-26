<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for LearnerSignalRegister::slugOrReason.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\LearnerSignalRegister;
use OCA\Hermiq\Tests\Unit\Support\FakeSlugResolver;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The register slug, or why there is none.
 */
class LearnerSignalRegisterTest extends TestCase {

	/**
	 * A register over a fixed instance.
	 *
	 * @param bool              $installed Whether the learner-signal app is installed.
	 * @param array<int,string> $present   The register slugs on the instance.
	 *
	 * @return LearnerSignalRegister
	 */
	private function register(bool $installed, array $present): LearnerSignalRegister {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn($installed);

		return new LearnerSignalRegister(new FakeSlugResolver($present), $appManager, $this->createMock(LoggerInterface::class));
	}//end register()

	/**
	 * No app: no slug, the app-absent reason.
	 *
	 * @return void
	 */
	public function testAMissingAppGivesTheAppAbsentReason(): void {
		$this->assertSame(
			['slug' => null, 'reason' => LearnerSignalRegister::REASON_APP_ABSENT],
			$this->register(false, ['learniq'])->slugOrReason()
		);
	}//end testAMissingAppGivesTheAppAbsentReason()

	/**
	 * The app without its register: no slug, the register-absent reason.
	 *
	 * @return void
	 */
	public function testAnInstalledAppWithoutItsRegisterGivesTheRegisterAbsentReason(): void {
		$this->assertSame(
			['slug' => null, 'reason' => LearnerSignalRegister::REASON_REGISTER_ABSENT],
			$this->register(true, [])->slugOrReason()
		);
	}//end testAnInstalledAppWithoutItsRegisterGivesTheRegisterAbsentReason()

	/**
	 * The app with its register: the slug, no reason.
	 *
	 * @return void
	 */
	public function testAnInstalledAppWithItsRegisterGivesTheSlug(): void {
		$this->assertSame(
			['slug' => 'learniq', 'reason' => null],
			$this->register(true, ['learniq'])->slugOrReason()
		);
	}//end testAnInstalledAppWithItsRegisterGivesTheSlug()
}//end class
