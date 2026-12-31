<?php

/**
 * Hermiq MailSummary.
 *
 * Reduces a Mail message to what the read tools may return: its envelope and
 * the metadata of its attachments, never bodies or attachment bytes.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\NcNative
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

namespace OCA\Hermiq\Service\NcNative;

use Throwable;

/**
 * Shapes Mail messages for the read tools.
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-per-object-idor-guard-on-every-provider
 */
final class MailSummary {
	/**
	 * Reduce a message to its envelope, never its body.
	 *
	 * @param object $message The Mail message entity.
	 *
	 * @return array<string, mixed> The envelope.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-per-object-idor-guard-on-every-provider
	 */
	public function envelope(object $message): array {
		return [
			'id' => $message->getId(),
			'subject' => $message->getSubject(),
			'from' => $this->addresses(list: $message->getFrom()),
			'to' => $this->addresses(list: $message->getTo()),
			'sentAt' => $message->getSentAt(),
			'flags' => ['seen' => $message->getFlagSeen(), 'answered' => $message->getFlagAnswered()],
			'hasAttachments' => ($message->getAttachments() !== []),
		];
	}//end envelope()

	/**
	 * Attachment METADATA only: name, size, MIME. Never bytes.
	 *
	 * Attachments are the densest personal data in a mailbox and the least
	 * necessary for the driving use cases.
	 *
	 * @param object $imap The IMAP message.
	 *
	 * @return array<int, array<string, mixed>> The attachment metadata.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-per-object-idor-guard-on-every-provider
	 */
	public function attachments(object $imap): array {
		try {
			$attachments = $imap->getAttachments();
		} catch (Throwable) {
			return [];
		}

		$out = [];
		foreach ($attachments as $attachment) {
			if (is_array($attachment) === true) {
				$out[] = $this->attachmentRow(attachment: $attachment);
			}
		}

		return $out;
	}//end attachments()

	/**
	 * One attachment's metadata.
	 *
	 * @param array<string, mixed> $attachment The attachment as Mail lists it.
	 *
	 * @return array<string, mixed> Name, size and MIME type.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-per-object-idor-guard-on-every-provider
	 */
	private function attachmentRow(array $attachment): array {
		return [
			'name' => (string)($attachment['fileName'] ?? ''),
			'size' => (int)($attachment['size'] ?? 0),
			'mime' => (string)($attachment['mime'] ?? ''),
		];
	}//end attachmentRow()

	/**
	 * Flatten an address list to plain strings.
	 *
	 * @param mixed $list The Mail AddressList.
	 *
	 * @return array<int, string> The addresses.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-per-object-idor-guard-on-every-provider
	 */
	private function addresses(mixed $list): array {
		if (is_object($list) === false || method_exists($list, 'jsonSerialize') === false) {
			return [];
		}

		$out = [];
		foreach (($list->jsonSerialize() ?? []) as $entry) {
			if (is_array($entry) === true) {
				$out[] = (string)($entry['email'] ?? '');
			}
		}

		return array_values(array_filter($out));
	}//end addresses()
}//end class
