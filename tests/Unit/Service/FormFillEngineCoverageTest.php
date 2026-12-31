<?php

/**
 * FormFillEngine: model output that is a list, and values of the wrong kind for their field.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-forms-smart-paste-fill/specs/form-fill/spec.md#requirement-proposals-fit-the-allowed-fields-req-ffill-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\AiFeatureService;
use OCA\Hermiq\Service\FormFillEngine;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(\OCA\Hermiq\Service\FormFillEngine::class)]
final class FormFillEngineCoverageTest extends TestCase {

	/**
	 * An enabled engine whose model answers this.
	 *
	 * @param string $answer The model output.
	 *
	 * @return FormFillEngine
	 */
	private function engine(string $answer): FormFillEngine {
		$feature = new ObjectEntity();
		$feature->setObject(['slug' => 'form-fill', 'lifecycle' => 'enabled']);
		$features = $this->createMock(AiFeatureService::class);
		$features->method('findBySlug')->willReturn($feature);

		$provider = $this->createMock(ProviderFactory::class);
		$provider->method('getLlmConfig')->willReturn(['chatProvider' => 'openai']);
		$provider->method('generateText')->willReturn($answer);

		return new FormFillEngine(aiFeatureService: $features, providerFactory: $provider, logger: new NullLogger());
	}

	/**
	 * The fields of every kind.
	 *
	 * @return array<int, array{key: string, label: string, type: string, options: array<int, string>}>
	 */
	private static function fields(): array {
		return [
			['key' => 'soort', 'label' => 'Soort', 'type' => 'select', 'options' => ['a', 'b']],
			['key' => 'bedrag', 'label' => 'Bedrag', 'type' => 'number', 'options' => []],
			['key' => 'datum', 'label' => 'Datum', 'type' => 'date', 'options' => []],
			['key' => 'naam', 'label' => 'Naam', 'type' => 'text', 'options' => []],
		];
	}

	public function testAnObjectKeyedLikeAListIsNoProposal(): void {
		$list = $this->engine(answer: '{"0": "Jan", "1": "Piet"}')->fill(text: 't', fields: self::fields(), language: 'nl', userId: 'u');
		self::assertFalse($list['available']);
		self::assertSame('provider-error', $list['reason']);
	}

	public function testAnEmptyObjectIsAProposalWithNoValues(): void {
		$result = $this->engine(answer: 'Nothing found: {}')->fill(text: 't', fields: self::fields(), language: 'nl', userId: 'u');

		self::assertTrue($result['available']);
		self::assertSame([], $result['values']);
	}

	public function testValuesOfTheWrongKindAreDroppedAndADecimalStringIsAFloat(): void {
		$result = $this->engine(answer: '{"soort": 1, "bedrag": " 12.50 ", "datum": "12-01-2026", "naam": 7}')
			->fill(text: 't', fields: self::fields(), language: 'nl', userId: 'u');

		self::assertSame(['bedrag' => 12.5], $result['values']);
	}
}
