<?php

/**
 * Hermiq SpeechTranslationController: uploads, size caps, unknown languages and a failed turn store.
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

use OCA\Hermiq\Controller\SpeechTranslationController;
use OCA\Hermiq\Service\Chat\SessionTurns;
use OCA\Hermiq\Service\Speech\TranslationChain;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Controller\SpeechTranslationController::class)]
final class SpeechTranslationControllerCoverageTest extends TestCase {

	/**
	 * Temporary upload files to remove.
	 *
	 * @var list<string>
	 */
	private array $tmp = [];

	/**
	 * The audio translate() received.
	 *
	 * @var string|null
	 */
	private ?string $audio = null;

	/**
	 * The assistant turn store() received.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $assistant = null;

	/**
	 * The user turn store() received.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $userTurn = null;

	/**
	 * Remove temporary files.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->tmp as $path) {
			@unlink($path);
		}
	}//end tearDown()

	/**
	 * Build the controller.
	 *
	 * @param array<string, mixed>|null $upload    What getUploadedFile('audio') returns.
	 * @param bool                      $signedIn  Whether someone is signed in.
	 * @param array<string, mixed>|null $file      What readRecording returns.
	 * @param bool                      $storeFails Whether SessionTurns::store throws.
	 * @param LoggerInterface|null      $logger    The logger.
	 *
	 * @return SpeechTranslationController The controller.
	 */
	private function controller(?array $upload = null, bool $signedIn = true, ?array $file = null, bool $storeFails = false, ?LoggerInterface $logger = null): SpeechTranslationController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('anne');
		$user->method('getDisplayName')->willReturn('Anne');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn === true ? $user : null);

		$chain = $this->createMock(TranslationChain::class);
		$chain->method('readRecording')->willReturn($file);
		$chain->method('translate')->willReturnCallback(
			function (string $audio): array {
				$this->audio = $audio;
				return [
					'transcript' => 'hallo',
					'translation' => 'hello',
					'audio' => null,
					'spoken' => false,
					'record' => ['targetLanguage' => 'zz'],
				];
			}
		);

		$turns = $this->createMock(SessionTurns::class);
		$turns->method('refusalFor')->willReturn(null);
		$turns->method('store')->willReturnCallback(
			function (string $sessionId, array $user, array $assistant) use ($storeFails): array {
				$this->userTurn = $user;
				$this->assistant = $assistant;
				if ($storeFails === true) {
					throw new RuntimeException('db down');
				}

				return ['userTurn' => ['id' => 'u'], 'assistantTurn' => ['id' => 'a']];
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		$request = $this->createMock(IRequest::class);
		$request->method('getUploadedFile')->with('audio')->willReturn($upload ?? ['error' => UPLOAD_ERR_NO_FILE]);

		return new SpeechTranslationController(
			request: $request,
			userSession: $session,
			chain: $chain,
			turns: $turns,
			l10n: $l10n,
			logger: $logger ?? $this->createMock(LoggerInterface::class)
		);
	}//end controller()

	/**
	 * Write a temporary upload file.
	 *
	 * @param string $content The bytes.
	 *
	 * @return string The path.
	 */
	private function tmpFile(string $content): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'strn');
		file_put_contents($path, $content);
		$this->tmp[] = $path;
		return $path;
	}//end tmpFile()

	/**
	 * Without a signed-in person, translate() is a 401.
	 *
	 * @return void
	 */
	public function testTranslateWithoutASignedInPersonIsA401(): void {
		$response = $this->controller(signedIn: false)->translate(targetLanguage: 'nl');

		$this->assertSame(401, $response->getStatus());
		$this->assertSame(['error' => 'Not signed in.', 'code' => 'not_signed_in'], $response->getData());
		$this->assertNull($this->audio);
	}//end testTranslateWithoutASignedInPersonIsA401()

	/**
	 * A file from Files above the cap is refused with its size.
	 *
	 * @return void
	 */
	public function testAFileAboveTheCapIsA400WithItsSize(): void {
		$file = ['bytes' => '', 'name' => 'big.m4a', 'size' => (13 * 1048576)];
		$response = $this->controller(file: $file)->translate(targetLanguage: 'nl', fileId: 5);

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('invalid_request', $response->getData()['code']);
		$this->assertSame('The recording is 13 MB; at most 12 MB can be translated.', $response->getData()['error']);
		$this->assertNull($this->audio);
	}//end testAFileAboveTheCapIsA400WithItsSize()

	/**
	 * An upload above the cap is refused with its size.
	 *
	 * @return void
	 */
	public function testAnUploadAboveTheCapIsA400(): void {
		$upload = ['error' => UPLOAD_ERR_OK, 'size' => (int)(12.5 * 1048576), 'tmp_name' => '/nonexistent', 'name' => 'x.wav'];
		$response = $this->controller(upload: $upload)->translate(targetLanguage: 'nl');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('The recording is 12.5 MB; at most 12 MB can be translated.', $response->getData()['error']);
		$this->assertNull($this->audio);
	}//end testAnUploadAboveTheCapIsA400()

	/**
	 * An empty upload is the same as no upload.
	 *
	 * @return void
	 */
	public function testAnEmptyUploadIsA400(): void {
		$upload = ['error' => UPLOAD_ERR_OK, 'size' => 0, 'tmp_name' => $this->tmpFile(''), 'name' => 'x.wav'];
		$response = $this->controller(upload: $upload)->translate(targetLanguage: 'nl');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('No recording was supplied.', $response->getData()['error']);
		$this->assertNull($this->audio);
	}//end testAnEmptyUploadIsA400()

	/**
	 * An upload is translated; an unknown target language falls back to its code in the notice,
	 * the turn request uses the upload name, and the notice is appended to the assistant turn.
	 *
	 * @return void
	 */
	public function testAnUploadIsTranslatedAndStoredWithTheNotice(): void {
		$upload = ['error' => UPLOAD_ERR_OK, 'size' => 4, 'tmp_name' => $this->tmpFile('RIFF'), 'name' => 'voicemail.wav'];
		$response = $this->controller(upload: $upload)->translate(targetLanguage: 'zz', sessionId: 'sess-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('RIFF', $this->audio);
		$data = $response->getData();
		$this->assertSame('There is no voice for zz on this server. The translation is shown as text.', $data['notice']);
		$this->assertSame(['id' => 'a'], $data['assistantTurn']);
		$this->assertSame('Translate voicemail.wav into zz', $this->userTurn['content']);
		$this->assertSame("hallo\n\nhello\n\n" . $data['notice'], $this->assistant['content']);
		$this->assertSame([], $this->assistant['attachments']);
		$this->assertSame('', $this->assistant['translation']['audioPath']);
	}//end testAnUploadIsTranslatedAndStoredWithTheNotice()

	/**
	 * An upload without a name is called "recording".
	 *
	 * @return void
	 */
	public function testAnUploadWithoutANameIsCalledRecording(): void {
		$upload = ['error' => UPLOAD_ERR_OK, 'size' => 4, 'tmp_name' => $this->tmpFile('RIFF')];
		$this->controller(upload: $upload)->translate(targetLanguage: 'nl', sessionId: 'sess-1');

		$this->assertStringStartsWith('Translate recording into ', $this->userTurn['content']);
	}//end testAnUploadWithoutANameIsCalledRecording()

	/**
	 * When the turns cannot be stored the answer is a 500 and the failure is logged.
	 *
	 * @return void
	 */
	public function testAFailedTurnStoreIsA500AndLogged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not be stored'),
			$this->callback(static fn (array $context): bool => $context['exception'] instanceof RuntimeException)
		);
		$upload = ['error' => UPLOAD_ERR_OK, 'size' => 4, 'tmp_name' => $this->tmpFile('RIFF'), 'name' => 'a.wav'];
		$response = $this->controller(upload: $upload, storeFails: true, logger: $logger)->translate(targetLanguage: 'nl', sessionId: 'sess-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(
			['error' => 'The recording was translated, but the result could not be added to the chat.', 'code' => 'not_stored'],
			$response->getData()
		);
	}//end testAFailedTurnStoreIsA500AndLogged()
}//end class
