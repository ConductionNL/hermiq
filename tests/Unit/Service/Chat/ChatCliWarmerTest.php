<?php

/**
 * Hermiq ChatCliWarmer: starts the pooled CLI process of an agent ahead of its first turn.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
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
 * @spec openspec/changes/warm-start-and-cli-step-visibility/specs/warm-start-and-cli-step-visibility/spec.md#requirement-a-failed-warm-up-is-invisible-to-the-chat
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\ProviderFactoryInterface;
use OCA\Hermiq\Service\Chat\ChatCliWarmer;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Only an agent on the `cli` transport has a process to warm.
 */
#[CoversClass(\OCA\Hermiq\Service\Chat\ChatCliWarmer::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Hermiq\Service\Llm\ChatDriver::class)]
class ChatCliWarmerTest extends TestCase {

	/**
	 * The warmer over an agent payload, or over no agent when null.
	 *
	 * @param array<string, mixed>|null $payload The agent object, or null when it does not exist.
	 * @param ChatDriver|null           $driver  The driver the factory resolves.
	 *
	 * @return array{0: ChatCliWarmer, 1: MockObject}
	 */
	private function warmer(?array $payload, ?ChatDriver $driver=null): array {
		$objects = $this->createMock(ObjectService::class);
		if ($payload === null) {
			$objects->method('find')->willReturn(null);
		} else {
			$entity = new ObjectEntity();
			$entity->setObject($payload);
			$objects->method('find')->willReturn($entity);
		}

		$factory = $this->createMock(ProviderFactoryInterface::class);
		$factory->method('getLlmConfig')->willReturn(['provider' => 'anthropic']);
		if ($driver !== null) {
			$factory->method('createChatDriver')->willReturn($driver);
		}

		return [new ChatCliWarmer($objects, $factory), $factory];
	}//end warmer()

	/**
	 * An agent that does not exist is not warmed and never reaches the factory.
	 *
	 * @return void
	 */
	public function testMissingAgentIsNotWarmed(): void {
		[$warmer, $factory] = $this->warmer(null);
		$factory->expects($this->never())->method('createChatDriver');
		$factory->expects($this->never())->method('warmAnthropicCli');

		$this->assertSame(['warmed' => false], $warmer->warm('agent-1', 'conv-1'));
	}//end testMissingAgentIsNotWarmed()

	/**
	 * An HTTP agent has no process to start.
	 *
	 * @return void
	 */
	public function testHttpAgentIsNotWarmed(): void {
		$driver = new ChatDriver(provider: 'anthropic', chat: null, model: 'm', executionMode: 'http');
		[$warmer, $factory] = $this->warmer(['model' => 'm'], $driver);
		$factory->expects($this->never())->method('warmAnthropicCli');

		$this->assertSame(
			['warmed' => false, 'reason' => 'not a cli agent'],
			$warmer->warm('agent-1', 'conv-1')
		);
	}//end testHttpAgentIsNotWarmed()

	/**
	 * A CLI agent that holds tools is warmed governed, with its own credential and model.
	 *
	 * @return void
	 */
	public function testCliAgentWithToolsIsWarmedGoverned(): void {
		$driver = new ChatDriver(provider: 'anthropic', chat: null, model: 'sonnet', credentialId: 'cred-9', executionMode: 'cli');
		[$warmer, $factory] = $this->warmer(['model' => 'sonnet', 'tools' => ['hermiq.searchFiles']], $driver);
		$factory->expects($this->once())
			->method('warmAnthropicCli')
			->with('cred-9', 'sonnet', 'agent-1', 'conv-1', true)
			->willReturn(true);

		$this->assertSame(['warmed' => true], $warmer->warm('agent-1', 'conv-1'));
	}//end testCliAgentWithToolsIsWarmedGoverned()

	/**
	 * A CLI agent without tools is warmed ungoverned, and a failed warm-up is reported as not warmed.
	 *
	 * @return void
	 */
	public function testCliAgentWithoutToolsIsWarmedUngoverned(): void {
		$driver = new ChatDriver(provider: 'anthropic', chat: null, model: 'sonnet', credentialId: 'cred-9', executionMode: 'cli');
		[$warmer, $factory] = $this->warmer(['model' => 'sonnet', 'tools' => []], $driver);
		$factory->expects($this->once())
			->method('warmAnthropicCli')
			->with('cred-9', 'sonnet', 'agent-1', 'conv-1', false)
			->willReturn(false);

		$this->assertSame(['warmed' => false], $warmer->warm('agent-1', 'conv-1'));
	}//end testCliAgentWithoutToolsIsWarmedUngoverned()

	/**
	 * The agent's own model is handed to the factory, and a non-string model counts as none.
	 *
	 * @return void
	 */
	public function testAgentModelReachesTheFactory(): void {
		$driver = new ChatDriver(provider: 'openai', chat: null, model: 'x');
		[$warmer, $factory] = $this->warmer(['model' => 42], $driver);
		$factory->expects($this->once())
			->method('createChatDriver')
			->with(['provider' => 'anthropic'], null, null, null)
			->willReturn($driver);

		$warmer->warm('agent-1', 'conv-1');
	}//end testAgentModelReachesTheFactory()
}//end class
