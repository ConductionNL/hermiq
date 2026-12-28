<?php

/**
 * Hermiq TranslationChain: each step's failure turns into a coded SpeechTranslationException.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Speech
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
 * @spec openspec/specs/speech-services/spec.md#requirement-the-translation-step-follows-the-features-provider-rules-req-strn-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Speech;

use OCA\Hermiq\Kernel\Contracts\AgentArtefactMarkerInterface;
use OCA\Hermiq\Kernel\Contracts\ProviderFactoryInterface;
use OCA\Hermiq\Kernel\Contracts\SpeechClientInterface;
use OCA\Hermiq\Service\AiFeature\ProviderResidencyRegistry;
use OCA\Hermiq\Service\AiFeature\ResidencyViolationException;
use OCA\Hermiq\Service\AiFeatureService;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Speech\SpeechTranslationException;
use OCA\Hermiq\Service\Speech\SpeechVoiceMap;
use OCA\Hermiq\Service\Speech\TranslatedAudioFiles;
use OCA\Hermiq\Service\Speech\TranslationChain;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Failure paths of the translate-a-recording chain.
 */
#[CoversClass(\OCA\Hermiq\Service\Speech\TranslationChain::class)]
#[UsesClass(\OCA\Hermiq\Service\Speech\SpeechTranslationException::class)]
#[UsesClass(\OCA\Hermiq\Service\AiFeature\ResidencyViolationException::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriver::class)]
final class TranslationChainCoverageTest extends TestCase {

	/**
	 * Whether a warning was logged.
	 *
	 * @var int
	 */
	private int $warnings = 0;

	/**
	 * The chain over doubles, with optional overrides.
	 *
	 * @param array<string, mixed> $o Overrides: transcribe, generate, synthesise, voice, featureThrows,
	 *                                orgThrows, save, files.
	 *
	 * @return TranslationChain
	 */
	private function chain(array $o = []): TranslationChain {
		$speech = $this->createMock(originalClassName: SpeechClientInterface::class);
		$speech->method('transcribe')->willReturnCallback(
			static function () use ($o): array {
				$r = ($o['transcribe'] ?? ['text' => 'hallo', 'language' => 'nl', 'engine' => 'w']);
				if ($r instanceof Throwable) {
					throw $r;
				}

				return $r;
			}
		);
		$speech->method('synthesise')->willReturnCallback(
			static function () use ($o): array {
				$r = ($o['synthesise'] ?? ['audio' => 'RIFF', 'engine' => 'k']);
				if ($r instanceof Throwable) {
					throw $r;
				}

				return $r;
			}
		);

		$providers = $this->createMock(originalClassName: ProviderFactoryInterface::class);
		$providers->method('getLlmConfig')->willReturn([]);
		$providers->method('createChatDriver')->willReturn(new ChatDriver(provider: 'ollama', chat: null, model: 'qwen3'));
		$providers->method('generateText')->willReturnCallback(
			static function () use ($o): string {
				$r = ($o['generate'] ?? 'hello');
				if ($r instanceof Throwable) {
					throw $r;
				}

				return $r;
			}
		);

		$voices = $this->createMock(originalClassName: SpeechVoiceMap::class);
		$voices->method('voiceFor')->willReturn(($o['voice'] ?? 'af_heart'));
		$voices->method('all')->willReturn(['en' => 'af_heart']);

		$feature = new ObjectEntity();
		$feature->setObject(['lifecycle' => 'enabled']);
		$features = $this->createMock(originalClassName: AiFeatureService::class);
		if (isset($o['featureThrows']) === true) {
			$features->method('findBySlugForGate')->willThrowException(new RuntimeException('register down'));
		} else {
			$features->method('findBySlugForGate')->willReturn($feature);
		}

		$residencies = $this->createMock(originalClassName: ProviderResidencyRegistry::class);
		$residencies->method('forProvider')->willReturn(['residency' => 'on-premise', 'location' => 'here']);

		$organisations = $this->createMock(originalClassName: OrganisationMapper::class);
		if (isset($o['orgThrows']) === true) {
			$organisations->method('getActiveOrganisationWithFallback')->willThrowException(new RuntimeException('no org'));
		} else {
			$organisations->method('getActiveOrganisationWithFallback')->willReturn('org-1');
		}

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (): void {
			$this->warnings++;
		});

		return new TranslationChain(
			speech: $speech,
			providers: $providers,
			voices: $voices,
			files: ($o['files'] ?? $this->createMock(originalClassName: TranslatedAudioFiles::class)),
			marker: $this->createMock(originalClassName: AgentArtefactMarkerInterface::class),
			features: $features,
			residencies: $residencies,
			organisations: $organisations,
			logger: $logger
		);
	}//end chain()

	/**
	 * The error code a translate() call fails with.
	 *
	 * @param TranslationChain $chain  The chain.
	 * @param string           $source The source language.
	 * @param string           $audio  The audio.
	 *
	 * @return string
	 */
	private function failCode(TranslationChain $chain, string $source = 'nl', string $audio = 'bytes'): string {
		try {
			$chain->translate(audio: $audio, targetLanguage: 'en', sourceLanguage: $source, uid: 'alice');
		} catch (SpeechTranslationException $e) {
			return $e->errorCode;
		}

		$this->fail('translate() did not throw');
	}//end failCode()

	/**
	 * No audio and a malformed source language are invalid requests.
	 *
	 * @return void
	 */
	public function testInvalidRequests(): void {
		$this->assertSame('invalid_request', $this->failCode(chain: $this->chain(), audio: ''));
		$this->assertSame('invalid_request', $this->failCode(chain: $this->chain(), source: 'NOT A CODE'));
	}//end testInvalidRequests()

	/**
	 * A failing transcription is speech_unavailable and is logged.
	 *
	 * @return void
	 */
	public function testTranscriptionFailure(): void {
		$this->assertSame('speech_unavailable', $this->failCode(chain: $this->chain(o: ['transcribe' => new RuntimeException('down')])));
		$this->assertSame(1, $this->warnings);
	}//end testTranscriptionFailure()

	/**
	 * A transcript above the cap is refused with its length.
	 *
	 * @return void
	 */
	public function testTooLongTranscript(): void {
		$long = str_repeat('a', TranslationChain::MAX_TRANSCRIPT_CHARS + 1);
		try {
			$this->chain(o: ['transcribe' => ['text' => $long]])->translate(audio: 'b', targetLanguage: 'en', sourceLanguage: 'nl');
			$this->fail('no exception');
		} catch (SpeechTranslationException $e) {
			$this->assertSame('invalid_request', $e->errorCode);
			$this->assertStringContainsString((string)(TranslationChain::MAX_TRANSCRIPT_CHARS + 1), $e->getMessage());
		}
	}//end testTooLongTranscript()

	/**
	 * A residency refusal during generation is provider_refused; any other failure is translation_failed.
	 *
	 * @return void
	 */
	public function testGenerationFailures(): void {
		$refused = new ResidencyViolationException(featureSlug: 'f', requiredResidency: 'eu', actualResidency: 'us', provider: 'p');
		$this->assertSame('provider_refused', $this->failCode(chain: $this->chain(o: ['generate' => $refused])));
		$this->assertSame('translation_failed', $this->failCode(chain: $this->chain(o: ['generate' => new RuntimeException('x')])));
		$this->assertSame(1, $this->warnings);
		$this->assertSame('translation_failed', $this->failCode(chain: $this->chain(o: ['generate' => "  \n"])));
	}//end testGenerationFailures()

	/**
	 * A failing or empty synthesis is speech_unavailable.
	 *
	 * @return void
	 */
	public function testSynthesisFailures(): void {
		$this->assertSame('speech_unavailable', $this->failCode(chain: $this->chain(o: ['synthesise' => new RuntimeException('x')])));
		$this->assertSame(1, $this->warnings);
		$this->assertSame('speech_unavailable', $this->failCode(chain: $this->chain(o: ['synthesise' => ['audio' => '']])));
	}//end testSynthesisFailures()

	/**
	 * A failing feature lookup reads as not enabled.
	 *
	 * @return void
	 */
	public function testFeatureLookupFailureIsNotEnabled(): void {
		$this->assertSame('feature_not_enabled', $this->failCode(chain: $this->chain(o: ['featureThrows' => true])));
		$this->assertSame(1, $this->warnings);
	}//end testFeatureLookupFailureIsNotEnabled()

	/**
	 * A failing organisation lookup falls back to instance scope and the chain still runs.
	 *
	 * @return void
	 */
	public function testOrganisationFailureFallsBackToInstance(): void {
		$result = $this->chain(o: ['orgThrows' => true])->translate(audio: 'b', targetLanguage: 'en', sourceLanguage: 'nl', uid: 'alice');
		$this->assertSame('hello', $result['translation']);
		$this->assertTrue($result['spoken']);
	}//end testOrganisationFailureFallsBackToInstance()

	/**
	 * readRecording() delegates to the files helper.
	 *
	 * @return void
	 */
	public function testReadRecordingDelegates(): void {
		$files = $this->createMock(originalClassName: TranslatedAudioFiles::class);
		$files->expects($this->once())->method('readRecording')->with('alice', 7, 100)
			->willReturn(['bytes' => 'b', 'name' => 'n', 'size' => 1]);
		$this->assertSame(
			['bytes' => 'b', 'name' => 'n', 'size' => 1],
			$this->chain(o: ['files' => $files])->readRecording(uid: 'alice', fileId: 7, maxBytes: 100)
		);
	}//end testReadRecordingDelegates()

	/**
	 * A failing save is not_saved and is logged.
	 *
	 * @return void
	 */
	public function testKeepSaveFailure(): void {
		$files = $this->createMock(originalClassName: TranslatedAudioFiles::class);
		$files->method('save')->willThrowException(new RuntimeException('disk full'));
		try {
			$this->chain(o: ['files' => $files])->keep(uid: 'alice', audio: 'RIFF', record: ['detectedLanguage' => 'nl', 'targetLanguage' => 'en']);
			$this->fail('no exception');
		} catch (SpeechTranslationException $e) {
			$this->assertSame('not_saved', $e->errorCode);
		}

		$this->assertSame(1, $this->warnings);
	}//end testKeepSaveFailure()
}//end class
