<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Middleware;

use OCA\Hermiq\Middleware\ApiContractMiddleware;
use OCA\Hermiq\Middleware\ApiVersionMiddleware;
use OCA\Hermiq\Middleware\MiddlewareRegistrar;
use OCA\Hermiq\Middleware\ParameterRangeMiddleware;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The middleware order is part of the contract: the API contract first, the version
 * header and the limit range check last.
 */
#[CoversClass(\OCA\Hermiq\Middleware\MiddlewareRegistrar::class)]
class MiddlewareRegistrarTest extends TestCase {

	/**
	 * Record the middleware a call registers, in order.
	 *
	 * @param string $method registerFirst or registerLast.
	 *
	 * @return array<int, string>
	 */
	private function registered(string $method): array {
		$seen    = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerMiddleware')->willReturnCallback(
			static function (string $class) use (&$seen): void {
				$seen[] = $class;
			}
		);

		(new MiddlewareRegistrar())->{$method}($context);

		return $seen;
	}//end registered()

	public function testRegisterFirstRegistersOnlyTheApiContract(): void {
		$this->assertSame([ApiContractMiddleware::class], $this->registered('registerFirst'));
	}//end testRegisterFirstRegistersOnlyTheApiContract()

	public function testRegisterLastRegistersTheVersionHeaderThenTheLimitRangeCheck(): void {
		$this->assertSame(
			[ApiVersionMiddleware::class, ParameterRangeMiddleware::class],
			$this->registered('registerLast')
		);
	}//end testRegisterLastRegistersTheVersionHeaderThenTheLimitRangeCheck()
}//end class
