<?php

/**
 * A model that calls a function the turn did not offer it.
 *
 * LLPhant looks a called function up among the tools it was given and throws a
 * plain Exception ("OpenAI tried to call X which doesn't exist") when the name is
 * not one of them. A small model does that readily: asked to do something its
 * agent holds no grant for, it calls the tool by its registry id anyway. Without
 * this the whole turn ended in HTTP 500. Hermiq recognises the failure, records
 * the call as a refused tool step, tells the model once that the tool is not
 * available, and otherwise answers that it cannot do it here.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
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
 * @spec openspec/specs/agent-tool-governance/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use Throwable;

/**
 * Recognises LLPhant's unknown-function failure and words the refusal.
 *
 * @spec openspec/specs/agent-tool-governance/spec.md
 */
final class UnofferedToolCall {

	/**
	 * LLPhant's message, the same in every chat client ("OpenAI tried to call", "AI tried to call").
	 */
	private const PATTERN = "/tried to call (.+?) which doesn't exist/s";

	/**
	 * The note the model gets once, before it answers again.
	 */
	public const NOTE = 'The tool "%s" is not available to you in this conversation. Do not call it again. '
		. 'Answer the user without it, and tell them plainly when their request needs it.';

	/**
	 * The answer when the model calls an unoffered tool a second time.
	 */
	public const ANSWER = 'I cannot do that here: the tool "%s" is not available to me in this conversation.';

	/**
	 * The function name an unknown-function failure names, or null for any other failure.
	 *
	 * The name comes from the model, so it is cut to the characters a tool id
	 * uses before it reaches a trace step or a log line.
	 *
	 * @param Throwable $failure The failure, or one it wraps.
	 *
	 * @return string|null The called name, or null.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md
	 */
	public static function nameIn(Throwable $failure): ?string {
		for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
			if (preg_match(self::PATTERN, $cause->getMessage(), $match) !== 1) {
				continue;
			}

			$name = substr((string)preg_replace('/[^A-Za-z0-9._:\/-]/', '', $match[1]), 0, 128);
			if ($name === '') {
				return 'unknown';
			}

			return $name;
		}

		return null;
	}//end nameIn()
}//end class
