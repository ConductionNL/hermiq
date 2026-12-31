<?php

/**
 * Hermiq PublicAnswerTest.
 *
 * A public answer is handed to the widget as exactly its five fields, available unless said otherwise.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\PublicChat;

use OCA\Hermiq\Service\PublicChat\PublicAnswer;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\PublicChat\PublicAnswer
 */
final class PublicAnswerTest extends TestCase {

	public function testItIsAvailableUnlessSaidOtherwise(): void {
		$answer = new PublicAnswer('Hello', [], 'token-1', 'AI answer');

		$this->assertTrue($answer->available);
	}//end testItIsAvailableUnlessSaidOtherwise()

	public function testItExposesExactlyTheFiveFieldsOfTheWidget(): void {
		$sources = [['title' => 'FAQ', 'url' => 'https://example.org/faq']];
		$answer  = new PublicAnswer('Hello', $sources, 'token-1', 'AI answer', false);

		$this->assertSame(
			[
				'answer'            => 'Hello',
				'sources'           => $sources,
				'conversationToken' => 'token-1',
				'disclosure'        => 'AI answer',
				'available'         => false,
			],
			$answer->toArray()
		);
	}//end testItExposesExactlyTheFiveFieldsOfTheWidget()
}//end class
