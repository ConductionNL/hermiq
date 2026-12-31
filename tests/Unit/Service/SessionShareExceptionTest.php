<?php

/**
 * Unit tests for SessionShareException.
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
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\SessionShareException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A share refusal is a runtime exception that carries the HTTP status as its code.
 *
 * @covers \OCA\Hermiq\Service\SessionShareException
 *
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */
final class SessionShareExceptionTest extends TestCase {

	/**
	 * The message and the status code survive.
	 *
	 * @return void
	 */
	public function testCarriesMessageAndStatusAsCode(): void {
		$exception = new SessionShareException('Not your session', 403);

		$this->assertInstanceOf(RuntimeException::class, $exception);
		$this->assertSame('Not your session', $exception->getMessage());
		$this->assertSame(403, $exception->getCode());
	}//end testCarriesMessageAndStatusAsCode()

	/**
	 * The previous exception is kept for the log.
	 *
	 * @return void
	 */
	public function testKeepsPreviousException(): void {
		$cause     = new RuntimeException('inner');
		$exception = new SessionShareException('outer', 404, $cause);

		$this->assertSame($cause, $exception->getPrevious());
	}//end testKeepsPreviousException()
}//end class
