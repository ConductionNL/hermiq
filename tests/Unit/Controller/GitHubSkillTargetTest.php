<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\GitHubSkillTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A skill repository target refuses bad coordinates before any GitHub call and names the fetch arguments.
 *
 * @covers \OCA\Hermiq\Controller\GitHubSkillTarget
 */
final class GitHubSkillTargetTest extends TestCase {
	public function testValidCoordinatesAreNotRefused(): void {
		$target = new GitHubSkillTarget('acme', 'skills.v2', 'release/1.0', 'alice', null);

		$this->assertNull($target->refusal());
	}

	/**
	 * @return array<string, array{mixed, string|null}>
	 */
	public static function refs(): array {
		return [
			'a normal ref is kept' => ['main', 'main'],
			'an empty ref is the default branch' => ['', null],
			'a null ref is the default branch' => [null, null],
			'a non-string ref is the default branch' => [42, null],
			'an array ref is the default branch' => [['main'], null],
		];
	}

	#[DataProvider('refs')]
	public function testTheRefIsKeptOnlyWhenItIsANonEmptyString(mixed $given, ?string $expected): void {
		$this->assertSame($expected, (new GitHubSkillTarget('acme', 'skills', $given, 'alice', null))->ref);
	}

	/**
	 * @return array<string, array{string, string, mixed, string}>
	 */
	public static function refusals(): array {
		return [
			'owner with a slash' => ['ac/me', 'skills', null, 'invalid_repo'],
			'empty owner' => ['', 'skills', null, 'invalid_repo'],
			'repo with a space' => ['acme', 'my skills', null, 'invalid_repo'],
			'repo too long' => ['acme', str_repeat('a', 101), null, 'invalid_repo'],
			'ref with a space' => ['acme', 'skills', 'my branch', 'invalid_ref'],
			'ref with a query string' => ['acme', 'skills', 'main?x=1', 'invalid_ref'],
			'ref too long' => ['acme', 'skills', str_repeat('a', 256), 'invalid_ref'],
		];
	}

	#[DataProvider('refusals')]
	public function testBadCoordinatesAreRefusedWithTheirReason(string $owner, string $repo, mixed $ref, string $reason): void {
		$this->assertSame($reason, (new GitHubSkillTarget($owner, $repo, $ref, 'alice', null))->refusal());
	}

	public function testABadRepoIsReportedBeforeABadRef(): void {
		$this->assertSame('invalid_repo', (new GitHubSkillTarget('ac me', 'skills', 'my branch', 'alice', null))->refusal());
	}

	public function testTheFetchArgumentsNameTheSkillKindAndTheCaller(): void {
		$target = new GitHubSkillTarget('acme', 'skills', 'main', 'alice', 'cred-1');

		$this->assertSame(
			[
				'kind' => 'skill',
				'owner' => 'acme',
				'repo' => 'skills',
				'ref' => 'main',
				'actingUserId' => 'alice',
				'credentialId' => 'cred-1',
			],
			$target->fetchArguments()
		);
	}

	public function testWithoutARefOrCredentialTheFetchArgumentsCarryNull(): void {
		$arguments = (new GitHubSkillTarget('acme', 'skills', '', 'alice', null))->fetchArguments();

		$this->assertNull($arguments['ref']);
		$this->assertNull($arguments['credentialId']);
	}
}
