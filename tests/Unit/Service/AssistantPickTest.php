<?php

/**
 * Hermiq AssistantPick unit tests (companion: which agent answers in an app).
 *
 * The pick returns the first agent chosen as this app's assistant; otherwise it
 * falls back to the first agent of the app, then to the first accessible agent.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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
 * @spec openspec/specs/companion-everywhere/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\AssistantPick;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AssistantPick.
 */
class AssistantPickTest extends TestCase {

	/**
	 * An agent object.
	 *
	 * @param string               $uuid The agent uuid.
	 * @param array<string, mixed> $data The agent data.
	 *
	 * @return ObjectEntity
	 */
	private function agent(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);
		return $entity;
	}//end agent()

	/**
	 * The agent chosen for this app answers at once.
	 *
	 * @return void
	 */
	public function testTheChosenAssistantAnswersAtOnce(): void {
		$pick = new AssistantPick(appId: 'pipelinq');

		self::assertNull($pick->consider($this->agent('a-1', ['applicationSlug' => 'other'])));
		self::assertNull($pick->consider($this->agent('a-2', ['applicationSlug' => 'pipelinq'])));
		self::assertSame(
			'a-3',
			$pick->consider($this->agent('a-3', ['applicationSlug' => ' Pipelinq ', 'appAssistantFor' => 'PIPELINQ']))
		);
	}//end testTheChosenAssistantAnswersAtOnce()

	/**
	 * An agent chosen for another app, or belonging to another app, does not answer.
	 *
	 * @return void
	 */
	public function testAChoiceForAnotherAppDoesNotAnswer(): void {
		$pick = new AssistantPick(appId: 'pipelinq');

		self::assertNull($pick->consider($this->agent('a-1', ['applicationSlug' => 'decidiq', 'appAssistantFor' => 'pipelinq'])));
		self::assertNull($pick->consider($this->agent('a-2', ['applicationSlug' => 'pipelinq', 'appAssistantFor' => 'decidiq'])));
	}//end testAChoiceForAnotherAppDoesNotAnswer()

	/**
	 * The fallback prefers the first agent of the app over the first accessible one.
	 *
	 * @return void
	 */
	public function testFallbackPrefersTheFirstAgentOfTheApp(): void {
		$pick = new AssistantPick(appId: 'pipelinq');
		$pick->consider($this->agent('a-1', ['applicationSlug' => 'decidiq']));
		$pick->consider($this->agent('a-2', ['applicationSlug' => 'pipelinq']));
		$pick->consider($this->agent('a-3', ['applicationSlug' => 'pipelinq']));

		self::assertSame('a-2', $pick->fallback());
	}//end testFallbackPrefersTheFirstAgentOfTheApp()

	/**
	 * Without an agent of the app the first accessible agent is the fallback; none gives empty.
	 *
	 * @return void
	 */
	public function testFallbackIsTheFirstAccessibleAgent(): void {
		$empty = new AssistantPick(appId: 'pipelinq');
		self::assertSame('', $empty->fallback());

		$pick = new AssistantPick(appId: 'pipelinq');
		$pick->consider($this->agent('a-1', ['applicationSlug' => 'decidiq']));
		$pick->consider($this->agent('a-2', []));

		self::assertSame('a-1', $pick->fallback());
	}//end testFallbackIsTheFirstAccessibleAgent()

	/**
	 * Without an app context the first agent considered answers.
	 *
	 * @return void
	 */
	public function testWithoutAppContextTheFirstAgentAnswers(): void {
		$pick = new AssistantPick(appId: '');

		self::assertSame('a-1', $pick->consider($this->agent('a-1', ['applicationSlug' => 'decidiq'])));
	}//end testWithoutAppContextTheFirstAgentAnswers()
}//end class
