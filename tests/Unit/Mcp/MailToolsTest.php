<?php

/**
 * The send-mail tool refuses an incomplete or invalid request, sends from the
 * caller's own address and reports the recipients the mailer failed.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\MailTools;
use OCP\IUser;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Mcp\MailTools::class)]
final class MailToolsTest extends TestCase {

	private IMailer&MockObject $mailer;

	private MailTools $tools;

	protected function setUp(): void {
		$this->mailer = $this->createMock(IMailer::class);
		$this->tools = new MailTools($this->mailer);
	}

	private function user(string $email): IUser {
		$user = $this->createStub(IUser::class);
		$user->method('getEMailAddress')->willReturn($email);
		$user->method('getDisplayName')->willReturn('Ada Lovelace');

		return $user;
	}

	public function testAMissingPartIsRefusedBeforeTheMailerIsTouched(): void {
		$this->mailer->expects(self::never())->method('send');
		$this->mailer->expects(self::never())->method('validateMailAddress');

		$result = $this->tools->sendMail($this->user('ada@example.org'), ['to' => 'bob@example.org', 'subject' => 'Hi']);

		self::assertSame('invalid_argument', $result['error']['code']);
		self::assertSame('to, subject and body are all required.', $result['error']['message']);
	}

	public function testAnInvalidRecipientIsRefused(): void {
		$this->mailer->expects(self::once())->method('validateMailAddress')->with('not-an-address')->willReturn(false);
		$this->mailer->expects(self::never())->method('send');

		$result = $this->tools->sendMail($this->user('ada@example.org'), ['to' => ' not-an-address ', 'subject' => 'S', 'body' => 'B']);

		self::assertSame('invalid_argument', $result['error']['code']);
		self::assertSame('The recipient address is not a valid email.', $result['error']['message']);
	}

	public function testAUserWithoutAnEmailAddressCannotSend(): void {
		$this->mailer->expects(self::once())->method('validateMailAddress')->willReturn(true);
		$this->mailer->expects(self::never())->method('send');

		$result = $this->tools->sendMail($this->user(''), ['to' => 'bob@example.org', 'subject' => 'S', 'body' => 'B']);

		self::assertSame('no_sender', $result['error']['code']);
	}

	public function testTheMailGoesFromTheCallersOwnAddress(): void {
		$message = $this->createMock(IMessage::class);
		$message->expects(self::once())->method('setFrom')->with(['ada@example.org' => 'Ada Lovelace']);
		$message->expects(self::once())->method('setTo')->with(['bob@example.org']);
		$message->expects(self::once())->method('setSubject')->with('Subject');
		$message->expects(self::once())->method('setPlainBody')->with('Body');
		$this->mailer->expects(self::once())->method('validateMailAddress')->with('bob@example.org')->willReturn(true);
		$this->mailer->expects(self::once())->method('createMessage')->willReturn($message);
		$this->mailer->expects(self::once())->method('send')->with($message)->willReturn([]);

		$result = $this->tools->sendMail(
			$this->user('ada@example.org'),
			['to' => '  bob@example.org ', 'subject' => 'Subject', 'body' => 'Body', 'from' => 'mallory@example.org']
		);

		self::assertSame(['sent' => true, 'failedRecipients' => []], $result);
	}

	public function testAFailedRecipientIsReportedAndTheMailIsNotSent(): void {
		$message = $this->createStub(IMessage::class);
		$this->mailer->expects(self::once())->method('validateMailAddress')->willReturn(true);
		$this->mailer->expects(self::once())->method('createMessage')->willReturn($message);
		$this->mailer->expects(self::once())->method('send')->willReturn(['bob@example.org']);

		$result = $this->tools->sendMail($this->user('ada@example.org'), ['to' => 'bob@example.org', 'subject' => 'S', 'body' => 'B']);

		self::assertSame(['sent' => false, 'failedRecipients' => ['bob@example.org']], $result);
	}
}
