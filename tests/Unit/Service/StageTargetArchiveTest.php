<?php

/**
 * StageTargetArchive: a stage's target is added as an archive, or the stage is refused.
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
 * @spec openspec/changes/exapp-stage-workload/specs/exapp-stage-workload/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\StageOptions;
use OCA\Hermiq\Service\StageRequest;
use OCA\Hermiq\Service\StageTargetArchive;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The archive path of a stage's target.
 */
#[CoversClass(\OCA\Hermiq\Service\StageTargetArchive::class)]
#[CoversClass(\OCA\Hermiq\Service\StageRequest::class)]
#[CoversClass(\OCA\Hermiq\Service\StageOptions::class)]
final class StageTargetArchiveTest extends TestCase {

	/**
	 * The archive helper for a stage.
	 *
	 * @param StageOptions $options The options.
	 * @param string       $ref     The ref.
	 *
	 * @return StageTargetArchive
	 */
	private function archive(StageOptions $options, string $ref = 'main'): StageTargetArchive {
		return new StageTargetArchive(request: new StageRequest(repo: 'https://github.com/o/n', ref: $ref, command: ['ls'], uid: 'alice', options: $options));
	}//end archive()

	/**
	 * A cloned target leaves the payload untouched and fetches nothing.
	 *
	 * @return void
	 */
	public function testAClonedTargetIsLeftAlone(): void {
		$fetched = false;
		$params = $this->archive(options: new StageOptions())->addTo(
			params: ['a' => 1],
			fetch: static function () use (&$fetched): ?string {
				$fetched = true;
				return 'x';
			}
		);

		$this->assertSame(['a' => 1], $params);
		$this->assertFalse($fetched);
	}//end testAClonedTargetIsLeftAlone()

	/**
	 * An archived target is fetched at the stage's ref, or HEAD, and added as targetTarball.
	 *
	 * @return void
	 */
	public function testAnArchivedTargetIsFetchedAtItsRef(): void {
		$options = new StageOptions(credentialId: 'cred', targetSource: StageOptions::TARGET_ARCHIVE);
		$refs = [];
		$fetch = static function (string $ref) use (&$refs): ?string {
			$refs[] = $ref;
			return 'dGFy';
		};

		$this->assertSame(['a' => 1, 'targetTarball' => 'dGFy'], $this->archive(options: $options, ref: 'v1')->addTo(params: ['a' => 1], fetch: $fetch));
		$this->archive(options: $options, ref: '')->addTo(params: [], fetch: $fetch);
		$this->assertSame(['v1', 'HEAD'], $refs);
	}//end testAnArchivedTargetIsFetchedAtItsRef()

	/**
	 * A failed fetch refuses the stage.
	 *
	 * @return void
	 */
	public function testAFailedFetchRefuses(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('could not be fetched');
		$this->archive(options: new StageOptions(credentialId: 'cred', targetSource: StageOptions::TARGET_ARCHIVE))
			->addTo(params: [], fetch: static fn (string $ref): ?string => null);
	}//end testAFailedFetchRefuses()

	/**
	 * A pushing stage cannot take the archive path.
	 *
	 * @return void
	 */
	public function testAPushingStageIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('cannot push');
		$this->archive(options: new StageOptions(credentialId: 'cred', push: ['branch' => 'x'], targetSource: StageOptions::TARGET_ARCHIVE))
			->addTo(params: [], fetch: static fn (string $ref): ?string => 'x');
	}//end testAPushingStageIsRefused()

	/**
	 * A stage without a broker credential cannot take the archive path.
	 *
	 * @return void
	 */
	public function testAStageWithoutACredentialIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('needs a broker credential');
		$this->archive(options: new StageOptions(targetSource: StageOptions::TARGET_ARCHIVE))
			->addTo(params: [], fetch: static fn (string $ref): ?string => 'x');
	}//end testAStageWithoutACredentialIsRefused()
}//end class
