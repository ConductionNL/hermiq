<?php

/**
 * Hermiq GitHub skill store: the search answer and the quarantined install.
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
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-install-a-discovered-skill-through-the-skill-quarantine-gate
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\GitHubSkillStore;
use OCA\Hermiq\Controller\GitHubSkillTarget;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplateCatalogServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMarketplaceServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the GitHub skill store steps.
 */
#[CoversClass(GitHubSkillStore::class)]
#[UsesClass(GitHubSkillTarget::class)]
class GitHubSkillStoreTest extends TestCase {

	/**
	 * The catalog double.
	 *
	 * @var GitHubTemplateCatalogServiceInterface&MockObject
	 */
	private GitHubTemplateCatalogServiceInterface $catalog;

	/**
	 * The marketplace double.
	 *
	 * @var SkillMarketplaceServiceInterface&MockObject
	 */
	private SkillMarketplaceServiceInterface $marketplace;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->catalog     = $this->createMock(type: GitHubTemplateCatalogServiceInterface::class);
		$this->marketplace = $this->createMock(type: SkillMarketplaceServiceInterface::class);
	}//end setUp()

	/**
	 * Build the store under test.
	 *
	 * @return GitHubSkillStore
	 */
	private function store(): GitHubSkillStore {
		return new GitHubSkillStore(catalog: $this->catalog, marketplace: $this->marketplace);
	}//end store()

	/**
	 * The unreachable result is an empty, unbrokered, non-rate-limited answer.
	 *
	 * @return void
	 */
	public function testTheUnreachableResultCarriesNoCards(): void {
		$this->assertSame(
			expected: [
				'outcome'     => GitHubTemplateCatalogServiceInterface::OUTCOME_UNREACHABLE,
				'cards'       => [],
				'brokerUsed'  => false,
				'rateLimited' => false,
			],
			actual: GitHubSkillStore::UNREACHABLE
		);
	}//end testTheUnreachableResultCarriesNoCards()

	/**
	 * The search answer passes the result through and adds whether a broker credential exists.
	 *
	 * @return void
	 */
	public function testTheSearchAnswerAddsTheBrokerAvailability(): void {
		$this->catalog->method('isBrokerAvailable')->willReturn(true);
		$result = ['outcome' => 'ok', 'cards' => [['name' => 'skill-a']], 'brokerUsed' => true, 'rateLimited' => false];

		$this->assertSame(
			expected: [
				'outcome'                   => 'ok',
				'cards'                     => [['name' => 'skill-a']],
				'brokerCredentialAvailable' => true,
				'brokerUsed'                => true,
				'rateLimited'               => false,
			],
			actual: $this->store()->searchAnswer(result: $result)
		);
	}//end testTheSearchAnswerAddsTheBrokerAvailability()

	/**
	 * The unreachable result answers with no broker credential when the catalog has none.
	 *
	 * @return void
	 */
	public function testAnUnreachableSearchAnswersWithoutABrokerCredential(): void {
		$this->catalog->method('isBrokerAvailable')->willReturn(false);

		$answer = $this->store()->searchAnswer(result: GitHubSkillStore::UNREACHABLE);

		$this->assertFalse(condition: $answer['brokerCredentialAvailable']);
		$this->assertSame(expected: [], actual: $answer['cards']);
		$this->assertSame(expected: GitHubTemplateCatalogServiceInterface::OUTCOME_UNREACHABLE, actual: $answer['outcome']);
	}//end testAnUnreachableSearchAnswersWithoutABrokerCredential()

	/**
	 * A package that cannot be fetched installs nothing.
	 *
	 * @return void
	 */
	public function testAMissingPackageInstallsNothing(): void {
		$this->catalog->method('fetchPackageFile')->willReturn(null);
		$this->catalog->expects($this->never())->method('fetchAuxFiles');
		$this->marketplace->expects($this->never())->method('installFromSource');

		$target = new GitHubSkillTarget(owner: 'acme', repo: 'skills', ref: null, actingUserId: 'alice', credentialId: null);

		$this->assertNull(actual: $this->store()->install(target: $target));
	}//end testAMissingPackageInstallsNothing()

	/**
	 * A fetched package and its auxiliary files install as the acting user from the hub source.
	 *
	 * @return void
	 */
	public function testAFetchedPackageInstallsWithItsAuxiliaryFiles(): void {
		$target = new GitHubSkillTarget(owner: 'acme', repo: 'skills', ref: 'main', actingUserId: 'alice', credentialId: 'cred-1');
		$aux    = [['name' => 'learnings.md', 'content' => 'notes']];
		$entity = new ObjectEntity();

		$this->catalog->expects($this->once())
			->method('fetchPackageFile')
			->with(GitHubTemplateCatalogServiceInterface::KIND_SKILL, 'acme', 'skills', 'main', 'alice', 'cred-1')
			->willReturn('{"name":"skill-a"}');
		$this->catalog->expects($this->once())
			->method('fetchAuxFiles')
			->with(GitHubTemplateCatalogServiceInterface::KIND_SKILL, 'acme', 'skills', 'main', 'alice', 'cred-1')
			->willReturn($aux);
		$this->marketplace->expects($this->once())
			->method('installFromSource')
			->with('{"name":"skill-a"}', 'hub', 'alice', $aux)
			->willReturn($entity);

		$this->assertSame(expected: $entity, actual: $this->store()->install(target: $target));
	}//end testAFetchedPackageInstallsWithItsAuxiliaryFiles()
}//end class
