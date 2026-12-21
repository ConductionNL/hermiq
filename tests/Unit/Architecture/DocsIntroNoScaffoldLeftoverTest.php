<?php

/**
 * The docs intro describes Hermiq's shipped features, not the app template's scaffold (beta-alignment).
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Architecture
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/beta-alignment/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Reads docs/intro.md and refuses scaffold components that Hermiq does not ship.
 */
final class DocsIntroNoScaffoldLeftoverTest extends TestCase {

	/**
	 * The "What is this?" feature list names no app-template scaffold component, and none exists in lib/.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/beta-alignment/spec.md
	 */
	public function testTheIntroDescribesNoScaffoldComponent(): void {
		$root = dirname(__DIR__, 3);
		$intro = (string)file_get_contents($root . '/docs/intro.md');
		$this->assertNotSame('', $intro, 'docs/intro.md must exist and not be empty');

		foreach (['ExampleWidget', 'ExampleToolProvider'] as $scaffold) {
			$this->assertStringNotContainsString($scaffold, $intro, $scaffold . ' is app-template scaffold, not a Hermiq feature');
			$this->assertSame([], glob($root . '/lib/**/' . $scaffold . '.php') ?: [], $scaffold . ' must not ship in lib/');
			$this->assertFileDoesNotExist($root . '/lib/' . $scaffold . '.php');
		}
	}//end testTheIntroDescribesNoScaffoldComponent()
}//end class
