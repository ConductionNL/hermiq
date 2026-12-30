<?php

/**
 * Unit tests for ProviderRegistrar.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\TaskProcessing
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
 * @spec openspec/specs/speech-services/spec.md#requirement-other-apps-can-use-the-chain-through-taskprocessing-where-nextcloud-defines-it-req-strn-004
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\TaskProcessing;

use OCA\Hermiq\TaskProcessing\AudioToAudioTranslateProvider;
use OCA\Hermiq\TaskProcessing\AudioToTextProvider;
use OCA\Hermiq\TaskProcessing\ContextAgentProvider;
use OCA\Hermiq\TaskProcessing\ProviderRegistrar;
use OCA\Hermiq\TaskProcessing\Text2TextReformulationProvider;
use OCA\Hermiq\TaskProcessing\Text2TextTranslateProvider;
use OCA\Hermiq\TaskProcessing\TextToSpeechProvider;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;

/**
 * The registrar offers the audio, reformulate, translate and context-agent providers, and the
 * audio-to-audio translation provider only where Nextcloud defines its task type.
 *
 * @covers \OCA\Hermiq\TaskProcessing\ProviderRegistrar
 *
 * @spec openspec/specs/speech-services/spec.md#requirement-other-apps-can-use-the-chain-through-taskprocessing-where-nextcloud-defines-it-req-strn-004
 */
final class ProviderRegistrarTest extends TestCase {

	/**
	 * Registering fills the context with the always-on providers, plus the audio-to-audio one when supported.
	 *
	 * @return void
	 */
	public function testTheProvidersAreRegisteredAndTheNewestOnlyWhereSupported(): void {
		$registered = [];
		$context    = $this->createMock(IRegistrationContext::class);
		$context->method('registerTaskProcessingProvider')->willReturnCallback(
			static function (string $provider) use (&$registered): void {
				$registered[] = $provider;
			}
		);

		(new ProviderRegistrar())->register($context);

		$always = [
			AudioToTextProvider::class,
			TextToSpeechProvider::class,
			Text2TextReformulationProvider::class,
			Text2TextTranslateProvider::class,
			ContextAgentProvider::class,
		];
		$expected = $always;
		if (AudioToAudioTranslateProvider::isSupported() === true) {
			$expected[] = AudioToAudioTranslateProvider::class;
		}

		$this->assertSame($expected, $registered);
	}

	/**
	 * No provider is registered twice.
	 *
	 * @return void
	 */
	public function testNoProviderIsRegisteredTwice(): void {
		$registered = [];
		$context    = $this->createMock(IRegistrationContext::class);
		$context->method('registerTaskProcessingProvider')->willReturnCallback(
			static function (string $provider) use (&$registered): void {
				$registered[] = $provider;
			}
		);

		(new ProviderRegistrar())->register($context);

		$this->assertSame(array_values(array_unique($registered)), $registered);
		$this->assertNotEmpty($registered);
	}
}
