<?php

/**
 * Hermiq TaskAudioInput unit tests (the audio bytes a task-processing provider reads).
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
 * @spec openspec/changes/archive/2026-12-06-chat-translate-a-recording/tasks.md#task-6-the-taskprocessing-provider-behind-a-class-check
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\TaskProcessing;

use OCA\Hermiq\TaskProcessing\TaskAudioInput;
use OCP\Files\File;
use OCP\Files\SimpleFS\ISimpleFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for TaskAudioInput.
 */
class TaskAudioInputTest extends TestCase {

	/**
	 * Raw bytes, a File, a simple file and a stream all yield the audio bytes.
	 *
	 * @return void
	 */
	public function testEveryInputShapeYieldsBytes(): void {
		self::assertSame('RIFF', TaskAudioInput::bytes(['input' => 'RIFF'], 'transcription'));

		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn('from-file');
		self::assertSame('from-file', TaskAudioInput::bytes(['input' => $file], 'transcription'));

		$simple = $this->createMock(ISimpleFile::class);
		$simple->method('getContent')->willReturn('from-simple-file');
		self::assertSame('from-simple-file', TaskAudioInput::bytes(['input' => $simple], 'transcription'));

		$stream = fopen('php://memory', 'r+');
		fwrite($stream, 'from-stream');
		rewind($stream);
		self::assertSame('from-stream', TaskAudioInput::bytes(['input' => $stream], 'transcription'));
		fclose($stream);
	}//end testEveryInputShapeYieldsBytes()

	/**
	 * Missing, empty or non-audio input is refused with the purpose in the message.
	 *
	 * @return void
	 */
	public function testMissingAudioIsRefused(): void {
		foreach ([[], ['input' => ''], ['input' => 42]] as $input) {
			try {
				TaskAudioInput::bytes($input, 'speech-to-text');
				self::fail('expected a refusal');
			} catch (RuntimeException $e) {
				self::assertSame('No audio was supplied to speech-to-text.', $e->getMessage());
			}
		}
	}//end testMissingAudioIsRefused()
}//end class
