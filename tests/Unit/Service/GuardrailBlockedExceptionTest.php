<?php

/**
 * A refused agent turn says why it was refused.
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
 * @spec openspec/specs/agent-guardrails/spec.md#requirement-input-is-filtered-before-every-llm-turn
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\GuardrailBlockedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The exception carries the filter's reason code, names it in the message and
 * uses status 422.
 */
#[CoversClass(GuardrailBlockedException::class)]
final class GuardrailBlockedExceptionTest extends TestCase {

	/**
	 * The reason is kept and named in the message.
	 *
	 * @return void
	 */
	public function testTheReasonIsKeptAndNamedInTheMessage(): void {
		$exception = new GuardrailBlockedException(reason: 'prompt_injection');

		self::assertSame(expected: 'prompt_injection', actual: $exception->getReason());
		self::assertSame(expected: 'Message blocked by guardrail policy (prompt_injection)', actual: $exception->getMessage());
	}//end testTheReasonIsKeptAndNamedInTheMessage()

	/**
	 * The refusal is an unprocessable-input status.
	 *
	 * @return void
	 */
	public function testTheStatusIs422(): void {
		self::assertSame(expected: 422, actual: (new GuardrailBlockedException(reason: 'sensitive_content'))->getCode());
	}//end testTheStatusIs422()
}//end class
