<?php

/**
 * Hermiq PublicChatRefusedException unit tests (a public chat turn the assistant refuses, with its HTTP status).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\PublicChat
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
 * @spec exclude Exception type of the public chat, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\PublicChat;

use OCA\Hermiq\Service\PublicChat\PublicChatRefusedException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for PublicChatRefusedException.
 */
class PublicChatRefusedExceptionTest extends TestCase {

	/**
	 * Without arguments the refusal says the assistant is not available, with status 503 as both status and code.
	 *
	 * @return void
	 */
	public function testTheDefaultIsNotAvailableWith503(): void {
		$refusal = new PublicChatRefusedException();

		$this->assertInstanceOf(expected: RuntimeException::class, actual: $refusal);
		$this->assertSame(expected: PublicChatRefusedException::NOT_AVAILABLE, actual: $refusal->getMessage());
		$this->assertSame(expected: 503, actual: $refusal->getStatus());
		$this->assertSame(expected: 503, actual: $refusal->getCode());
		$this->assertTrue(condition: $refusal->isUnavailable());
	}//end testTheDefaultIsNotAvailableWith503()

	/**
	 * The daily limit is a 429 and still counts as unavailable, so the visitor is told to come back.
	 *
	 * @return void
	 */
	public function testTheDailyLimitIs429AndUnavailable(): void {
		$refusal = new PublicChatRefusedException(message: PublicChatRefusedException::LIMIT_REACHED, status: 429);

		$this->assertSame(expected: PublicChatRefusedException::LIMIT_REACHED, actual: $refusal->getMessage());
		$this->assertSame(expected: 429, actual: $refusal->getStatus());
		$this->assertSame(expected: 429, actual: $refusal->getCode());
		$this->assertTrue(condition: $refusal->isUnavailable());
	}//end testTheDailyLimitIs429AndUnavailable()

	/**
	 * Any other status is a refusal of this question only, not an unavailable assistant.
	 *
	 * @return void
	 */
	public function testOtherStatusesAreNotUnavailable(): void {
		foreach ([400, 403, 404, 422, 500] as $status) {
			$refusal = new PublicChatRefusedException(message: 'This question cannot be answered here.', status: $status);

			$this->assertSame(expected: $status, actual: $refusal->getStatus(), message: (string)$status);
			$this->assertSame(expected: 'This question cannot be answered here.', actual: $refusal->getMessage());
			$this->assertFalse(condition: $refusal->isUnavailable(), message: (string)$status);
		}
	}//end testOtherStatusesAreNotUnavailable()
}//end class
