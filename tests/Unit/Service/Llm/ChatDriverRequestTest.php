<?php

/**
 * Unit tests for ChatDriverRequest.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-2-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\ChatDriverRequest;
use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which chat provider a request starts with, and what it starts without.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-2-1
 */
final class ChatDriverRequestTest extends TestCase {

	/**
	 * A provider saved in the configuration is the request's provider.
	 *
	 * @return void
	 */
	public function testAConfiguredProviderIsKept(): void {
		$request = new ChatDriverRequest(llmConfig: ['chatProvider' => 'openai'], organisation: 'org-1');

		$this->assertSame(expected: 'openai', actual: $request->chatProvider);
		$this->assertSame(expected: 'org-1', actual: $request->organisation);
		$this->assertSame(expected: ['chatProvider' => 'openai'], actual: $request->llmConfig);
	}//end testAConfiguredProviderIsKept()

	/**
	 * With no usable provider saved, the request runs on Nextcloud AI.
	 *
	 * @param array<string, mixed> $config The `hermiq.llm` configuration.
	 *
	 * @return void
	 */
	#[DataProvider('unusableProviders')]
	public function testAMissingOrBlankProviderFallsBackToTheInstanceDefault(array $config): void {
		$request = new ChatDriverRequest(llmConfig: $config, organisation: null);

		$this->assertSame(expected: LlmSettingsHandler::DEFAULT_CHAT_PROVIDER, actual: $request->chatProvider);
		$this->assertNull(actual: $request->organisation);
	}//end testAMissingOrBlankProviderFallsBackToTheInstanceDefault()

	/**
	 * Configurations that name no usable provider.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function unusableProviders(): array {
		return [
			'no key'      => [[]],
			'empty'       => [['chatProvider' => '']],
			'blank'       => [['chatProvider' => "  \t"]],
			'null'        => [['chatProvider' => null]],
			'not string'  => [['chatProvider' => 42]],
			'array value' => [['chatProvider' => ['openai']]],
		];
	}//end unusableProviders()

	/**
	 * A new request carries no overrides, no feature binding and no attachments.
	 *
	 * @return void
	 */
	public function testANewRequestStartsWithoutOverrides(): void {
		$request = new ChatDriverRequest(llmConfig: [], organisation: null);

		$this->assertNull(actual: $request->agentModel);
		$this->assertNull(actual: $request->agentTemperature);
		$this->assertNull(actual: $request->agentMaxTokens);
		$this->assertNull(actual: $request->aiFeature);
		$this->assertFalse(condition: $request->featureBound);
		$this->assertNull(actual: $request->documentReference);
		$this->assertNull(actual: $request->agentCredentialIds);
		$this->assertSame(expected: [], actual: $request->attachmentReferences);
		$this->assertNull(actual: $request->providerOverride);
		$this->assertNull(actual: $request->modelOverride);
	}//end testANewRequestStartsWithoutOverrides()
}//end class
