<?php

/**
 * Unit tests for ChatHealthController (agent-engine-port).
 *
 * The probe reports 200 {status:ok} when a chat provider is configured in
 * `hermiq.llm` and 200 {status:unconfigured, capabilities:[]} when none is: an
 * unconfigured app is healthy, and a 5xx would trip every co-installed app's
 * no-5xx e2e guard. Only a failing config read, the app itself being broken,
 * is 503 {status:config_error}.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ChatHealthController;
use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use OCA\Hermiq\Service\Llm\NextcloudTaskClient;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the agent-engine-port ChatHealthController.
 *
 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
 */
class ChatHealthControllerTest extends TestCase {

	/**
	 * Build the controller with the given LLM settings handler.
	 *
	 * @param LlmSettingsHandler $llmSettings The settings handler mock.
	 *
	 * @return ChatHealthController
	 */
	private function controller(LlmSettingsHandler $llmSettings, ?NextcloudTaskClient $nextcloudAi = null): ChatHealthController {
		return new ChatHealthController(
			$this->createMock(IRequest::class),
			$llmSettings,
			$this->createMock(LoggerInterface::class),
			$nextcloudAi
		);

	}//end controller()

	/**
	 * A configured chat provider yields 200 {status:ok, capabilities:[chat,stream]}.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testHealthOkWhenProviderConfigured(): void {
		$llmSettings = $this->createMock(LlmSettingsHandler::class);
		$llmSettings->method('getLLMSettingsOnly')->willReturn(['chatProvider' => 'ollama']);

		$response = $this->controller($llmSettings)->health();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('ok', $response->getData()['status']);
		$this->assertSame(['chat', 'stream'], $response->getData()['capabilities']);

	}//end testHealthOkWhenProviderConfigured()

	/**
	 * No configured chat provider yields 200 {status:unconfigured}: healthy,
	 * not broken. The empty capability list is what tells a consumer there is
	 * no chat to offer; the HTTP code no longer carries that decision.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testHealthUnconfiguredIsStillHealthy(): void {
		$llmSettings = $this->createMock(LlmSettingsHandler::class);
		$llmSettings->method('getLLMSettingsOnly')->willReturn(['chatProvider' => null]);

		$response = $this->controller($llmSettings)->health();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('unconfigured', $response->getData()['status']);
		$this->assertFalse($response->getData()['configured']);
		$this->assertSame([], $response->getData()['capabilities']);

	}//end testHealthUnconfiguredIsStillHealthy()

	/**
	 * The answer holds no credential or endpoint, whether chat is configured or not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/observability/spec.md#requirement-chat-reports-whether-its-model-provider-is-ready-req-spcov-012
	 */
	public function testHealthAnswerHoldsNoSecret(): void {
		foreach (['ollama', null] as $provider) {
			$llmSettings = $this->createMock(LlmSettingsHandler::class);
			$llmSettings->method('getLLMSettingsOnly')->willReturn(
				['chatProvider' => $provider, 'apiKey' => 'sk-secret-key', 'url' => 'https://llm.internal.example/v1']
			);

			$json = (string)json_encode($this->controller($llmSettings)->health()->getData());

			$this->assertStringNotContainsString('sk-secret-key', $json);
			$this->assertStringNotContainsString('llm.internal.example', $json);
		}

	}//end testHealthAnswerHoldsNoSecret()

	/**
	 * With no hermiq-specific provider and a Nextcloud provider serving chat, hermiq is
	 * configured: it chats through Nextcloud AI (use-nextcloud-ai-settings). On the old code
	 * this answered unconfigured.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-3-2
	 */
	public function testHealthOkOnNextcloudAiWhenAProviderServesChat(): void {
		$llmSettings = $this->createMock(LlmSettingsHandler::class);
		$llmSettings->method('getLLMSettingsOnly')->willReturn(['chatProvider' => null]);
		$nextcloudAi = $this->createMock(NextcloudTaskClient::class);
		$nextcloudAi->method('isAvailable')->with('core:text2text:chat')->willReturn(true);

		$response = $this->controller($llmSettings, $nextcloudAi)->health();

		$this->assertSame('ok', $response->getData()['status']);
		$this->assertTrue($response->getData()['configured']);

	}//end testHealthOkOnNextcloudAiWhenAProviderServesChat()

	/**
	 * The answer holds no credential or endpoint of the provider, whichever way the probe ends.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/observability/spec.md#requirement-chat-reports-whether-its-model-provider-is-ready-req-spcov-012
	 */
	public function testNoAnswerHoldsAnyCredentialOrEndpoint(): void {
		$secrets = ['sk-secret-key-123', 'https://llm.internal.example/v1'];
		$settings = ['chatProvider' => 'openai', 'apiKey' => $secrets[0], 'endpoint' => $secrets[1]];

		$configured = $this->createMock(LlmSettingsHandler::class);
		$configured->method('getLLMSettingsOnly')->willReturn($settings);
		$unconfigured = $this->createMock(LlmSettingsHandler::class);
		$unconfigured->method('getLLMSettingsOnly')->willReturn(['chatProvider' => null] + $settings);
		$failing = $this->createMock(LlmSettingsHandler::class);
		$failing->method('getLLMSettingsOnly')->willThrowException(new RuntimeException('cannot reach '.$secrets[1].' with '.$secrets[0]));

		$answers = [
			$this->controller(llmSettings: $configured)->health(),
			$this->controller(llmSettings: $unconfigured)->health(),
			$this->controller(llmSettings: $failing)->health(),
		];

		$statuses = array_map(callback: static fn ($r) => $r->getData()['status'], array: $answers);
		$this->assertSame(expected: ['ok', 'unconfigured', 'config_error'], actual: $statuses);
		foreach ($answers as $answer) {
			$body = json_encode(value: $answer->getData(), flags: JSON_THROW_ON_ERROR);
			foreach ($secrets as $secret) {
				$this->assertStringNotContainsString(needle: $secret, haystack: $body);
			}
		}

	}//end testNoAnswerHoldsAnyCredentialOrEndpoint()

	/**
	 * A failing config read yields 503 {status:config_error}, not no_provider.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testHealthConfigErrorWhenSettingsReadFails(): void {
		$llmSettings = $this->createMock(LlmSettingsHandler::class);
		$llmSettings->method('getLLMSettingsOnly')->willThrowException(new RuntimeException('boom'));

		$response = $this->controller($llmSettings)->health();

		$this->assertSame(503, $response->getStatus());
		$this->assertSame('config_error', $response->getData()['status']);

	}//end testHealthConfigErrorWhenSettingsReadFails()
}//end class
