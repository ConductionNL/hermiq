<?php

/**
 * Unit tests for BotFailure.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Talk
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec exclude Value object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use Error;
use OCA\Hermiq\Service\Talk\BotFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BotFailure::class)]
class BotFailureTest extends TestCase {

	/**
	 * A failure keeps its message and starts with no context.
	 *
	 * @return void
	 */
	public function testAFailureStartsWithoutContext(): void {
		$failure = new BotFailure(message: 'The bot could not reply.');

		self::assertSame(expected: 'The bot could not reply.', actual: $failure->message);
		self::assertSame(expected: [], actual: $failure->context);
	}//end testAFailureStartsWithoutContext()

	/**
	 * Context can be attached after construction.
	 *
	 * @return void
	 */
	public function testContextCanBeAttached(): void {
		$failure = new BotFailure(message: 'x');
		$failure->context = ['token' => 't1'];

		self::assertSame(expected: ['token' => 't1'], actual: $failure->context);
	}//end testContextCanBeAttached()

	/**
	 * The message cannot be changed once set.
	 *
	 * @return void
	 */
	public function testTheMessageIsReadOnly(): void {
		$failure = new BotFailure(message: 'x');

		$this->expectException(exception: Error::class);
		$failure->message = 'y';
	}//end testTheMessageIsReadOnly()
}//end class
