<?php

/**
 * Tests for GuardrailPolicyFormPayload
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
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

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\GuardrailPolicyFormPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The form page's flat fields and the policy's nested filters map both ways.
 */
#[CoversClass(GuardrailPolicyFormPayload::class)]
class GuardrailPolicyFormPayloadTest extends TestCase {

	public function testFlatFieldsFoldIntoTheNestedFilters(): void {
		$this->assertSame(
			[
				'enabled' => false,
				'inputFilters' => ['piiAction' => 'redact', 'promptInjectionAction' => 'block'],
				'outputFilters' => ['piiAction' => 'block'],
			],
			(new GuardrailPolicyFormPayload())->nested(
				['enabled' => false, 'inputPiiAction' => 'redact', 'promptInjectionAction' => 'block', 'outputPiiAction' => 'block']
			)
		);
	}//end testFlatFieldsFoldIntoTheNestedFilters()

	public function testAFlatFieldWinsOverItsNestedValue(): void {
		$payload = (new GuardrailPolicyFormPayload())->nested(['inputFilters' => ['piiAction' => 'block'], 'inputPiiAction' => 'off']);

		$this->assertSame(['inputFilters' => ['piiAction' => 'off']], $payload);
	}//end testAFlatFieldWinsOverItsNestedValue()

	public function testAFormSaveKeepsTheEditsOverTheLoadedFilters(): void {
		// The form page PUTs the record it loaded, nested filters included, with the edited flat fields.
		$loaded = [
			'enabled' => true,
			'inputFilters' => ['piiAction' => 'off', 'promptInjectionAction' => 'off', 'secretsAction' => 'redact'],
			'outputFilters' => ['piiAction' => 'off'],
		];
		$form = $loaded + ['inputPiiAction' => 'redact', 'promptInjectionAction' => 'block', 'outputPiiAction' => 'block'];

		$payload = (new GuardrailPolicyFormPayload())->nested($form);

		$this->assertSame(['piiAction' => 'redact', 'promptInjectionAction' => 'block', 'secretsAction' => 'redact'], $payload['inputFilters']);
		$this->assertSame(['piiAction' => 'block'], $payload['outputFilters']);
		$this->assertArrayNotHasKey('inputPiiAction', $payload);
	}//end testAFormSaveKeepsTheEditsOverTheLoadedFilters()

	public function testAPayloadWithoutFlatFieldsIsUnchanged(): void {
		$payload = ['inputFilters' => ['piiAction' => 'redact'], 'toolPolicy' => []];

		$this->assertSame($payload, (new GuardrailPolicyFormPayload())->nested($payload));
	}//end testAPayloadWithoutFlatFieldsIsUnchanged()

	public function testFlatAddsTheFormKeysBesideTheFilters(): void {
		$policy = (new GuardrailPolicyFormPayload())->flat(
			['inputFilters' => ['piiAction' => 'redact', 'promptInjectionAction' => 'block'], 'outputFilters' => []]
		);

		$this->assertSame('redact', $policy['inputPiiAction']);
		$this->assertSame('block', $policy['promptInjectionAction']);
		$this->assertSame('off', $policy['outputPiiAction']);
		$this->assertSame(['piiAction' => 'redact', 'promptInjectionAction' => 'block'], $policy['inputFilters']);
	}//end testFlatAddsTheFormKeysBesideTheFilters()
}//end class
