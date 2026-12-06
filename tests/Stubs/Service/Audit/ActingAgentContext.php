<?php

/**
 * Test stub of OpenRegister's ActingAgentContext (openregister#13523): the same
 * request-scoped frame, so hermiq's unit tests can see which agent a tool call
 * ran under without OpenRegister installed.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Audit;

use InvalidArgumentException;

final class ActingAgentContext {

	/** @var list<string> */
	private static array $stack = [];

	public function run(string $agentId, callable $operation): mixed {
		$agentId = trim($agentId);
		if ($agentId === '') {
			throw new InvalidArgumentException('An acting-agent frame needs an agent id.');
		}

		self::$stack[] = $agentId;
		try {
			return $operation();
		} finally {
			array_pop(self::$stack);
		}
	}

	public function current(): ?string {
		return self::active();
	}

	public static function active(): ?string {
		return self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
	}
}
