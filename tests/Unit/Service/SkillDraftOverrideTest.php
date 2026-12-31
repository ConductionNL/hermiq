<?php

/**
 * Unit tests for SkillDraftOverride.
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
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\SkillDraftOverride;
use PHPUnit\Framework\TestCase;

/**
 * The draft under comparison keeps the skill id and the override it was given, and cannot be rewritten.
 *
 * @covers \OCA\Hermiq\Service\SkillDraftOverride
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
 */
final class SkillDraftOverrideTest extends TestCase {

	/**
	 * The skill id and the draft content come back as given.
	 *
	 * @return void
	 */
	public function testKeepsTheSkillIdAndTheDraftContent(): void {
		$content  = ['name' => 'Triage', 'description' => 'Sort tickets', 'body' => 'Step one'];
		$override = new SkillDraftOverride('skill-7', $content);

		$this->assertSame('skill-7', $override->skillId);
		$this->assertSame($content, $override->content);
	}

	/**
	 * A property of the draft cannot be rewritten.
	 *
	 * @return void
	 */
	public function testTheValuesCannotBeRewrittenAfterwards(): void {
		$override = new SkillDraftOverride('skill-7', ['body' => 'Step one']);

		$this->expectException(\Error::class);
		$this->expectExceptionMessage('Cannot modify readonly property');
		$override->skillId = 'skill-8';
	}

	/**
	 * Two drafts keep their own content.
	 *
	 * @return void
	 */
	public function testTheContentOfOneDraftDoesNotLeakIntoAnother(): void {
		$first  = new SkillDraftOverride('a', ['body' => 'one']);
		$second = new SkillDraftOverride('b', ['body' => 'two']);

		$this->assertSame(['body' => 'one'], $first->content);
		$this->assertSame(['body' => 'two'], $second->content);
	}
}
