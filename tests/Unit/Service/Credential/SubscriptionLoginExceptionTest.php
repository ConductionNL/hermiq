<?php

/**
 * SubscriptionLoginException unit tests
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Credential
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

namespace OCA\Hermiq\Tests\Unit\Service\Credential;

use OCA\Hermiq\Service\Credential\SubscriptionLoginException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A refused subscription sign-in carries a message for the person and an HTTP status as its code.
 *
 * @covers \OCA\Hermiq\Service\Credential\SubscriptionLoginException
 */
class SubscriptionLoginExceptionTest extends TestCase {

	/**
	 * The message and the status code given are the ones the caller reads back.
	 *
	 * @return void
	 */
	public function testItKeepsItsMessageAndItsStatusCode(): void {
		$exception = new SubscriptionLoginException('This subscription cannot be signed in to.', 400);

		$this->assertSame('This subscription cannot be signed in to.', $exception->getMessage());
		$this->assertSame(400, $exception->getCode());
	}//end testItKeepsItsMessageAndItsStatusCode()

	/**
	 * It is a runtime exception and keeps the error that caused it, so a catch of either one sees it.
	 *
	 * @return void
	 */
	public function testItIsARuntimeExceptionThatKeepsItsCause(): void {
		$cause     = new RuntimeException('runner down');
		$exception = new SubscriptionLoginException('The sign-in could not be started. Try again.', 502, $cause);

		$this->assertInstanceOf(RuntimeException::class, $exception);
		$this->assertSame($cause, $exception->getPrevious());
	}//end testItIsARuntimeExceptionThatKeepsItsCause()
}//end class
