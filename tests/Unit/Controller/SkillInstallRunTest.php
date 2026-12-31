<?php

/**
 * Unit tests for SkillInstallRun.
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
 * @spec openspec/changes/archive/2026-09-06-skills-marketplace/tasks.md#4-controller-routes
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SkillInstallRun;
use PHPUnit\Framework\TestCase;

/**
 * A skill install keeps its package and source, and installs from `local`, `org` or `hub` only.
 *
 * @covers \OCA\Hermiq\Controller\SkillInstallRun
 *
 * @spec openspec/changes/archive/2026-09-06-skills-marketplace/tasks.md#4-controller-routes
 */
final class SkillInstallRunTest extends TestCase {

	/**
	 * The three known sources are installed from as given.
	 *
	 * @return void
	 */
	public function testAKnownSourceIsKept(): void {
		foreach (['local', 'org', 'hub'] as $source) {
			$this->assertSame($source, (new SkillInstallRun('pkg', $source))->installSource());
		}
	}

	/**
	 * Anything else, an empty or differently cased source included, installs as `hub`.
	 *
	 * @return void
	 */
	public function testAnyOtherSourceInstallsAsHub(): void {
		foreach (['', 'github', 'LOCAL', 'Org', ' hub'] as $source) {
			$this->assertSame('hub', (new SkillInstallRun('pkg', $source))->installSource(), $source);
		}
	}

	/**
	 * The package and the source as requested stay readable, and the run starts without auxiliary files.
	 *
	 * @return void
	 */
	public function testTheRequestIsKeptAsGiven(): void {
		$run = new SkillInstallRun('my-skill', 'github');

		$this->assertSame('my-skill', $run->package);
		$this->assertSame('github', $run->source);
		$this->assertSame([], $run->auxFiles);

		$run->auxFiles = ['a.md' => 'text'];
		$this->assertSame(['a.md' => 'text'], $run->auxFiles);
	}
}
