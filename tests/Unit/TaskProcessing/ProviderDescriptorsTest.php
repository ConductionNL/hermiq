<?php

/**
 * The TaskProcessing providers' names and runtime hints, and the translate provider's
 * refusal of a prompt built without a target language.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\TaskProcessing;

use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\Speech\SpeechClient;
use OCA\Hermiq\TaskProcessing\AudioToTextProvider;
use OCA\Hermiq\TaskProcessing\Text2TextReformulationProvider;
use OCA\Hermiq\TaskProcessing\Text2TextTranslateProvider;
use OCA\Hermiq\TaskProcessing\TextToSpeechProvider;
use OCP\TaskProcessing\Exception\ProcessingException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * Provider descriptors.
 */
#[CoversClass(\OCA\Hermiq\TaskProcessing\AbstractTextProvider::class)]
#[CoversClass(\OCA\Hermiq\TaskProcessing\AudioToTextProvider::class)]
#[CoversClass(\OCA\Hermiq\TaskProcessing\TextToSpeechProvider::class)]
#[CoversClass(\OCA\Hermiq\TaskProcessing\Text2TextReformulationProvider::class)]
#[CoversClass(\OCA\Hermiq\TaskProcessing\Text2TextTranslateProvider::class)]
final class ProviderDescriptorsTest extends TestCase {

	/**
	 * Each provider names its engine; text providers hint a short runtime.
	 *
	 * @return void
	 */
	public function testNamesAndRuntime(): void {
		$speech = $this->createMock(SpeechClient::class);
		$factory = $this->createMock(ProviderFactory::class);

		$this->assertSame('Hermiq (local Whisper)', (new AudioToTextProvider($speech, new NullLogger()))->getName());
		$this->assertSame('Hermiq (local Kokoro)', (new TextToSpeechProvider($speech, new NullLogger()))->getName());
		$reformulate = new Text2TextReformulationProvider($factory, new NullLogger());
		$this->assertSame('Hermiq', $reformulate->getName());
		$this->assertSame(10, $reformulate->getExpectedRuntime());
		$this->assertSame('Hermiq', (new Text2TextTranslateProvider($factory, new NullLogger()))->getName());
	}//end testNamesAndRuntime()

	/**
	 * The bare-input prompt has no target language, so the translate provider refuses it.
	 *
	 * @return void
	 */
	public function testTheBarePromptIsRefusedWithoutATarget(): void {
		$provider = new Text2TextTranslateProvider($this->createMock(ProviderFactory::class), new NullLogger());

		$this->expectException(ProcessingException::class);
		$this->expectExceptionMessage('requires a target language');
		(new ReflectionMethod($provider, 'buildPrompt'))->invoke($provider, 'Hallo');
	}//end testTheBarePromptIsRefusedWithoutATarget()
}//end class
