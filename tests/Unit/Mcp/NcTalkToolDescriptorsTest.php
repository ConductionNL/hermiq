<?php

/**
 * The Talk message tool descriptor is a write at instance reach with a required conversation and message.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/tools-post-a-talk-message/specs/nc-native-tools/spec.md#requirement-an-agent-can-post-a-message-in-a-talk-conversation-it-is-a-member-of-req-nctalk-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\NcTalkToolDescriptors;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Mcp\NcTalkToolDescriptors::class)]
class NcTalkToolDescriptorsTest extends TestCase {

	/**
	 * Every listed id has exactly one descriptor, in the same order.
	 *
	 * @return void
	 */
	public function testEveryIdHasOneDescriptor(): void {
		$this->assertSame(['hermiq.sendTalkMessage'], NcTalkToolDescriptors::IDS);
		$this->assertSame(NcTalkToolDescriptors::IDS, array_column(NcTalkToolDescriptors::ALL, 'id'));
	}//end testEveryIdHasOneDescriptor()

	/**
	 * The tool is a non-destructive create that the other members of the conversation read, so it reaches the instance.
	 *
	 * @return void
	 */
	public function testPostingIsACreateAtInstanceReach(): void {
		$tool = NcTalkToolDescriptors::ALL[0];

		$this->assertSame(ToolReachResolver::REACH_INSTANCE, $tool['reach']);
		$this->assertSame('create', $tool['action']);
		$this->assertSame('create', $tool['scope']);
		$this->assertSame('talkMessage', $tool['subject']);
		$this->assertFalse($tool['readOnlyHint']);
		$this->assertFalse($tool['destructiveHint']);
		$this->assertFalse($tool['idempotentHint']);
	}//end testPostingIsACreateAtInstanceReach()

	/**
	 * The input needs the conversation token and the message, both strings.
	 *
	 * @return void
	 */
	public function testTheInputRequiresConversationAndMessage(): void {
		$schema = NcTalkToolDescriptors::ALL[0]['inputSchema'];

		$this->assertSame(['conversation', 'message'], $schema['required']);
		$this->assertSame('string', $schema['properties']['conversation']['type']);
		$this->assertSame('string', $schema['properties']['message']['type']);
		$this->assertSame(['conversation', 'message'], array_keys($schema['properties']));
	}//end testTheInputRequiresConversationAndMessage()
}//end class
