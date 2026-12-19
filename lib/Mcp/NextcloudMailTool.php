<?php

/**
 * Hermiq NextcloudMailTool.
 *
 * Sends mail for the sendMail tool.
 *
 * @category Mcp
 * @package  OCA\Hermiq\Mcp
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
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use OCP\Mail\IMailer;

/**
 * Sends mail for the sendMail tool.
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */
final class NextcloudMailTool {

	/**
	 * Constructor.
	 *
	 * @param IMailer $mailer The mailer.
	 */
	public function __construct(
		private readonly IMailer $mailer,
	) {
	}//end __construct()

	/**
	 * Send an email from the acting user (IDOR: From is the caller's own identity).
	 *
	 * @param \OCP\IUser $user The acting user.
	 * @param array<string, mixed> $arguments The tool arguments (to, subject, body).
	 *
	 * @return array<string, mixed> The send result, or an error envelope.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md
	 */
	public function sendMail(\OCP\IUser $user, array $arguments): array {
		$mail = $this->requestedMail(arguments: $arguments);
		$refusal = $this->mailRefusal(mail: $mail);
		if ($refusal !== null) {
			return $refusal;
		}

		$mail['from'] = (string)$user->getEMailAddress();
		if ($mail['from'] === '') {
			return $this->error(code: 'no_sender', message: 'Your account has no email address to send from.');
		}

		return $this->deliverMail(mail: $mail, senderName: $user->getDisplayName());
	}//end sendMail()

	/**
	 * The mail the tool call asks for: a trimmed recipient, the subject and the body.
	 *
	 * @param array<string, mixed> $arguments The tool arguments.
	 *
	 * @return array{to: string, subject: string, body: string} The requested mail.
	 */
	private function requestedMail(array $arguments): array {
		return [
			'to' => trim((string)($arguments['to'] ?? '')),
			'subject' => (string)($arguments['subject'] ?? ''),
			'body' => (string)($arguments['body'] ?? ''),
		];

	}//end requestedMail()

	/**
	 * Refuse a mail without a recipient, subject or body, or to an invalid address.
	 *
	 * @param array{to: string, subject: string, body: string} $mail The requested mail.
	 *
	 * @return array<string, mixed>|null The error envelope, or null when the mail may be sent.
	 */
	private function mailRefusal(array $mail): ?array {
		if (in_array('', [$mail['to'], $mail['subject'], $mail['body']], true) === true) {
			return $this->error(code: 'invalid_argument', message: 'to, subject and body are all required.');
		}

		if ($this->mailer->validateMailAddress($mail['to']) === false) {
			return $this->error(code: 'invalid_argument', message: 'The recipient address is not a valid email.');
		}

		return null;

	}//end mailRefusal()

	/**
	 * Compose and send a plain-text mail from the acting user.
	 *
	 * @param array{to: string, subject: string, body: string, from: string} $mail The mail.
	 * @param string $senderName The sender's display name.
	 *
	 * @return array{sent: bool, failedRecipients: array<int, string>} The send outcome.
	 */
	private function deliverMail(array $mail, string $senderName): array {
		$message = $this->mailer->createMessage();
		$message->setFrom([$mail['from'] => $senderName]);
		$message->setTo([$mail['to']]);
		$message->setSubject($mail['subject']);
		$message->setPlainBody($mail['body']);

		$failed = $this->mailer->send($message);

		return ['sent' => ($failed === []), 'failedRecipients' => $failed];

	}//end deliverMail()

	/**
	 * Build a structured tool error.
	 *
	 * @param string $code    The machine error code.
	 * @param string $message The human-readable message.
	 *
	 * @return array<string, mixed> The error envelope.
	 */
	private function error(string $code, string $message): array {
		return ['error' => ['code' => $code, 'message' => $message]];
	}//end error()
}//end class
