<?php

/**
 * Hermiq: builds a ResponseTurnRun for tests.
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ResponseTurnRun;

/**
 * Builds the input of ResponseGenerationHandler::generateResponse() from named properties.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 */
final class ResponseTurnRunBuilder {

	/**
	 * A turn for a message and its context, with property overrides.
	 *
	 * @param string               $userMessage The user's message text.
	 * @param array<string, mixed> $context     RAG context with 'text' and 'sources' keys.
	 * @param array<string, mixed> $properties  ResponseTurnRun properties to set, by name.
	 *
	 * @return ResponseTurnRun
	 */
	public static function make(string $userMessage, array $context, array $properties=[]): ResponseTurnRun {
		$run = new ResponseTurnRun(userMessage: $userMessage, context: $context);
		foreach ($properties as $name => $value) {
			$run->$name = $value;
		}

		return $run;
	}//end make()
}//end class
