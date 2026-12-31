<?php

/**
 * Hermiq Web Research Settings Controller.
 *
 * Admin surface over the `hermiq.webResearch` IAppConfig key: the search backend
 * (endpoint, provider shape, field mapping), the optional broker credential, and the
 * `web.fetch` egress-governance knobs (allowlist, denylist, insecure-HTTP opt-in, size
 * cap, timeout). Mirrors `LlmSettingsController` exactly (same
 * `#[AuthorizedAdminSetting]` guard, same masked-read / blank-credential-preserving
 * PATCH shape) — with ONE deliberate difference: the raw `searchCredentialId` is never
 * echoed back at all (only the derived `searchCredentialConfigured` boolean), per this
 * change's stricter "never the raw credential id or key" acceptance criterion.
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
 * @spec openspec/specs/web-research-tool/spec.md#requirement-pluggable-admin-configured-search-backend
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller\Settings;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ConnectionReporterInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchSettingsHandlerInterface;
use OCA\Hermiq\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Read + patch the Hermiq web-research configuration.
 *
 * @spec openspec/specs/web-research-tool/spec.md#requirement-pluggable-admin-configured-search-backend
 *
 * @psalm-api Called by Nextcloud's router, so psalm sees no caller of its public methods.
 */
class WebResearchSettingsController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request.
	 * @param WebResearchSettingsHandlerInterface $settingsHandler Reads/writes `hermiq.webResearch`.
	 * @param LoggerInterface $logger Logger.
	 * @param ConnectionReporterInterface|null $connectionReporter Reports the saved search backend to integriq's
	 *                                                   connection registry; null when built by hand in a test.
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly WebResearchSettingsHandlerInterface $settingsHandler,
		private readonly LoggerInterface $logger,
		private readonly ?ConnectionReporterInterface $connectionReporter = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * Read the current web-research configuration, with the credential masked.
	 *
	 * @return JSONResponse The config, with `searchCredentialId` replaced by a
	 *                      `searchCredentialConfigured` boolean.
	 *
	 * @spec openspec/specs/web-research-tool/spec.md#requirement-pluggable-admin-configured-search-backend
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function get(): JSONResponse {
		try {
			$config = $this->settingsHandler->getWebResearchSettingsOnly();
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[WebResearchSettingsController] Failed to read hermiq.webResearch config',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return new JSONResponse(['error' => 'Failed to read web-research configuration'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse($this->maskCredential(config: $config));
	}//end get()

	/**
	 * Update the web-research configuration (PATCH/merge semantics).
	 *
	 * @return JSONResponse The merged, persisted (masked) configuration, or 422 on an
	 *                      unsupported search provider.
	 *
	 * @spec openspec/specs/web-research-tool/spec.md#requirement-pluggable-admin-configured-search-backend
	 * @spec openspec/specs/app-connections/spec.md#requirement-hermiq-reports-what-only-it-can-observe-req-hermiq-conn-003
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function update(): JSONResponse {
		$data = $this->requestedPatch();

		$refusal = $this->providerRefusal(data: $data);
		if ($refusal !== null) {
			return $refusal;
		}

		$data = $this->dropBlankSearchCredential(data: $data);

		try {
			$merged = $this->settingsHandler->updateWebResearchSettingsOnly($data);
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[WebResearchSettingsController] Failed to persist hermiq.webResearch config',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return new JSONResponse(['error' => 'Failed to save web-research configuration'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		// Tell integriq what the saved backend means for the web search row. A failed
		// save above reports nothing.
		$this->reportSearchBackend(config: $merged);

		return new JSONResponse(
			[
				'success' => true,
				'config' => $this->maskCredential(config: $merged),
			]
		);

	}//end update()

	/**
	 * The requested patch: the `webResearch` object, or the whole flat request body
	 * without its route.
	 *
	 * @return array<string, mixed>
	 */
	private function requestedPatch(): array {
		$data = $this->request->getParam('webResearch');
		if (is_array($data) === false) {
			// Accept a flat body too (the whole request as the patch).
			$data = $this->request->getParams();
			unset($data['_route']);
		}

		return $data;
	}//end requestedPatch()

	/**
	 * The 422 for a search provider this instance does not support, or null.
	 *
	 * @param array<string, mixed> $data The requested patch.
	 *
	 * @return JSONResponse|null
	 */
	private function providerRefusal(array $data): ?JSONResponse {
		$provider = $data['searchProvider'] ?? null;
		if ($provider === null
			|| in_array($provider, WebResearchSettingsHandlerInterface::ALLOWED_SEARCH_PROVIDERS, true) === true
		) {
			return null;
		}

		return new JSONResponse(
			[
				'error' => 'Unsupported search provider',
				'allowed' => WebResearchSettingsHandlerInterface::ALLOWED_SEARCH_PROVIDERS,
			],
			Http::STATUS_UNPROCESSABLE_ENTITY
		);
	}//end providerRefusal()

	/**
	 * Report the `web-search` connection row for a saved configuration.
	 *
	 * An empty provider or endpoint is off, not mocked: `web.search` answers
	 * `search_unavailable`. So the row reads Not configured, never Simulated
	 * (adopt-connection-registry design D3). The message names the endpoint host
	 * only, because the full endpoint may carry a key in its query string.
	 *
	 * @param array<string, mixed> $config The merged `webResearch` configuration.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-connections/spec.md#requirement-hermiq-reports-what-only-it-can-observe-req-hermiq-conn-003
	 */
	private function reportSearchBackend(array $config): void {
		if ($this->connectionReporter === null) {
			return;
		}

		$provider = (string)($config['searchProvider'] ?? '');
		$endpoint = trim((string)($config['searchEndpoint'] ?? ''));
		$status   = 'unconfigured';
		$message  = 'No search provider or endpoint is set, so web search answers search_unavailable.';
		if ($provider !== '' && $endpoint !== '') {
			$status  = 'configured';
			$message = 'Searches go to ' . self::backendLabel(provider: $provider, endpoint: $endpoint) . '. Saved, not tested.';
		}

		$this->connectionReporter->report(key: 'web-search', status: $status, message: $message);
	}//end reportSearchBackend()

	/**
	 * The search backend as people read it, naming the endpoint's host only.
	 *
	 * @param string $provider The search provider.
	 * @param string $endpoint The endpoint, which may carry a key in its query string.
	 *
	 * @return string For example "SearXNG at search.example.org".
	 */
	private static function backendLabel(string $provider, string $endpoint): string {
		$backend = 'a JSON search API';
		if ($provider === 'searxng') {
			$backend = 'SearXNG';
		}

		$host = parse_url($endpoint, PHP_URL_HOST);
		if (is_string($host) === true && $host !== '') {
			$backend .= ' at ' . $host;
		}

		return $backend;
	}//end backendLabel()

	/**
	 * Replace the raw credential reference with a derived boolean before the config
	 * ever reaches the browser — stricter than `LlmSettingsController::maskCredentials()`
	 * (which returns the credential id in the clear): this endpoint's acceptance
	 * criterion is "never the raw credential id or key".
	 *
	 * @param array<string, mixed> $config The full `hermiq.webResearch` config.
	 *
	 * @return array<string, mixed> The config with `searchCredentialId` replaced.
	 */
	private function maskCredential(array $config): array {
		$credentialId = trim((string)($config['searchCredentialId'] ?? ''));
		$config['searchCredentialConfigured'] = ($credentialId !== '');
		unset($config['searchCredentialId']);

		return $config;
	}//end maskCredential()

	/**
	 * Drop an explicitly-blank `searchCredentialId` so submitting an unedited form
	 * never clears the selected credential (mirrors
	 * `LlmSettingsController::dropBlankCredentials()`).
	 *
	 * @param array<string, mixed> $data The incoming patch.
	 *
	 * @return array<string, mixed> The sanitised patch.
	 */
	private function dropBlankSearchCredential(array $data): array {
		if (isset($data['searchCredentialId']) === true && $data['searchCredentialId'] === '') {
			unset($data['searchCredentialId']);
		}

		return $data;
	}//end dropBlankSearchCredential()
}//end class
