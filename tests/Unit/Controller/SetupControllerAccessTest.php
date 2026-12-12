<?php

/**
 * SetupController access: every wizard endpoint, status included, is admin-only.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SetupController;
use OCA\Hermiq\Settings\AdminSettings;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A non-admin must get 403 from the setup status, so nextcloud-vue's
 * useSetupStatus reads it as "not yours" and opens no wizard for them.
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */
class SetupControllerAccessTest extends TestCase {

	/**
	 * Each setup endpoint carries the admin-setting attribute and no NoAdminRequired.
	 *
	 * @return void
	 */
	public function testEveryWizardEndpointIsAdminOnly(): void {
		foreach (['status', 'saveConfig', 'runAction'] as $method) {
			$reflection = new ReflectionMethod(SetupController::class, $method);
			$attributes = $reflection->getAttributes(AuthorizedAdminSetting::class);
			$this->assertCount(expectedCount: 1, haystack: $attributes, message: $method.' must be admin-only');
			$arguments = $attributes[0]->getArguments();
			$this->assertSame(expected: AdminSettings::class, actual: ($arguments[0] ?? ($arguments['settings'] ?? null)), message: $method);
			$this->assertStringNotContainsString(needle: '@NoAdminRequired', haystack: (string) $reflection->getDocComment(), message: $method);
		}
	}//end testEveryWizardEndpointIsAdminOnly()
}//end class
