<?php

/**
 * Hermiq ScopeSchemasTest.
 *
 * ScopeSchemas expands a public-scope entry that names a register without a
 * schema into the register's own schemas, and degrades to none when the
 * register cannot be read.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\PublicChat;

use OCA\Hermiq\Service\PublicChat\ScopeSchemas;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @covers \OCA\Hermiq\Service\PublicChat\ScopeSchemas
 */
final class ScopeSchemasTest extends TestCase {

	public function testAScopeEntryThatNamesASchemaIsLeftAlone(): void {
		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$registers->expects($this->never())->method('find');
		$scope = new ScopeSchemas(registers: $registers, logger: $this->createMock(originalClassName: LoggerInterface::class));

		$this->assertSame([], $scope->schemasOf(['register' => 'pub', 'schema' => 'page']));
	}//end testAScopeEntryThatNamesASchemaIsLeftAlone()

	public function testARegisterWithoutASchemaExpandsToItsSchemas(): void {
		$register = $this->createMock(originalClassName: Register::class);
		$register->method('getSchemas')->willReturn(value: [91, 'faq', 92]);
		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$registers->expects($this->once())->method('find')->willReturn(value: $register);
		$scope = new ScopeSchemas(registers: $registers, logger: $this->createMock(originalClassName: LoggerInterface::class));

		$this->assertSame([91, 'faq', 92], $scope->schemasOf(['register' => 'pub', 'schema' => '']));
	}//end testARegisterWithoutASchemaExpandsToItsSchemas()

	public function testSchemaIdsThatAreNeitherIntegersNorStringsAreDropped(): void {
		$register = $this->createMock(originalClassName: Register::class);
		$register->method('getSchemas')->willReturn(value: [91, null, ['x'], 'faq', 1.5]);
		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$registers->method('find')->willReturn(value: $register);
		$scope = new ScopeSchemas(registers: $registers, logger: $this->createMock(originalClassName: LoggerInterface::class));

		$this->assertSame([91, 'faq'], $scope->schemasOf(['register' => 'pub', 'schema' => '']));
	}//end testSchemaIdsThatAreNeitherIntegersNorStringsAreDropped()

	public function testAnUnreadableRegisterYieldsNoSchemasAndIsLogged(): void {
		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$registers->method('find')->willThrowException(new RuntimeException(message: 'no such register'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$scope = new ScopeSchemas(registers: $registers, logger: $logger);

		$this->assertSame([], $scope->schemasOf(['register' => 'gone', 'schema' => '']));
	}//end testAnUnreadableRegisterYieldsNoSchemasAndIsLogged()
}//end class
