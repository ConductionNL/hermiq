<?php

/**
 * Unit tests for MailSummary (envelopes and attachment metadata, never bodies or bytes).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\NcNative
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
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-per-object-idor-guard-on-every-provider
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\NcNative;

use OCA\Hermiq\Service\NcNative\MailSummary;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\NcNative\MailSummary::class)]
class MailSummaryTest extends TestCase {

	/**
	 * The envelope carries ids, addresses and flags, and no body.
	 *
	 * @return void
	 */
	public function testEnvelopeHasAddressesAndFlagsButNoBody(): void {
		$list = new class {
			/**
			 * The serialised list.
			 *
			 * @return array<int, mixed>
			 */
			public function jsonSerialize(): array {
				return [['email' => 'a@example.org'], ['email' => ''], 'not-an-entry', ['label' => 'no mail']];
			}
		};
		$message = new class($list) {
			/**
			 * @param object $list The address list.
			 */
			public function __construct(private object $list) {
			}

			public function getId(): int {
				return 7;
			}

			public function getSubject(): string {
				return 'Hello';
			}

			public function getFrom(): object {
				return $this->list;
			}

			public function getTo(): string {
				return 'not a list';
			}

			public function getSentAt(): int {
				return 1700000000;
			}

			public function getFlagSeen(): bool {
				return true;
			}

			public function getFlagAnswered(): bool {
				return false;
			}

			/**
			 * @return array<int, mixed>
			 */
			public function getAttachments(): array {
				return [['fileName' => 'x.pdf']];
			}
		};

		$envelope = (new MailSummary())->envelope(message: $message);
		self::assertSame(
			expected: [
				'id' => 7,
				'subject' => 'Hello',
				'from' => ['a@example.org'],
				'to' => [],
				'sentAt' => 1700000000,
				'flags' => ['seen' => true, 'answered' => false],
				'hasAttachments' => true,
			],
			actual: $envelope
		);
	}//end testEnvelopeHasAddressesAndFlagsButNoBody()

	/**
	 * Attachments come back as name, size and MIME only; a failing read gives none.
	 *
	 * @return void
	 */
	public function testAttachmentsAreMetadataOnly(): void {
		$imap = new class {
			/**
			 * @return array<int, mixed>
			 */
			public function getAttachments(): array {
				return [['fileName' => 'x.pdf', 'size' => '12', 'mime' => 'application/pdf', 'content' => 'bytes'], 'skip'];
			}
		};
		self::assertSame(
			expected: [['name' => 'x.pdf', 'size' => 12, 'mime' => 'application/pdf']],
			actual: (new MailSummary())->attachments(imap: $imap)
		);

		$broken = new class {
			/**
			 * @return array<int, mixed>
			 */
			public function getAttachments(): array {
				throw new RuntimeException('imap down');
			}
		};
		self::assertSame(expected: [], actual: (new MailSummary())->attachments(imap: $broken));
	}//end testAttachmentsAreMetadataOnly()
}//end class
