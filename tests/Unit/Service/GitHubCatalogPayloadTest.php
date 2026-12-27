<?php

/**
 * Unit tests for GitHubCatalogPayload's hit coordinates (hermiq-github-store).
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
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-provide-a-server-backed-search-for-hermiq-agent-template-repos
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\GitHubCatalogPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\GitHubCatalogPayload::class)]
final class GitHubCatalogPayloadTest extends TestCase {

	public function testCoordinatesFallBackToTheFullName(): void {
		$this->assertSame(
			['owner' => 'ConductionNL', 'repo' => 'briefing'],
			(new GitHubCatalogPayload())->hitCoordinates(['full_name' => 'ConductionNL/briefing'])
		);
	}

	public function testAHitWithoutARepositoryNameHasNoCoordinates(): void {
		$this->assertNull((new GitHubCatalogPayload())->hitCoordinates(['owner' => ['login' => 'ConductionNL'], 'full_name' => 'ConductionNL']));
		$this->assertNull((new GitHubCatalogPayload())->hitCoordinates([]));
	}
}
