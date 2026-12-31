<?php

/**
 * A native tool call carries the acting user, the arguments and the run-injected agent id.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\NativeToolCall;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Mcp\NativeToolCall::class)]
final class NativeToolCallTest extends TestCase {

	private function user(string $uid): IUser {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}

	public function testTheCallKeepsTheActingUserAndTheirId(): void {
		$user = $this->user('ada');

		$call = new NativeToolCall($user, ['title' => 'Hello']);

		self::assertSame($user, $call->user);
		self::assertSame('ada', $call->uid);
		self::assertSame(['title' => 'Hello'], $call->arguments);
	}

	public function testTheAgentIdIsTheRunInjectedArgumentOrEmpty(): void {
		self::assertSame('agent-7', (new NativeToolCall($this->user('ada'), ['agentId' => 'agent-7']))->agentId);
		self::assertSame('', (new NativeToolCall($this->user('ada'), []))->agentId);
	}

	public function testTextReadsAnArgumentAsAStringAndIsEmptyWhenAbsent(): void {
		$call = new NativeToolCall($this->user('ada'), ['title' => 'Hello', 'count' => 3, 'nothing' => null]);

		self::assertSame('Hello', $call->text('title'));
		self::assertSame('3', $call->text('count'));
		self::assertSame('', $call->text('nothing'));
		self::assertSame('', $call->text('missing'));
	}
}
