<?php

/**
 * Unit tests for ChatDriverInputs.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ChatDriverInputs;
use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * The chat driver reads an agent's overrides and a turn's references from the run; a value of
 * the wrong type reads as unset rather than as a setting.
 *
 * @covers \OCA\Hermiq\Service\Engine\ChatDriverInputs
 */
final class ChatDriverInputsTest extends TestCase {

	/**
	 * A run, optionally bound to an agent with the given payload.
	 *
	 * @param array<string, mixed>|null $agent The agent's payload, or null for no agent.
	 *
	 * @return ResponseTurnRun
	 */
	private static function turn(?array $agent): ResponseTurnRun {
		$run = new ResponseTurnRun(userMessage: 'hi', context: []);
		if ($agent !== null) {
			$entity = new ObjectEntity();
			$entity->setObject($agent);
			$entity->setOrganisation('org-1');
			$run->agent = $entity;
		}

		return $run;
	}//end turn()

	/**
	 * Without an agent nothing is overridden and no organisation is checked.
	 *
	 * @return void
	 */
	public function testAnAgentlessTurnOverridesNothing(): void {
		$inputs = new ChatDriverInputs(run: self::turn(null));

		$this->assertNull($inputs->model());
		$this->assertNull($inputs->temperature());
		$this->assertNull($inputs->maxTokens());
		$this->assertNull($inputs->organisation());
		$this->assertNull($inputs->aiFeature());
		$this->assertSame([], $inputs->credentialIds());
	}//end testAnAgentlessTurnOverridesNothing()

	/**
	 * The model is the agent's string, and anything else is no override.
	 *
	 * @return void
	 */
	public function testTheModelIsOnlyAString(): void {
		$this->assertSame('gpt-x', (new ChatDriverInputs(run: self::turn(['model' => 'gpt-x'])))->model());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['model' => 5])))->model());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['model' => null])))->model());
	}//end testTheModelIsOnlyAString()

	/**
	 * Numeric temperatures, strings included, become floats; zero is a real setting.
	 *
	 * @return void
	 */
	public function testTheTemperatureIsAnyNumber(): void {
		$this->assertSame(0.7, (new ChatDriverInputs(run: self::turn(['temperature' => '0.7'])))->temperature());
		$this->assertSame(0.0, (new ChatDriverInputs(run: self::turn(['temperature' => 0])))->temperature());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['temperature' => 'warm'])))->temperature());
		$this->assertNull((new ChatDriverInputs(run: self::turn([])))->temperature());
	}//end testTheTemperatureIsAnyNumber()

	/**
	 * A non-positive or non-numeric ceiling reads as unset, not as no tokens.
	 *
	 * @return void
	 */
	public function testANonPositiveCeilingIsUnset(): void {
		$this->assertSame(512, (new ChatDriverInputs(run: self::turn(['maxTokens' => '512'])))->maxTokens());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['maxTokens' => 0])))->maxTokens());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['maxTokens' => -5])))->maxTokens());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['maxTokens' => 'many'])))->maxTokens());
	}//end testANonPositiveCeilingIsUnset()

	/**
	 * The organisation is the agent's own, and an agent with none answers an empty string, not null.
	 *
	 * @return void
	 */
	public function testTheOrganisationIsTheAgents(): void {
		$this->assertSame('org-1', (new ChatDriverInputs(run: self::turn([])))->organisation());

		$run = self::turn([]);
		$run->agent->setOrganisation(null);
		$this->assertSame('', (new ChatDriverInputs(run: $run))->organisation());
	}//end testTheOrganisationIsTheAgents()

	/**
	 * The AI feature is the agent's non-blank string.
	 *
	 * @return void
	 */
	public function testABlankAiFeatureIsNone(): void {
		$this->assertSame('summaries', (new ChatDriverInputs(run: self::turn(['aiFeature' => 'summaries'])))->aiFeature());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['aiFeature' => '  '])))->aiFeature());
		$this->assertNull((new ChatDriverInputs(run: self::turn(['aiFeature' => 3])))->aiFeature());
	}//end testABlankAiFeatureIsNone()

	/**
	 * The document is the first of fileId, documentId and objectId that holds a non-blank scalar, trimmed.
	 *
	 * @return void
	 */
	public function testTheDocumentIsTheFirstReferenceTheContextNames(): void {
		$run = self::turn(null);
		$run->cnAiContext = ['objectId' => 'o-1', 'documentId' => ' d-1 ', 'fileId' => '  '];
		$this->assertSame('d-1', (new ChatDriverInputs(run: $run))->documentReference());

		$run->cnAiContext = ['fileId' => 42, 'objectId' => 'o-1'];
		$this->assertSame('42', (new ChatDriverInputs(run: $run))->documentReference());

		$run->cnAiContext = ['fileId' => ['nested'], 'objectId' => 'o-1'];
		$this->assertSame('o-1', (new ChatDriverInputs(run: $run))->documentReference());

		$run->cnAiContext = [];
		$this->assertNull((new ChatDriverInputs(run: $run))->documentReference());
	}//end testTheDocumentIsTheFirstReferenceTheContextNames()

	/**
	 * The credential pins are the agent's, and none without an agent.
	 *
	 * @return void
	 */
	public function testCredentialPinsComeFromTheAgent(): void {
		$pins = ['openai' => 'cred-1'];
		$this->assertSame($pins, (new ChatDriverInputs(run: self::turn(['credentialIds' => $pins])))->credentialIds());
		$this->assertSame([], (new ChatDriverInputs(run: self::turn([])))->credentialIds());
	}//end testCredentialPinsComeFromTheAgent()

	/**
	 * Each attachment yields its file id, an empty string when it has none, in order.
	 *
	 * @return void
	 */
	public function testEveryAttachmentYieldsItsFileId(): void {
		$run = self::turn(null);
		$run->attachments = [['fileId' => 7], ['name' => 'no id'], ['fileId' => 'f-9']];

		$this->assertSame(['7', '', 'f-9'], (new ChatDriverInputs(run: $run))->attachmentReferences());
	}//end testEveryAttachmentYieldsItsFileId()
}//end class
