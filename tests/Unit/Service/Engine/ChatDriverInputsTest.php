<?php

/**
 * The chat-driver inputs of one turn: each one read from the run, with the value that means "unset".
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ChatDriverInputs;
use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * The inputs over a turn run with and without an agent.
 *
 * @covers \OCA\Hermiq\Service\Engine\ChatDriverInputs
 */
class ChatDriverInputsTest extends TestCase {
	/**
	 * The inputs of a turn whose agent holds the given data.
	 *
	 * @param array<string, mixed> $data         The agent's object data.
	 * @param string|null          $organisation The agent's organisation, or null for none.
	 *
	 * @return ChatDriverInputs
	 */
	private static function withAgent(array $data, ?string $organisation=null): ChatDriverInputs {
		$agent = new ObjectEntity();
		$agent->setObject($data);
		if ($organisation !== null) {
			$agent->setOrganisation($organisation);
		}

		$run        = new ResponseTurnRun(userMessage: 'hello', context: []);
		$run->agent = $agent;

		return new ChatDriverInputs(run: $run);
	}//end withAgent()

	/**
	 * The inputs of a turn with no agent bound.
	 *
	 * @return ChatDriverInputs
	 */
	private static function withoutAgent(): ChatDriverInputs {
		return new ChatDriverInputs(run: new ResponseTurnRun(userMessage: 'hello', context: []));
	}//end withoutAgent()

	/**
	 * The model is the agent's string; anything else is unset.
	 *
	 * @return void
	 */
	public function testTheModelIsTheAgentsStringOrNull(): void {
		$this->assertSame(expected: 'gpt-x', actual: self::withAgent(data: ['model' => 'gpt-x'])->model());
		$this->assertNull(actual: self::withAgent(data: ['model' => 42])->model());
		$this->assertNull(actual: self::withAgent(data: [])->model());
		$this->assertNull(actual: self::withoutAgent()->model());
	}//end testTheModelIsTheAgentsStringOrNull()

	/**
	 * The temperature is a float when numeric, including zero; otherwise unset.
	 *
	 * @return void
	 */
	public function testTheTemperatureIsAFloatWhenNumeric(): void {
		$this->assertSame(expected: 0.7, actual: self::withAgent(data: ['temperature' => '0.7'])->temperature());
		$this->assertSame(expected: 0.0, actual: self::withAgent(data: ['temperature' => 0])->temperature());
		$this->assertNull(actual: self::withAgent(data: ['temperature' => 'warm'])->temperature());
		$this->assertNull(actual: self::withAgent(data: [])->temperature());
	}//end testTheTemperatureIsAFloatWhenNumeric()

	/**
	 * A non-positive output ceiling is unset, not "no tokens".
	 *
	 * @return void
	 */
	public function testANonPositiveMaxTokensIsUnset(): void {
		$this->assertSame(expected: 2048, actual: self::withAgent(data: ['maxTokens' => '2048'])->maxTokens());
		$this->assertNull(actual: self::withAgent(data: ['maxTokens' => 0])->maxTokens());
		$this->assertNull(actual: self::withAgent(data: ['maxTokens' => -5])->maxTokens());
		$this->assertNull(actual: self::withAgent(data: ['maxTokens' => 'many'])->maxTokens());
		$this->assertNull(actual: self::withAgent(data: [])->maxTokens());
	}//end testANonPositiveMaxTokensIsUnset()

	/**
	 * The organisation is the agent's; with no agent it is null so the policy check is skipped.
	 *
	 * @return void
	 */
	public function testTheOrganisationIsTheAgentsAndNullWithoutAnAgent(): void {
		$this->assertSame(expected: 'org-1', actual: self::withAgent(data: [], organisation: 'org-1')->organisation());
		$this->assertSame(expected: '', actual: self::withAgent(data: [])->organisation());
		$this->assertNull(actual: self::withoutAgent()->organisation());
	}//end testTheOrganisationIsTheAgentsAndNullWithoutAnAgent()

	/**
	 * A blank AI feature is unset.
	 *
	 * @return void
	 */
	public function testABlankAiFeatureIsUnset(): void {
		$this->assertSame(expected: 'summarise', actual: self::withAgent(data: ['aiFeature' => 'summarise'])->aiFeature());
		$this->assertNull(actual: self::withAgent(data: ['aiFeature' => '   '])->aiFeature());
		$this->assertNull(actual: self::withAgent(data: ['aiFeature' => 7])->aiFeature());
		$this->assertNull(actual: self::withAgent(data: [])->aiFeature());
	}//end testABlankAiFeatureIsUnset()

	/**
	 * The document reference is the first non-blank of fileId, documentId and objectId, trimmed.
	 *
	 * @return void
	 */
	public function testTheDocumentReferenceIsTheFirstNonBlankKey(): void {
		$run = new ResponseTurnRun(userMessage: 'hello', context: []);

		$run->cnAiContext = ['fileId' => '  ', 'documentId' => ' d-9 ', 'objectId' => 'o-1'];
		$this->assertSame(expected: 'd-9', actual: (new ChatDriverInputs(run: $run))->documentReference());

		$run->cnAiContext = ['fileId' => 1234, 'objectId' => 'o-1'];
		$this->assertSame(expected: '1234', actual: (new ChatDriverInputs(run: $run))->documentReference());

		$run->cnAiContext = ['fileId' => ['nested'], 'objectId' => ''];
		$this->assertNull(actual: (new ChatDriverInputs(run: $run))->documentReference());

		$run->cnAiContext = [];
		$this->assertNull(actual: (new ChatDriverInputs(run: $run))->documentReference());
	}//end testTheDocumentReferenceIsTheFirstNonBlankKey()

	/**
	 * The credential pins are the agent's, as stored; none gives an empty list.
	 *
	 * @return void
	 */
	public function testTheCredentialIdsAreTheAgentsPins(): void {
		$this->assertSame(
			expected: ['openai' => 'c-1'],
			actual: self::withAgent(data: ['credentialIds' => ['openai' => 'c-1']])->credentialIds()
		);
		$this->assertSame(expected: [], actual: self::withAgent(data: [])->credentialIds());
		$this->assertSame(expected: [], actual: self::withoutAgent()->credentialIds());
	}//end testTheCredentialIdsAreTheAgentsPins()

	/**
	 * Each attachment gives its file id, an empty string when it has none.
	 *
	 * @return void
	 */
	public function testEachAttachmentGivesItsFileId(): void {
		$run              = new ResponseTurnRun(userMessage: 'hello', context: []);
		$run->attachments = [['fileId' => 'f-1'], ['name' => 'no id'], ['fileId' => 77]];

		$this->assertSame(expected: ['f-1', '', '77'], actual: (new ChatDriverInputs(run: $run))->attachmentReferences());
	}//end testEachAttachmentGivesItsFileId()
}//end class
