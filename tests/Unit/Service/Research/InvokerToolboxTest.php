<?php

/**
 * The governed search and fetch answers are decoded for the research run.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Research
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
 * @spec openspec/specs/deep-research/spec.md#requirement-the-research-goes-through-the-agents-governed-tools-and-records-every-source-req-research-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use LLPhant\Chat\FunctionInfo\FunctionInfo;
use OCA\Hermiq\Service\Research\InvokerToolbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Search keeps the results that carry a url, and a refusal or unreadable
 * answer is empty for search and an error envelope for fetch.
 */
#[CoversClass(InvokerToolbox::class)]
final class InvokerToolboxTest extends TestCase {

	/**
	 * A governed function that answers with the given raw value.
	 *
	 * @param mixed $raw The value the function returns.
	 *
	 * @return FunctionInfo
	 */
	private function function(mixed $raw): FunctionInfo {
		$function = $this->createStub(type: FunctionInfo::class);
		$function->method('callWithArguments')->willReturn($raw);

		return $function;
	}//end function()

	/**
	 * Build the toolbox over a search answer and a fetch answer.
	 *
	 * @param mixed $search The raw search answer.
	 * @param mixed $fetch  The raw fetch answer.
	 *
	 * @return InvokerToolbox
	 */
	private function toolbox(mixed $search, mixed $fetch): InvokerToolbox {
		return new InvokerToolbox(search: $this->function(raw: $search), fetch: $this->function(raw: $fetch));
	}//end toolbox()

	/**
	 * Results without a url, and entries that are not objects, are dropped; the rest are trimmed.
	 *
	 * @return void
	 */
	public function testSearchKeepsResultsWithAUrl(): void {
		$raw = json_encode(
			value: [
				'results' => [
					['title' => ' A ', 'url' => ' https://a.example '],
					['title' => 'No url'],
					['title' => 'Blank url', 'url' => '  '],
					'not an object',
					['url' => 'https://b.example'],
				],
			]
		);

		self::assertSame(
			expected: [
				['title' => 'A', 'url' => 'https://a.example'],
				['title' => '', 'url' => 'https://b.example'],
			],
			actual: $this->toolbox(search: $raw, fetch: '{}')->search(query: 'hours')
		);
	}//end testSearchKeepsResultsWithAUrl()

	/**
	 * A refused, errored or unreadable search answer gives no results.
	 *
	 * @return void
	 */
	public function testSearchIsEmptyWhenRefusedOrUnreadable(): void {
		foreach (['{"isError":true}', '{"error":"denied"}', 'not json', null, '{}'] as $raw) {
			self::assertSame(expected: [], actual: $this->toolbox(search: $raw, fetch: '{}')->search(query: 'q'));
		}
	}//end testSearchIsEmptyWhenRefusedOrUnreadable()

	/**
	 * A fetch answer is decoded as is.
	 *
	 * @return void
	 */
	public function testFetchReturnsTheDecodedPage(): void {
		$raw = json_encode(value: ['url' => 'https://a.example', 'text' => 'Hello']);

		self::assertSame(
			expected: ['url' => 'https://a.example', 'text' => 'Hello'],
			actual: $this->toolbox(search: '{}', fetch: $raw)->fetch(url: 'https://a.example')
		);
	}//end testFetchReturnsTheDecodedPage()

	/**
	 * A refused fetch keeps its error, a missing error reads as refused, and unreadable is flagged.
	 *
	 * @return void
	 */
	public function testFetchReturnsAnErrorEnvelopeWhenRefusedOrUnreadable(): void {
		self::assertSame(
			expected: ['error' => 'denied'],
			actual: $this->toolbox(search: '{}', fetch: '{"error":"denied"}')->fetch(url: 'u')
		);
		self::assertSame(
			expected: ['error' => 'refused'],
			actual: $this->toolbox(search: '{}', fetch: '{"isError":true}')->fetch(url: 'u')
		);
		self::assertSame(
			expected: ['error' => ['code' => 'unreadable', 'message' => 'The tool answer could not be read.']],
			actual: $this->toolbox(search: '{}', fetch: 42)->fetch(url: 'u')
		);
	}//end testFetchReturnsAnErrorEnvelopeWhenRefusedOrUnreadable()
}//end class
