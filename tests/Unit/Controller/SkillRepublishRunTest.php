<?php

/**
 * Hermiq SkillRepublishRun unit tests (a skill is republishable once it names its GitHub repo).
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
 * @spec openspec/specs/skills-catalog/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SkillRepublishRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for SkillRepublishRun.
 */
class SkillRepublishRunTest extends TestCase {

	/**
	 * A run for a skill with the given data.
	 *
	 * @param array<string, mixed> $data The skill data.
	 *
	 * @return SkillRepublishRun
	 */
	private function runFor(array $data): SkillRepublishRun {
		$skill = new ObjectEntity();
		$skill->setObject($data);
		return new SkillRepublishRun(skillId: 'skill-1', skill: $skill);
	}//end runFor()

	/**
	 * Owner and repo come from the skill; both are needed to count as published.
	 *
	 * @return void
	 */
	public function testPublishedNeedsOwnerAndRepo(): void {
		$published = $this->runFor(['githubOwner' => 'conduction', 'githubRepo' => 'skills']);
		self::assertSame('conduction', $published->owner());
		self::assertSame('skills', $published->repo());
		self::assertTrue($published->isPublished());

		self::assertFalse($this->runFor(['githubOwner' => 'conduction'])->isPublished());
		self::assertFalse($this->runFor(['githubRepo' => 'skills'])->isPublished());
		self::assertSame('', $this->runFor([])->owner());
	}//end testPublishedNeedsOwnerAndRepo()
}//end class
