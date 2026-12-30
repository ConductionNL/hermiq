<?php

/**
 * Hermiq LLM Settings Controller.
 *
 * Minimal admin surface over the `hermiq.llm` IAppConfig key so an admin can
 * SELECT which chat provider Hermiq's background/non-interactive LLM work runs on
 * (SPECTR-NEXTCLOUD-PLAN.md §8 move 1). The backend of that move already shipped in
 * `agent-engine-port` (ProviderFactory's four drivers incl. `nextcloud`); this
 * controller is the read/patch endpoint that makes the choice reachable from the
 * Nextcloud admin panel instead of only `occ config:app:set`.
 *
 * Scope is deliberately narrow (plan move 1 "minimal"): read the config with every
 * credential masked to a boolean, and patch it with provider validation. OpenRegister's
 * heavier `test-chat` / `ollama-models` helper endpoints are intentionally NOT ported.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller\Settings;

use InvalidArgumentException;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\LlmSettingsHandlerInterface;
use OCA\Hermiq\Kernel\Contracts\ModelCapabilityRegistryInterface;
use OCA\Hermiq\Service\Connection\LlmConnectionReport;
use OCA\Hermiq\Service\Llm\InstanceModelDefaults;
use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use OCA\Hermiq\Service\Llm\NextcloudTaskClient;
use OCA\Hermiq\Service\Llm\ModelContextWindows;
use OCA\Hermiq\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Read + patch the Hermiq chat-provider configuration.
 *
 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-1
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) carried in with this batch's feature work; splitting it is
 * follow-up work, not part of this merge.
 *
 * @psalm-api Called by Nextcloud's router, so psalm sees no caller of its public methods.
 */
class LlmSettingsController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request.
	 * @param LlmSettingsHandlerInterface $settingsHandler Reads/writes `hermiq.llm`.
	 * @param LoggerInterface $logger Logger.
	 * @param ModelCapabilityRegistryInterface $modelCapabilities The declared native inputs per model.
	 * @param LlmConnectionReport|null $connectionReport Reports the saved provider to integriq's connection
	 *                                                  registry; null when built by hand in a test.
	 * @param NextcloudTaskClient|null $nextcloudAi Reports which Nextcloud AI task types have a
	 *                                              provider; null when built by hand in a test.
	 * @param IURLGenerator|null $urlGenerator Builds the link to Nextcloud's AI admin settings.
	 * @param ModelContextWindows|null $contextWindows The declared context window per model
	 *                                                 (chat-how-an-answer-came-about D4); null
	 *                                                 when built by hand in a test.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-a-model-that-reads-images-or-pdfs-natively-gets-them-natively-req-catt-004
	 */
	public function __construct(
		IRequest $request,
		private readonly LlmSettingsHandlerInterface $settingsHandler,
		private readonly LoggerInterface $logger,
		private readonly ModelCapabilityRegistryInterface $modelCapabilities,
		private readonly ?LlmConnectionReport $connectionReport = null,
		private readonly ?NextcloudTaskClient $nextcloudAi = null,
		private readonly ?IURLGenerator $urlGenerator = null,
		private readonly ?ModelContextWindows $contextWindows = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * Read the current LLM provider configuration, with credentials masked.
	 *
	 * Admin-only via the settings-panel guard (mirrors decidesk's SettingsController).
	 *
	 * @return JSONResponse The config, with every stored secret replaced by a boolean
	 *                      `*Set` flag so the raw key is never returned to the browser.
	 *
	 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-2
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-a-model-that-reads-images-or-pdfs-natively-gets-them-natively-req-catt-004
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function get(): JSONResponse {
		$config = $this->storedConfig();
		if ($config instanceof JSONResponse) {
			return $config;
		}

		$masked = $this->maskCredentials(config: $config);
		$masked['modelCapabilities'] = $this->modelCapabilities->all();
		$masked['effectiveChatProvider'] = (string)($config['chatProvider'] ?? '');
		if (trim($masked['effectiveChatProvider']) === '') {
			$masked['effectiveChatProvider'] = LlmSettingsHandler::DEFAULT_CHAT_PROVIDER;
		}
		$masked['nextcloudAi'] = $this->nextcloudAiStatus();
		$masked['modelContextWindows'] = ($this->contextWindows?->all() ?? []);

		return new JSONResponse($masked);
	}//end get()

	/**
	 * What the admin page shows about Nextcloud AI: per consumed task type whether a
	 * provider serves it, the admin message, and the link to Nextcloud's AI settings.
	 *
	 * @return array{taskTypes: array<string, mixed>, adminMessage: string, settingsUrl: string}
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-5-1
	 */
	private function nextcloudAiStatus(): array {
		$settingsUrl = '';
		if ($this->urlGenerator !== null) {
			$settingsUrl = $this->urlGenerator->linkToRoute('settings.AdminSettings.index', ['section' => 'ai']);
		}

		return [
			'taskTypes' => ($this->nextcloudAi?->availability() ?? []),
			'adminMessage' => ($this->nextcloudAi?->adminMessage() ?? NextcloudTaskClient::ADMIN_MESSAGE),
			'settingsUrl' => $settingsUrl,
		];
	}//end nextcloudAiStatus()

	/**
	 * Update the LLM provider configuration (PATCH/merge semantics).
	 *
	 * Validates the selected provider against the allowed set and drops blank
	 * credential strings so an unedited masked field never wipes a stored key.
	 *
	 * @return JSONResponse The merged, persisted (masked) configuration, or 422 on
	 *                      an unsupported provider.
	 *
	 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-3
	 * @spec openspec/specs/app-connections/spec.md#requirement-hermiq-reports-what-only-it-can-observe-req-hermiq-conn-003
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-a-model-that-reads-images-or-pdfs-natively-gets-them-natively-req-catt-004
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function update(): JSONResponse {
		$data = $this->readPatch();
		$refusal = $this->refusalFor(data: $data);
		if ($refusal !== null) {
			return $refusal;
		}

		$data = $this->withModelDefaults(data: $data);
		if ($data instanceof JSONResponse) {
			return $data;
		}

		// Declared native inputs per model live in their own key
		// (`hermiq.modelCapabilities`), never in the llm blob. Validated before
		// anything is saved, written only after the llm save succeeded.
		$capabilities = $this->declaredCapabilities(data: $data);
		if ($capabilities instanceof JSONResponse) {
			return $capabilities;
		}

		unset($data['modelCapabilities']);

		// The declared context windows (chat-how-an-answer-came-about D4) live in their
		// own key too, validated before and written after the llm save, like the capabilities.
		$windows = $this->declaredContextWindows(data: $data);
		if ($windows instanceof JSONResponse) {
			return $windows;
		}

		unset($data['modelContextWindows']);

		$response = $this->save(patch: $this->dropBlankCredentials(data: $data), capabilities: $capabilities);
		return $this->withContextWindows(response: $response, windows: $windows);

	}//end update()

	/**
	 * The stored llm configuration, or the 500 answer when it cannot be read.
	 *
	 * @return array<string, mixed>|JSONResponse
	 *
	 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-2
	 */
	private function storedConfig(): array|JSONResponse {
		try {
			return $this->settingsHandler->getLLMSettingsOnly();
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[LlmSettingsController] Failed to read hermiq.llm config',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return new JSONResponse(['error' => 'Failed to read LLM configuration'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}//end storedConfig()

	/**
	 * The patch with its `modelDefaults` validated against the configuration it is
	 * saved into (the stored one with the patch over it), or the 422 answer.
	 *
	 * @param array<string, mixed> $data The llm patch.
	 *
	 * @return array<string, mixed>|JSONResponse
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 * @spec openspec/specs/model-ensemble/spec.md#requirement-the-instance-names-default-reference-models-req-mens-006
	 */
	private function withModelDefaults(array $data): array|JSONResponse {
		if (array_key_exists(InstanceModelDefaults::KEY, $data) === false) {
			return $data;
		}

		$stored = $this->storedConfig();
		if ($stored instanceof JSONResponse) {
			return $stored;
		}

		try {
			$config = array_replace_recursive($stored, $data);
			$data[InstanceModelDefaults::KEY] = (new InstanceModelDefaults())->normalise(raw: $data[InstanceModelDefaults::KEY], config: $config);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return $data;
	}//end withModelDefaults()

	/**
	 * The llm patch: the `llm` parameter, or the whole request without its route name.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-3
	 */
	private function readPatch(): array {
		$data = $this->request->getParam('llm');
		if (is_array($data) === true) {
			return $data;
		}

		// Accept a flat body too (the whole request as the llm patch).
		$data = $this->request->getParams();
		unset($data['_route']);

		return $data;

	}//end readPatch()

	/**
	 * Persist the patch, report it, write the declarations, and answer the masked result.
	 *
	 * @param array<string, mixed>             $patch        The validated llm patch.
	 * @param array<string, list<string>>|null $capabilities The declarations, or null when none were sent.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/app-connections/spec.md#requirement-hermiq-reports-what-only-it-can-observe-req-hermiq-conn-003
	 */
	private function save(array $patch, ?array $capabilities): JSONResponse {
		$merged = $this->persist(patch: $patch);
		if ($merged === null) {
			return new JSONResponse(['error' => 'Failed to save LLM configuration'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		// Tell integriq what the saved provider means for the AI provider and runner
		// rows. Never throws; a failed save above reports nothing.
		$this->connectionReport?->reportSaved(config: $merged);

		if ($capabilities !== null) {
			$this->modelCapabilities->declareMany(declarations: $capabilities);
		}

		return new JSONResponse(
			[
				'success' => true,
				'config' => $this->maskCredentials(config: $merged),
				'modelCapabilities' => $this->modelCapabilities->all(),
			]
		);

	}//end save()

	/**
	 * Merge the patch into the stored llm config, or log the failure.
	 *
	 * @param array<string, mixed> $patch The validated llm patch.
	 *
	 * @return array<string, mixed>|null The merged config, or null when the save failed.
	 *
	 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-3
	 */
	private function persist(array $patch): ?array {
		try {
			return $this->settingsHandler->updateLLMSettingsOnly($patch);
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[LlmSettingsController] Failed to persist hermiq.llm config',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return null;
		}

	}//end persist()

	/**
	 * The patch's declared context windows, validated; null when the patch names none.
	 *
	 * @param array<string, mixed> $data The llm patch.
	 *
	 * @return array<string, int|null>|JSONResponse|null The declarations, or the 422 answer.
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
	 */
	private function declaredContextWindows(array $data): array|JSONResponse|null {
		if ($this->contextWindows === null || array_key_exists('modelContextWindows', $data) === false) {
			return null;
		}

		try {
			return $this->contextWindows->normalizeDeclarations(declarations: (array)$data['modelContextWindows']);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}//end declaredContextWindows()

	/**
	 * Write the declared context windows once the llm save succeeded, and add every
	 * declared window to the answer.
	 *
	 * @param JSONResponse                  $response The save's answer.
	 * @param array<string, int|null>|null  $windows  The declarations, or null when none were sent.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
	 */
	private function withContextWindows(JSONResponse $response, ?array $windows): JSONResponse {
		if ($this->contextWindows === null || $response->getStatus() !== Http::STATUS_OK) {
			return $response;
		}

		if ($windows !== null) {
			$this->contextWindows->declareMany(declarations: $windows);
		}

		$data = (array)$response->getData();
		$data['modelContextWindows'] = $this->contextWindows->all();
		$response->setData($data);

		return $response;
	}//end withContextWindows()

	/**
	 * The patch's declared model capabilities, normalised; null when the patch names none.
	 *
	 * @param array<string, mixed> $data The llm patch.
	 *
	 * @return array<string, list<string>>|JSONResponse|null The declarations, or the 422 answer.
	 *
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-a-model-that-reads-images-or-pdfs-natively-gets-them-natively-req-catt-004
	 */
	private function declaredCapabilities(array $data): array|JSONResponse|null {
		if (array_key_exists('modelCapabilities', $data) === false) {
			return null;
		}

		try {
			return $this->modelCapabilities->normalizeDeclarations(
				declarations: (array)$data['modelCapabilities']
			);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}//end declaredCapabilities()

	/**
	 * The refusal for a patch hermiq never saves, or null when it may be saved.
	 *
	 * An unsupported chat provider, and an Anthropic subscription (OAuth) set at
	 * organisation scope, are refused before anything is written.
	 *
	 * @param array<string, mixed> $data The llm patch.
	 *
	 * @return JSONResponse|null The 422 answer, or null.
	 *
	 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-1-3
	 */
	private function refusalFor(array $data): ?JSONResponse {
		$provider = $data['chatProvider'] ?? null;
		if ($provider !== null
			&& in_array($provider, LlmSettingsHandlerInterface::ALLOWED_CHAT_PROVIDERS, true) === false
		) {
			return new JSONResponse(
				[
					'error' => 'Unsupported chat provider',
					'allowed' => LlmSettingsHandlerInterface::ALLOWED_CHAT_PROVIDERS,
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		// Anthropic credential scope: a Claude Max / Pro subscription (authMode: oauth) is
		// personal-only per the Anthropic Terms of Service — it may only be a personal token
		// in personal settings, never an organisation-wide credential serving other users.
		// Refuse oauth at organisation scope. An API key (authMode: api_key) may be either
		// scope. See anthropic-agent-provider spec.
		$anthropic = $data['anthropicConfig'] ?? [];
		if (is_array($anthropic) === true
			&& ($anthropic['authMode'] ?? '') === 'oauth'
			&& ($anthropic['scope'] ?? 'organisation') === 'organisation'
		) {
			return new JSONResponse(
				[
					'error' => 'A Claude Max/Pro subscription (OAuth) may only be set as a personal token in '
						. 'personal settings, never as an organisation credential (per the Anthropic Terms of Service).',
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		return null;
	}//end refusalFor()

	/**
	 * Strip any secret from the config before it reaches the browser.
	 *
	 * There is no longer a stored key to mask: `credentialId` is a broker credential UUID,
	 * and the secret behind it lives in the vault. It is therefore returned in the clear —
	 * the settings UI needs it back to show which credential is selected.
	 *
	 * The `*Set` booleans are kept (now derived from the credential) so an older frontend
	 * that still reads them keeps working, and a stray `apiKey` from a legacy config blob
	 * is stripped defensively so it can never be echoed back.
	 *
	 * @param array $config The full `hermiq.llm` config.
	 *
	 * @return array The config with any legacy `apiKey` removed.
	 */
	private function maskCredentials(array $config): array {
		$oaiCredential = $config['openaiConfig']['credentialId'] ?? '';
		$fwCredential = $config['fireworksConfig']['credentialId'] ?? '';
		$antCredential = $config['anthropicConfig']['credentialId'] ?? '';

		$config['openaiApiKeySet'] = ($oaiCredential !== '');
		$config['fireworksApiKeySet'] = ($fwCredential !== '');
		$config['anthropicApiKeySet'] = ($antCredential !== '');

		// Defensive: a config blob written before this release still carries a cleartext
		// apiKey until the repair step runs. It must never be echoed to the browser.
		unset($config['openaiConfig']['apiKey'], $config['fireworksConfig']['apiKey'], $config['anthropicConfig']['apiKey']);

		return $config;
	}//end maskCredentials()

	/**
	 * Drop fields from the patch that must not be written.
	 *
	 * A blank `credentialId` is dropped so submitting an unedited form never clears the
	 * selected credential. A submitted `apiKey` is dropped outright — Hermiq does not hold
	 * LLM keys any more, and a client that still sends one must not have it persisted.
	 *
	 * @param array $data The incoming patch.
	 *
	 * @return array The sanitised patch.
	 */
	private function dropBlankCredentials(array $data): array {
		foreach (['openaiConfig', 'fireworksConfig', 'anthropicConfig', 'openaiCompatibleConfig'] as $block) {
			if (isset($data[$block]['credentialId']) === true && $data[$block]['credentialId'] === '') {
				unset($data[$block]['credentialId']);
			}

			if (isset($data[$block]['apiKey']) === true) {
				$this->logger->warning(
					'[Hermiq] A retired LLM apiKey was submitted and ignored. '
					. 'LLM keys live in the credential broker now; set `credentialId` instead.',
					['block' => $block]
				);
				unset($data[$block]['apiKey']);
			}
		}

		return $data;
	}//end dropBlankCredentials()
}//end class
