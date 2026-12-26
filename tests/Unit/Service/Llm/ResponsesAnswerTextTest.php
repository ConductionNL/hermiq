<?php

/**
 * Unit tests for ResponsesAnswerText.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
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

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\ResponsesAnswerText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The text of a Responses API answer.
 */
#[CoversClass(ResponsesAnswerText::class)]
class ResponsesAnswerTextTest extends TestCase {

	/**
	 * Only output_text parts of message items are joined; other items and parts are skipped.
	 *
	 * @return void
	 */
	public function testJoinsOutputTextOfMessageItemsOnly(): void {
		$output = [
			['type' => 'reasoning', 'content' => [['type' => 'output_text', 'text' => 'hidden']]],
			['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello '], ['type' => 'refusal', 'text' => 'no'], ['type' => 'output_text', 'text' => 'world']]],
			'not-an-item',
			['type' => 'message'],
		];

		$this->assertSame('Hello world', (new ResponsesAnswerText())->joined(output: $output));
		$this->assertSame('', (new ResponsesAnswerText())->joined(output: []));
	}//end testJoinsOutputTextOfMessageItemsOnly()
}//end class
