<?php

/**
 * Hermiq: builds a ToolSurfaceRun for tests.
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ToolSurfaceRun;

/**
 * Builds the input of ToolLoop::buildFunctionInfos() from named properties.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
 */
final class ToolSurfaceRunBuilder {

	/**
	 * A ToolSurfaceRun carrying the given descriptors and property overrides.
	 *
	 * @param array<int|string, mixed> $functions  The function descriptors.
	 * @param array<string, mixed>     $properties ToolSurfaceRun properties to set, by name.
	 *
	 * @return ToolSurfaceRun
	 */
	public static function make(array $functions, array $properties=[]): ToolSurfaceRun {
		$run            = new ToolSurfaceRun();
		$run->functions = $functions;
		foreach ($properties as $name => $value) {
			$run->$name = $value;
		}

		return $run;
	}//end make()
}//end class
