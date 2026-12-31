<?php

/**
 * Unit tests for SessionLinkScope.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-entity-links/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Chat\SessionLinks;
use OCA\Hermiq\Service\Chat\SessionLinkScope;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The session list scoped to `subsidiebesluit.docx` (file 24753) is headed
 * with the label of the most recently used session linked to it.
 */
#[CoversClass(\OCA\Hermiq\Service\Chat\SessionLinkScope::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionLinks::class)]
final class SessionLinkScopeTest extends TestCase {

	/**
	 * A session linked to the given entities.
	 *
	 * @param array<int, array<string, string>> $links The links.
	 *
	 * @return ObjectEntity
	 */
	private static function session(array $links): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject([SessionLinks::PROPERTY => $links]);

		return $entity;
	}//end session()

	/**
	 * The scope reads trimmed scalar parameters and ignores anything else.
	 *
	 * @return void
	 */
	public function testTheScopeReadsTrimmedScalars(): void {
		$scope = new SessionLinkScope();

		$this->assertSame(['type' => 'file', 'id' => '24753'], $scope->linkScope(['linkedType' => ' file ', 'linkedId' => 24753]));
		$this->assertSame(['type' => '', 'id' => ''], $scope->linkScope(['linkedType' => ['file']]));
	}//end testTheScopeReadsTrimmedScalars()

	/**
	 * The label is the first labelled matching link; none when no session is linked.
	 *
	 * @return void
	 */
	public function testTheLabelComesFromTheFirstLabelledMatchingLink(): void {
		$scope    = ['type' => 'file', 'id' => '24753'];
		$sessions = [
			self::session([['type' => 'object', 'id' => 'x', 'label' => 'Brief']]),
			self::session([['type' => 'file', 'id' => '24753', 'label' => '']]),
			self::session([['type' => 'file', 'id' => '24753', 'label' => 'subsidiebesluit.docx']]),
			self::session([['type' => 'file', 'id' => '24753', 'label' => 'older.docx']]),
		];

		$this->assertSame($scope + ['label' => 'subsidiebesluit.docx'], (new SessionLinkScope())->scopeOf($scope, $sessions));
		$this->assertSame($scope + ['label' => null], (new SessionLinkScope())->scopeOf($scope, []));
	}//end testTheLabelComesFromTheFirstLabelledMatchingLink()
}//end class
