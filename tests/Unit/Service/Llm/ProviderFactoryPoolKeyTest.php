<?php

/**
 * Which pooled CLI process a turn may reach (persistent-llm-process): the pool
 * key binds a process to one conversation, agent, user and model, and a turn
 * that cannot be attributed is never pooled.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\CliTurn;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The pool key of a CLI turn.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */
final class ProviderFactoryPoolKeyTest extends TestCase {

	/**
	 * The pool key ProviderFactory files a turn under.
	 *
	 * @param string      $conversationId The conversation.
	 * @param string      $agentId        The agent.
	 * @param string|null $uid            The acting user.
	 *
	 * @return string The key, or '' for the cold path.
	 */
	private function keyOf(string $conversationId, string $agentId, ?string $uid): string {
		$turn = new CliTurn(model: 'claude-sonnet', agentId: $agentId);
		$turn->conversationId = $conversationId;
		$turn->uid = $uid;

		$factory = (new ReflectionClass(ProviderFactory::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(ProviderFactory::class, 'poolKeyFor');
		$method->setAccessible(true);
		return (string)$method->invoke($factory, $turn);
	}//end keyOf()

	/**
	 * Bob's turn on the agent and conversation alice's process was made for gets
	 * a different key, so it never reaches alice's process.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md#a-second-user-does-not-reach-the-first-users-process
	 */
	public function testASecondUserGetsAnotherProcess(): void {
		$alice = $this->keyOf(conversationId: 'conv-1', agentId: 'agent-a', uid: 'alice');
		$bob = $this->keyOf(conversationId: 'conv-1', agentId: 'agent-a', uid: 'bob');

		$this->assertNotSame('', $alice);
		$this->assertNotSame('', $bob);
		$this->assertNotSame($alice, $bob);
		$this->assertSame($alice, $this->keyOf(conversationId: 'conv-1', agentId: 'agent-a', uid: 'alice'));
		$this->assertStringNotContainsString('alice', $alice, 'the key carries no identifier into the runner');
	}//end testASecondUserGetsAnotherProcess()

	/**
	 * A turn whose acting user cannot be resolved has no pool key: cold path.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md#an-unattributable-turn-takes-the-cold-path
	 */
	public function testAnUnattributableTurnIsNeverPooled(): void {
		$this->assertSame('', $this->keyOf(conversationId: 'conv-1', agentId: 'agent-a', uid: null));
		$this->assertSame('', $this->keyOf(conversationId: 'conv-1', agentId: 'agent-a', uid: ''));
		$this->assertSame('', $this->keyOf(conversationId: '', agentId: 'agent-a', uid: 'alice'));
		$this->assertSame('', $this->keyOf(conversationId: 'conv-1', agentId: '', uid: 'alice'));
	}//end testAnUnattributableTurnIsNeverPooled()
}//end class
