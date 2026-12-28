<?php

/**
 * SandboxAnswers: the refusal a sandbox error body carries.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\CodeSandbox
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CodeSandbox;

use OCA\Hermiq\Service\CodeSandbox\SandboxAnswers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The sandbox answer reader.
 */
#[CoversClass(\OCA\Hermiq\Service\CodeSandbox\SandboxAnswers::class)]
final class SandboxAnswersTest extends TestCase {

	/**
	 * The body's error text is the refusal; any other body gives the fallback.
	 *
	 * @return void
	 */
	public function testTheRefusalIsTheBodysErrorOrTheFallback(): void {
		$this->assertSame('package not allowed', SandboxAnswers::refusalOf(body: '{"error":"package not allowed"}', fallback: 'failed'));
		$this->assertSame('failed', SandboxAnswers::refusalOf(body: '{"error":{"code":1}}', fallback: 'failed'));
		$this->assertSame('failed', SandboxAnswers::refusalOf(body: 'Bad Gateway', fallback: 'failed'));
	}//end testTheRefusalIsTheBodysErrorOrTheFallback()
}//end class
