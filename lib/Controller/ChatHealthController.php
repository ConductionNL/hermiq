<?php

/**
 * Hermiq ChatHealthController.
 *
 * Lightweight health probe for the in-app AI chat backend, ported route-for-route
 * from OpenRegister's ChatHealthController (agent-engine-port). Allows the
 * nextcloud-vue AI companion widget to detect at mount time whether the chat
 * backend is configured and reachable — without requiring a Nextcloud session
 * (PublicPage). Provider configuration is read from the `hermiq.llm` app-config
 * key via LlmSettingsHandler (the ported equivalent of OR's SettingsService
 * LLM read).
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\LlmSettingsHandlerInterface;
use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use OCA\Hermiq\Service\Llm\NextcloudTaskClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Provides GET /api/chat/health, an unauthenticated endpoint the nextcloud-vue
 * widget probes once at mount time to decide whether to render the AI companion
 * button. Returns HTTP 200 + {status:"ok",capabilities:["chat","stream"]} when at
 * least one LLM chat provider is configured; HTTP 200 + {status:"unconfigured",
 * capabilities:[]} when none is, because an unconfigured app is healthy, and a
 * 5xx here trips every co-installed app's no-5xx e2e guard; HTTP 503 +
 * {status:"config_error"} when the config read itself fails, which IS the app
 * being broken.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 *
 * @psalm-api Called by Nextcloud's router, so psalm sees no caller of its public methods.
 */
class ChatHealthController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request object.
	 * @param LlmSettingsHandlerInterface $llmSettings Reads the `hermiq.llm` provider configuration.
	 * @param LoggerInterface $logger PSR-3 logger for surfacing config errors.
	 * @param NextcloudTaskClient|null $nextcloudAi Answers whether Nextcloud AI can chat;
	 *                                              null when built by hand in a test.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function __construct(
		IRequest $request,
		private readonly LlmSettingsHandlerInterface $llmSettings,
		private readonly LoggerInterface $logger,
		private readonly ?NextcloudTaskClient $nextcloudAi = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Health probe for the AI chat backend.
	 *
	 * Answers 200 whenever the app itself is healthy. A missing chat provider
	 * is a configuration state, not an outage: it answers 200 with
	 * `status: unconfigured` and an empty capability list, so a consumer
	 * decides on the body, and a strict no-5xx guard on a co-installed app
	 * (the rig's dossiq KPI spec) does not fail on a fresh hermiq. Reserve
	 * 5xx for the app being broken: a failing config read stays 503
	 * `config_error`. Annotated as PublicPage so the widget can probe without
	 * authentication.
	 *
	 * The rate limit is deliberately generous: monitoring polls this on a short
	 * interval, and a ceiling that trips on a normal probe cadence turns the
	 * health check into the outage it was meant to detect.
	 *
	 * @return JSONResponse 200 or 503 JSON response.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * The rate limit below is deliberately generous: monitoring polls this on a
	 * short interval, and a ceiling that trips on a normal probe cadence turns
	 * the health check into the outage it was meant to detect.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-3-2
	 * @spec openspec/specs/observability/spec.md#REQ-SPCOV-012
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function health(): JSONResponse {
		try {
			return $this->probeResponse(configured: $this->chatIsConfigured());
		} catch (Throwable $e) {
			return $this->configError(error: $e);
		}
	}//end health()

	/**
	 * Whether a chat provider can answer.
	 *
	 * Use-nextcloud-ai-settings: no hermiq-specific provider means Nextcloud AI,
	 * which is only configured when a Nextcloud provider serves chat.
	 *
	 * @return bool True when a chat provider is configured and usable.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-3-2
	 */
	private function chatIsConfigured(): bool {
		$llmConfig    = $this->llmSettings->getLLMSettingsOnly();
		$chatProvider = trim((string)($llmConfig['chatProvider'] ?? ''));
		if ($chatProvider !== '' && $chatProvider !== LlmSettingsHandler::DEFAULT_CHAT_PROVIDER) {
			return true;
		}

		return $this->nextcloudAi?->isAvailable(taskTypeId: TextToTextChat::ID) === true;
	}//end chatIsConfigured()

	/**
	 * The 200 body of the probe: configured with capabilities, or unconfigured with none.
	 *
	 * @param bool $configured Whether a chat provider is configured.
	 *
	 * @return JSONResponse The 200 response.
	 *
	 * @spec openspec/specs/observability/spec.md#REQ-SPCOV-012
	 */
	private function probeResponse(bool $configured): JSONResponse {
		if ($configured === false) {
			return new JSONResponse(
				data: ['status' => 'unconfigured', 'configured' => false, 'capabilities' => []],
				statusCode: 200
			);
		}

		return new JSONResponse(
			data: ['status' => 'ok', 'configured' => true, 'capabilities' => ['chat', 'stream']],
			statusCode: 200
		);
	}//end probeResponse()

	/**
	 * Log a failing settings read and answer 503 `config_error`.
	 *
	 * @param Throwable $error The failure reading the LLM settings.
	 *
	 * @return JSONResponse The 503 response.
	 *
	 * @spec openspec/specs/observability/spec.md#REQ-SPCOV-012
	 */
	private function configError(Throwable $error): JSONResponse {
		$this->logger->warning(
			message: '[ChatHealthController] Health probe failed reading LLM settings',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'exception' => $error,
				'error' => $error->getMessage(),
			]
		);
		return new JSONResponse(data: ['status' => 'config_error'], statusCode: 503);
	}//end configError()
}//end class
