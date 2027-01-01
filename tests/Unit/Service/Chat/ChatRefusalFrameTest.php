<?php

/**
 * Hermiq ChatRefusalFrame: which failure causes the person reads a frame for.
 *
 * Drives the real mapper with each exception it knows and one it does not; the
 * translator is a double that returns its input.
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Agent\AgentSwitchedOffException;
use OCA\Hermiq\Service\AiFeature\DataUseViolationException;
use OCA\Hermiq\Service\Chat\AttachmentRefusedException;
use OCA\Hermiq\Service\Chat\ChatRefusalFrame;
use OCA\Hermiq\Service\Chat\TurnScopeException;
use OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException;
use OCA\Hermiq\Service\Literacy\LiteracyRequiredException;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for ChatRefusalFrame.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-2
 */
class ChatRefusalFrameTest extends TestCase {

	/**
	 * The mapper under test, with a translator that returns its input.
	 *
	 * @var ChatRefusalFrame
	 */
	private ChatRefusalFrame $frames;

	/**
	 * Builds the mapper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$l10n = $this->createStub(type: IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->frames = new ChatRefusalFrame(l10n: $l10n);
	}//end setUp()

	/**
	 * A refused attachment passes its own sentence through unchanged.
	 *
	 * @return void
	 */
	public function testARefusedAttachmentKeepsItsOwnSentence(): void {
		$frame = $this->frames->forCause(cause: new AttachmentRefusedException(message: 'This file type cannot be attached.'));

		$this->assertSame(expected: ['code' => 'attachment_refused', 'message' => 'This file type cannot be attached.'], actual: $frame);
	}//end testARefusedAttachmentKeepsItsOwnSentence()

	/**
	 * A refused pinned credential gets its code and a sentence that names no provider.
	 *
	 * @return void
	 */
	public function testARefusedPinnedCredentialNamesNoProvider(): void {
		$frame = $this->frames->forCause(cause: new PinnedCredentialRefusedException(provider: 'secret-provider'));

		$this->assertSame(expected: 'pinned_credential_refused', actual: $frame['code']);
		$this->assertSame(expected: 'The credential pinned to this agent cannot be used for this run.', actual: $frame['message']);
		$this->assertStringNotContainsString(needle: 'secret-provider', haystack: $frame['message']);
	}//end testARefusedPinnedCredentialNamesNoProvider()

	/**
	 * A switched-off agent gets its own code and sentence.
	 *
	 * @return void
	 */
	public function testASwitchedOffAgentGetsItsFrame(): void {
		$this->assertSame(
			expected: ['code' => 'agent_switched_off', 'message' => 'This agent is switched off.'],
			actual: $this->frames->forCause(cause: new AgentSwitchedOffException())
		);
	}//end testASwitchedOffAgentGetsItsFrame()

	/**
	 * A scope that cannot be opened and a malformed scope get different codes and sentences.
	 *
	 * @return void
	 */
	public function testAScopeRefusalSaysWhetherItWasNotFoundOrMalformed(): void {
		$this->assertSame(
			expected: ['code' => 'scope_not_found', 'message' => 'The document or folder this question is about cannot be opened.'],
			actual: $this->frames->forCause(cause: new TurnScopeException(status: 404))
		);
		$this->assertSame(
			expected: [
				'code'    => 'scope_invalid',
				'message' => 'This question names its document or folder in a way hermiq does not understand.',
			],
			actual: $this->frames->forCause(cause: new TurnScopeException(status: 400))
		);
	}//end testAScopeRefusalSaysWhetherItWasNotFoundOrMalformed()

	/**
	 * A required literacy course sends the person to the course page.
	 *
	 * @return void
	 */
	public function testARequiredCourseCarriesTheCourseUrl(): void {
		$this->assertSame(
			expected: [
				'code'      => 'ai_literacy_required',
				'message'   => 'Finish the short course Working with AI first.',
				'courseUrl' => '/apps/hermiq/ai-literacy',
			],
			actual: $this->frames->forCause(cause: new LiteracyRequiredException())
		);
	}//end testARequiredCourseCarriesTheCourseUrl()

	/**
	 * A data-use refusal explains the rule and leaves the step text, organisation and provider out.
	 *
	 * @return void
	 */
	public function testADataUseRefusalExplainsTheRuleWithoutTheStepText(): void {
		$frame = $this->frames->forCause(
			cause: new DataUseViolationException(organisation: 'acme', provider: 'trains-on-data', dataUse: 'training')
		);

		$this->assertSame(expected: 'data_use_refused', actual: $frame['code']);
		$this->assertSame(
			expected: 'This assistant cannot answer: your organisation only allows AI providers that never train on its data.',
			actual: $frame['message']
		);
		$this->assertArrayNotHasKey(key: 'courseUrl', array: $frame);
		$this->assertStringNotContainsString(needle: 'trains-on-data', haystack: $frame['message']);
	}//end testADataUseRefusalExplainsTheRuleWithoutTheStepText()

	/**
	 * Any other failure gets no frame, so the caller keeps masking it.
	 *
	 * @return void
	 */
	public function testAnyOtherFailureGetsNoFrame(): void {
		$this->assertNull(actual: $this->frames->forCause(cause: new RuntimeException(message: 'database password in here')));
	}//end testAnyOtherFailureGetsNoFrame()
}//end class
