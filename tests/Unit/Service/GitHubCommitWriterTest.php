<?php

/**
 * Hermiq GitHubCommitWriter unit tests (what a GitHub publish commits, and which paths it refuses).
 *
 * Drives the real FederatedPackagePublish and FederatedEngineLocator with a
 * container that serves a recording engine, so the files, message and target
 * that reach OpenRegister's publish engine are asserted directly.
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
 * @spec openspec/specs/agent-template-github-store/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BrokerCredential;
use OCA\Hermiq\Service\FederatedEngineLocator;
use OCA\Hermiq\Service\FederatedPackagePublish;
use OCA\Hermiq\Service\GitHubCommitWriter;
use OCA\Hermiq\Service\GitHubPublishRun;
use OCA\Hermiq\Service\GitHubRepoTarget;
use OCA\Hermiq\Service\PackagePayload;
use OCA\OpenRegister\Service\Config\RepoFilesPublish;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for GitHubCommitWriter.
 */
class GitHubCommitWriterTest extends TestCase {

	/**
	 * Publish requests the recording engine received.
	 *
	 * @var array<int, RepoFilesPublish>
	 */
	private array $requests = [];

	/**
	 * The commit sha the engine answers ('' = no commit).
	 *
	 * @var string
	 */
	private string $commit = 'sha-1';

	/**
	 * The writer, with an engine that records each publish request.
	 *
	 * @param LoggerInterface|null $logger The writer's logger.
	 *
	 * @return GitHubCommitWriter
	 */
	private function writer(?LoggerInterface $logger=null): GitHubCommitWriter {
		$engine    = new class ($this) {
			/**
			 * Build the engine.
			 *
			 * @param GitHubCommitWriterTest $test The test that records.
			 */
			public function __construct(private readonly GitHubCommitWriterTest $test) {
			}//end __construct()

			/**
			 * Record the request.
			 *
			 * @param RepoFilesPublish $request The request.
			 *
			 * @return array<string, string>
			 */
			public function publishFiles(RepoFilesPublish $request): array {
				return ['commit' => $this->test->record(request: $request)];
			}//end publishFiles()
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->willReturn($engine);
		$logger  ??= $this->createMock(LoggerInterface::class);
		$publish   = new FederatedPackagePublish(locator: new FederatedEngineLocator($container, 'hermiq'), logger: $logger);

		return new GitHubCommitWriter(logger: $logger, engine: $publish);
	}//end writer()

	/**
	 * Record one request and answer the configured commit.
	 *
	 * @param RepoFilesPublish $request The request.
	 *
	 * @return string
	 */
	public function record(RepoFilesPublish $request): string {
		$this->requests[] = $request;
		return $this->commit;
	}//end record()

	/**
	 * A publish run.
	 *
	 * @param string $kind The package kind.
	 *
	 * @return GitHubPublishRun
	 */
	private function publishRun(string $kind): GitHubPublishRun {
		$run       = new GitHubPublishRun(
			target: new GitHubRepoTarget(owner: 'conduction', repo: 'agents'),
			credential: new BrokerCredential(credentialId: 'cred-1', actingUserId: 'alice')
		);
		$run->kind = $kind;
		return $run;
	}//end publishRun()

	/**
	 * A skill package is committed as hermiq-skill.md with its safe aux files.
	 *
	 * @return void
	 */
	public function testSkillPackageWithSafeAuxFiles(): void {
		$sha = $this->writer()->commitPackage(
			$this->publishRun('skill'),
			new PackagePayload(
				package: '# skill',
				auxFiles: [
					['name' => 'scripts/run.py', 'content' => 'print(1)'],
					['name' => '../escape.sh', 'content' => 'x'],
					['name' => '/etc/passwd', 'content' => 'x'],
					['name' => 'dir\\file', 'content' => 'x'],
					['name' => 'a//b', 'content' => 'x'],
					['name' => str_repeat('a', 201), 'content' => 'x'],
					['content' => 'nameless'],
					'not-an-array',
				]
			)
		);

		self::assertSame('sha-1', $sha);
		self::assertCount(1, $this->requests);
		self::assertSame(['hermiq-skill.md' => '# skill', 'scripts/run.py' => 'print(1)'], $this->requests[0]->files);
		self::assertSame('chore: publish agent skill from Hermiq', $this->requests[0]->message);
		self::assertSame('conduction/agents', $this->requests[0]->target->repo);
		self::assertSame('cred-1', $this->requests[0]->credentialId);
	}//end testSkillPackageWithSafeAuxFiles()

	/**
	 * Any other kind is committed as an agent template.
	 *
	 * @return void
	 */
	public function testOtherKindsCommitAsAgentTemplate(): void {
		$this->writer()->commitPackage($this->publishRun('something-else'), new PackagePayload(package: '{}', auxFiles: []));

		self::assertSame(['hermiq-agent-template.json' => '{}'], $this->requests[0]->files);
		self::assertSame('chore: publish agent template from Hermiq', $this->requests[0]->message);
	}//end testOtherKindsCommitAsAgentTemplate()

	/**
	 * An engine that does not commit fails the publish loudly.
	 *
	 * @return void
	 */
	public function testNoCommitFailsThePublish(): void {
		$this->commit = '';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('did not commit');
		$this->writer()->commitPackage($this->publishRun('skill'), new PackagePayload(package: '# s', auxFiles: []));
	}//end testNoCommitFailsThePublish()

	/**
	 * A bundle tree keeps safe paths only and logs each skipped one.
	 *
	 * @return void
	 */
	public function testTreeKeepsSafePathsAndLogsTheRest(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::exactly(2))->method('warning')->with('Hermiq bundle publish: skipped unsafe path.');

		$sha = $this->writer($logger)->commitTree($this->publishRun('skill-bundle'), ['skills/a/SKILL.md' => 'a', './x' => 'b', '' => 'c']);

		self::assertSame('sha-1', $sha);
		self::assertSame(['skills/a/SKILL.md' => 'a'], $this->requests[0]->files);
		self::assertSame('chore: publish agent skill bundle from Hermiq', $this->requests[0]->message);
	}//end testTreeKeepsSafePathsAndLogsTheRest()

	/**
	 * A tree with no safe path is refused before the engine is called.
	 *
	 * @return void
	 */
	public function testTreeWithoutSafePathsIsRefused(): void {
		try {
			$this->writer()->commitTree($this->publishRun('skill-bundle'), ['../x' => 'a']);
			self::fail('expected a refusal');
		} catch (RuntimeException $e) {
			self::assertStringContainsString('no publishable entries', $e->getMessage());
		}

		self::assertSame([], $this->requests);
	}//end testTreeWithoutSafePathsIsRefused()
}//end class
