<?php

/**
 * Unit tests for FederatedCatalogRead and FederatedEngineLocator: a truncated engine
 * answer, the skill envelope fallback, a failing engine, and an engine the container
 * cannot give or that lacks the method.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\CatalogFetch;
use OCA\Hermiq\Service\FederatedCatalogRead;
use OCA\Hermiq\Service\FederatedEngineLocator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Tests for FederatedCatalogRead and FederatedEngineLocator.
 */
#[CoversClass(\OCA\Hermiq\Service\FederatedCatalogRead::class)]
#[CoversClass(\OCA\Hermiq\Service\FederatedEngineLocator::class)]
#[UsesClass(\OCA\Hermiq\Service\CatalogFetch::class)]
#[UsesClass(\OCA\Hermiq\Service\EnginePackageEnvelope::class)]
class FederatedCatalogReadTest extends TestCase {

	/**
	 * A locator over a container that gives the given engine (or throws it).
	 *
	 * @param mixed $engine The engine, or a Throwable to throw from get().
	 *
	 * @return FederatedEngineLocator
	 */
	private function locator(mixed $engine): FederatedEngineLocator {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->willReturnCallback(
			static function () use ($engine): mixed {
				if ($engine instanceof \Throwable) {
					throw $engine;
				}

				return $engine;
			}
		);
		return new FederatedEngineLocator($container, 'hermiq');
	}//end locator()

	/**
	 * An engine whose fetchPackage() answers with the given answer, or throws it.
	 *
	 * @param mixed $answer The answer, or a Throwable.
	 *
	 * @return object
	 */
	private static function engine(mixed $answer): object {
		return new class($answer) {
			public function __construct(private mixed $answer) {
			}

			public function fetchPackage(string $repo, ?string $ref, array $paths, ?string $credentialId, object $identity): array {
				if ($this->answer instanceof \Throwable) {
					throw $this->answer;
				}

				return $this->answer;
			}
		};
	}//end engine()

	/**
	 * A fetch with room for many files.
	 *
	 * @return CatalogFetch
	 */
	private static function fetch(): CatalogFetch {
		$fetch = new CatalogFetch(owner: 'conduction', repo: 'catalog');
		$fetch->maxFiles = 100;
		$fetch->maxBytes = 100000;
		return $fetch;
	}//end fetch()

	/**
	 * A truncated engine answer marks the fetch truncated, keeping what was read.
	 *
	 * @return void
	 */
	public function testATruncatedAnswerMarksTheFetchTruncated(): void {
		$read = new FederatedCatalogRead($this->locator(self::engine(['files' => ['a.json' => '{}'], 'truncated' => true])), new NullLogger());
		$fetch = self::fetch();

		$this->assertTrue($read->collect($fetch, static fn (string $path): bool => true));
		$this->assertTrue($fetch->truncated);
		$this->assertSame(['a.json' => '{}'], $fetch->files);
	}//end testATruncatedAnswerMarksTheFetchTruncated()

	/**
	 * A skill without its own package file is read from the skill envelope.
	 *
	 * @return void
	 */
	public function testASkillFallsBackToTheEnvelope(): void {
		$envelope = (string)json_encode(['type' => 'hermiq.skill', 'skills' => [['package' => 'SKILL-PACKAGE']]]);
		$read = new FederatedCatalogRead($this->locator(self::engine(['files' => ['hermiq-skill.json' => $envelope]])), new NullLogger());

		$this->assertSame('SKILL-PACKAGE', $read->packageFile(self::fetch(), 'skill', 'skills/x/package.json'));
	}//end testASkillFallsBackToTheEnvelope()

	/**
	 * A failing engine is logged and reads nothing.
	 *
	 * @return void
	 */
	public function testAFailingEngineReadsNothing(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with('[FederatedCatalogRead] engine read failed, the store read nothing: rate limited', $this->anything());
		$read = new FederatedCatalogRead($this->locator(self::engine(new RuntimeException('rate limited'))), $logger);

		$this->assertFalse($read->collect(self::fetch(), static fn (string $path): bool => true));
	}//end testAFailingEngineReadsNothing()

	/**
	 * An engine the container cannot give, or one without the method, is no engine.
	 *
	 * @return void
	 */
	public function testAnUnavailableOrOlderEngineIsNone(): void {
		$this->assertNull($this->locator(new RuntimeException('not registered'))->engineWith('fetchPackage'));
		$this->assertNull($this->locator(new \stdClass())->engineWith('fetchPackage'));
		$this->assertNotNull($this->locator(self::engine([]))->engineWith('fetchPackage'));
	}//end testAnUnavailableOrOlderEngineIsNone()
}//end class
