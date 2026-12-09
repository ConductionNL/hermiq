<?php

/**
 * Unit tests for VectorSearch's degraded answers (vector facade edge cases).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\VectorSearch;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @covers \OCA\Hermiq\Service\Engine\VectorSearch
 * @uses   \OCA\Hermiq\Service\Engine\VectorFacadeLocator
 */
final class VectorSearchTest extends TestCase {

	/**
	 * A VectorSearch over the given facade object.
	 *
	 * @param object $facade The facade the container answers.
	 *
	 * @return VectorSearch
	 */
	private function search(object $facade): VectorSearch {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($facade);

		return new VectorSearch($container, $this->createMock(LoggerInterface::class), get_class($facade));
	}

	/**
	 * An embedding answer with the wrong number of vectors is no answer.
	 *
	 * @return void
	 */
	public function testEmbeddingWithAMismatchedVectorCountIsNull(): void {
		$facade = new class {
			public function isAvailable(): bool {
				return true;
			}

			public function embedTexts(array $texts): array {
				return [[0.1, 0.2]];
			}
		};

		$this->assertNull($this->search($facade)->embedTexts(['a', 'b']));
		$this->assertSame([[0.1, 0.2]], $this->search($facade)->embedTexts(['a']));
	}

	/**
	 * A model id that throws or is empty reads as "default".
	 *
	 * @return void
	 */
	public function testModelIdFallsBackToDefault(): void {
		$throwing = new class {
			public function embeddingModelId(): string {
				throw new RuntimeException('no backend');
			}
		};
		$empty = new class {
			public function embeddingModelId(): string {
				return '';
			}
		};
		$named = new class {
			public function embeddingModelId(): string {
				return 'nomic-embed';
			}
		};

		$this->assertSame('default', $this->search($throwing)->modelId());
		$this->assertSame('default', $this->search($empty)->modelId());
		$this->assertSame('nomic-embed', $this->search($named)->modelId());
	}

	/**
	 * A facade without the search method gets no file ids and degrades to keyword search.
	 *
	 * @return void
	 */
	public function testAFacadeWithoutTheSearchMethodDegrades(): void {
		$facade = new class {
			/**
			 * The arguments of the last call.
			 *
			 * @var array<string, mixed>
			 */
			public array $calls = [];

			public function isAvailable(): bool {
				return true;
			}

			public function __call(string $name, array $arguments): array {
				$this->calls[$name] = $arguments;
				return [['id' => 1], 'noise'];
			}
		};

		$rows = $this->search($facade)->search('semantic', 'tax', 5, ['views' => ['v'], 'fileIds' => [7]]);

		$this->assertSame([['id' => 1]], $rows);
		$this->assertArrayNotHasKey('fileIds', $facade->calls['searchSemantic']);
		$this->assertSame(['query' => 'tax', 'limit' => 5, 'views' => ['v']], $facade->calls['searchSemantic']);
	}
}
