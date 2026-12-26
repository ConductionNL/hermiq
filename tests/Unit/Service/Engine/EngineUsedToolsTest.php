<?php

/**
 * Engine tool-use detection for the context usage meter.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\Engine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(Engine::class)]
class EngineUsedToolsTest extends TestCase {
	/**
	 * Run the private tool-use check.
	 *
	 * @param array<string, mixed> $turn The turn.
	 *
	 * @return bool Whether a tool step is present.
	 */
	private function usedTools(array $turn): bool {
		$method = new ReflectionMethod(Engine::class, 'usedTools');
		return $method->invoke(null, $turn);
	}//end usedTools()

	/**
	 * A tool step in the provenance counts; other steps and a missing trail do not.
	 *
	 * @return void
	 */
	public function testOnlyAToolStepCounts(): void {
		$this->assertTrue($this->usedTools(['provenance' => ['steps' => [['type' => 'retrieval'], ['type' => 'tool']]]]));
		$this->assertFalse($this->usedTools(['provenance' => ['steps' => [['type' => 'retrieval'], 'x']]]));
		$this->assertFalse($this->usedTools([]));
	}//end testOnlyAToolStepCounts()
}//end class
