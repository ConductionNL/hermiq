<?php

/**
 * TurnGuard admits tool calls up to its limit.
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
 *
 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\TurnGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The per-turn tool-call limit.
 */
#[CoversClass(\OCA\Hermiq\Service\Engine\TurnGuard::class)]
final class TurnGuardTest extends TestCase {

	/**
	 * A limit of two admits two calls and refuses the third.
	 */
	public function testTheCallAtTheLimitIsRefused(): void {
		$guard = new TurnGuard(maxToolCalls: 2);

		$this->assertNull($guard->admit());
		$this->assertNull($guard->admit());
		$this->assertSame(TurnGuard::LIMIT_REACHED, $guard->admit());
	}//end testTheCallAtTheLimitIsRefused()

	/**
	 * Without a limit every call is admitted.
	 */
	public function testNoLimitAdmitsEveryCall(): void {
		$guard = new TurnGuard();

		for ($call = 0; $call < 5; $call++) {
			$this->assertNull($guard->admit());
		}
	}//end testNoLimitAdmitsEveryCall()
}//end class
