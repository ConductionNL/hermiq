<?php

/**
 * Unit tests for OtlpPayloadBuilder.
 *
 * Each case builds a body from trace records and reads the OTLP JSON shape back:
 * resource attributes, span identity and parenting, typed attribute values and status codes.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\TraceExport
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\TraceExport;

use OCA\Hermiq\Service\TraceExport\OtlpPayloadBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\TraceExport\OtlpPayloadBuilder
 */
#[CoversClass(OtlpPayloadBuilder::class)]
class OtlpPayloadBuilderTest extends TestCase {

	/**
	 * The spans of a built body.
	 *
	 * @param array<string, mixed> $body The body.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function spans(array $body): array {
		return $body['resourceSpans'][0]['scopeSpans'][0]['spans'];

	}//end spans()

	/**
	 * The resource carries service.name and drops empty extra attributes.
	 *
	 * @return void
	 */
	public function testResourceAttributesKeepNonEmptyValuesOnly(): void {
		$body = (new OtlpPayloadBuilder())->build([], ['instance' => 'nc1', 'organisation' => '']);

		$attributes = $body['resourceSpans'][0]['resource']['attributes'];
		$this->assertSame(
			[
				['key' => 'service.name', 'value' => ['stringValue' => 'hermiq']],
				['key' => 'instance', 'value' => ['stringValue' => 'nc1']],
			],
			$attributes
		);
		$this->assertSame(['name' => 'hermiq'], $body['resourceSpans'][0]['scopeSpans'][0]['scope']);
		$this->assertSame([], $this->spans($body));

	}//end testResourceAttributesKeepNonEmptyValuesOnly()

	/**
	 * A root has no parent; each child points at the root and shares the trace id.
	 *
	 * @return void
	 */
	public function testChildrenAreParentedToTheRoot(): void {
		$trace = [
			'traceId' => 'abc',
			'root' => ['name' => 'run', 'start' => 10, 'end' => 20],
			'children' => [['name' => 'model'], ['name' => 'tool', 'status' => 'error']],
		];

		$spans = $this->spans((new OtlpPayloadBuilder())->build([$trace]));

		$this->assertCount(3, $spans);
		$this->assertArrayNotHasKey('parentSpanId', $spans[0]);
		$this->assertSame('run', $spans[0]['name']);
		$this->assertSame('10', $spans[0]['startTimeUnixNano']);
		$this->assertSame('20', $spans[0]['endTimeUnixNano']);
		foreach ([1, 2] as $index) {
			$this->assertSame($spans[0]['spanId'], $spans[$index]['parentSpanId']);
			$this->assertSame('abc', $spans[$index]['traceId']);
			$this->assertNotSame($spans[0]['spanId'], $spans[$index]['spanId']);
		}

		$this->assertSame(OtlpPayloadBuilder::STATUS_OK, $spans[1]['status']['code']);
		$this->assertSame(OtlpPayloadBuilder::STATUS_ERROR, $spans[2]['status']['code']);

	}//end testChildrenAreParentedToTheRoot()

	/**
	 * Defaults: a generated 32-hex trace id, the default name and zero times.
	 *
	 * @return void
	 */
	public function testMissingFieldsGetDefaults(): void {
		$spans = $this->spans((new OtlpPayloadBuilder())->build([['root' => []]]));

		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $spans[0]['traceId']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $spans[0]['spanId']);
		$this->assertSame('hermiq.span', $spans[0]['name']);
		$this->assertSame('0', $spans[0]['startTimeUnixNano']);
		$this->assertSame(1, $spans[0]['kind']);

	}//end testMissingFieldsGetDefaults()

	/**
	 * Scalars are typed; arrays and null are dropped so arguments never leak.
	 *
	 * @return void
	 */
	public function testAttributesAreTypedAndNonScalarsDropped(): void {
		$trace = ['root' => ['attributes' => [
			'flag' => true,
			'count' => 7,
			'ratio' => 0.5,
			'text' => 'hi',
			'args' => ['secret' => 'x'],
			'nothing' => null,
		]]];

		$spans = $this->spans((new OtlpPayloadBuilder())->build([$trace]));

		$this->assertSame(
			[
				['key' => 'flag', 'value' => ['boolValue' => true]],
				['key' => 'count', 'value' => ['intValue' => '7']],
				['key' => 'ratio', 'value' => ['doubleValue' => 0.5]],
				['key' => 'text', 'value' => ['stringValue' => 'hi']],
			],
			$spans[0]['attributes']
		);

	}//end testAttributesAreTypedAndNonScalarsDropped()
}//end class
