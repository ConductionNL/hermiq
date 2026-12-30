<?php

/**
 * Hermiq Settings Service
 *
 * Service for managing Hermiq application configuration and settings.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Hermiq\Service\Engine\VectorSearch;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for managing Hermiq application configuration and settings.
 *
 * @spec openspec/specs/settings-management/spec.md
 *
 * @psalm-api Reached through SettingsServiceInterface, so psalm sees no caller of its public methods.
 */
class SettingsService implements SettingsServiceInterface {

	/**
	 * Configuration keys managed by this service.
	 *
	 * @var array<string>
	 */
	private const CONFIG_KEYS = [
		'register',
	];

	/**
	 * Constructor for the SettingsService.
	 *
	 * @param IAppConfig $appConfig The app config interface
	 * @param IAppManager $appManager The app manager
	 * @param ContainerInterface $container The container
	 * @param IGroupManager $groupManager The group manager
	 * @param IUserSession $userSession The user session
	 * @param LoggerInterface $logger The logger
	 * @param VectorSearch|null $vectorSearch Which retrieval tier is live (vector-rag)
	 *
	 * @return void
	 */
	public function __construct(
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private ContainerInterface $container,
		private IGroupManager $groupManager,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private ?VectorSearch $vectorSearch = null,
	) {
	}//end __construct()

	/**
	 * Which retrieval tier semantic and hybrid RAG run on now, read-only (vector-rag).
	 *
	 * @return array{tier: string, reason: string}
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-4-1
	 */
	public function retrievalTier(): array {
		if ($this->vectorSearch === null) {
			return ['tier' => VectorSearch::TIER_KEYWORD, 'reason' => VectorSearch::REASON_NOT_PRESENT];
		}

		return $this->vectorSearch->tier();
	}//end retrievalTier()

	/**
	 * Check whether OpenRegister is installed and available.
	 *
	 * @return bool
	 *
	 * @spec exclude Trivial app-availability probe delegating to IAppManager; no behavioural spec.
	 */
	public function isOpenRegisterAvailable(): bool {
		return $this->appManager->isInstalled('openregister');
	}//end isOpenRegisterAvailable()

	/**
	 * Retrieve all current settings.
	 *
	 * Returns a flat array containing all app config values plus metadata
	 * fields (openregisters, isAdmin) consumed by the frontend.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/settings-management/spec.md#req-cfg-001-read-current-settings
	 */
	public function getSettings(): array {
		$settings = [];
		foreach (self::CONFIG_KEYS as $key) {
			$settings[$key] = $this->appConfig->getValueString(AppIdentity::APP_ID, $key, '');
		}

		return array_merge(
			$settings,
			[
				'openregisters' => $this->isOpenRegisterAvailable(),
				'isAdmin' => $this->currentUserIsAdmin(),
				'retrievalTier' => $this->retrievalTier(),
			]
		);
	}//end getSettings()

	/**
	 * Whether the signed-in user is an instance admin; false when nobody is signed in.
	 *
	 * @return bool
	 */
	private function currentUserIsAdmin(): bool {
		$user = $this->userSession->getUser();
		return ($user !== null && $this->groupManager->isAdmin($user->getUID()));
	}//end currentUserIsAdmin()

	/**
	 * Update settings with the provided data.
	 *
	 * @param array<string,mixed> $data The data to update
	 *
	 * @return array<string,mixed> The updated settings
	 *
	 * @spec openspec/specs/settings-management/spec.md#req-cfg-002-update-settings-admin-only
	 */
	public function updateSettings(array $data): array {
		foreach (self::CONFIG_KEYS as $key) {
			if (isset($data[$key]) === true) {
				$this->appConfig->setValueString(AppIdentity::APP_ID, $key, (string)$data[$key]);
			}
		}

		return $this->getSettings();
	}//end updateSettings()

	/**
	 * Read the register configuration version declared in hermiq_register.json.
	 *
	 * Used by the InitializeSettings repair step to decide whether the import must be
	 * FORCED: OpenRegister's `importFromApp(force: false)` advances the stored version
	 * WITHOUT applying schema changes to existing schemas (openregister#2075), so a
	 * version bump that must reach existing installs (e.g. the skill-maturity
	 * `agentskill` properties) needs a forced import keyed on this value.
	 *
	 * @return string The configured register version (SemVer), or '0.0.0' when unreadable.
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-the-skill-schema-carries-maturity-metadata-as-optional-inert-fields
	 */
	public function getRegisterConfigVersion(): string {
		$configPath = __DIR__ . '/../Settings/hermiq_register.json';
		if (file_exists($configPath) === false) {
			return '0.0.0';
		}

		$configContent = file_get_contents($configPath);
		if ($configContent === false) {
			return '0.0.0';
		}

		$configData = json_decode($configContent, true);
		if (json_last_error() !== JSON_ERROR_NONE || is_array($configData) === false) {
			return '0.0.0';
		}

		return (string)($configData['info']['version'] ?? '0.0.0');
	}//end getRegisterConfigVersion()

	/**
	 * Load configuration from hermiq_register.json via OpenRegister.
	 *
	 * @param bool $force Force re-import even if already configured.
	 *
	 * @return array<string,mixed> Result with success flag, message, and version.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) `$force` is a standard idempotent-import
	 *   override toggle (skip-if-configured vs. re-import), not a behavioural mode switch.
	 *
	 * @spec openspec/specs/settings-management/spec.md#req-cfg-003-reload-configuration-from-json-file-admin-only
	 */
	public function loadConfiguration(bool $force = false): array {
		if ($this->isOpenRegisterAvailable() === false) {
			$this->logger->warning('Hermiq: OpenRegister not available, skipping register initialization');
			return $this->failure(message: 'OpenRegister is not installed or enabled.');
		}

		$read = $this->readRegisterConfig();
		if (isset($read['failure']) === true) {
			return $read['failure'];
		}

		try {
			return $this->importConfiguration(configData: $read['config'], force: $force);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Hermiq: configuration import failed',
				['exception' => $e->getMessage()]
			);
			return $this->failure(message: $e->getMessage());
		}//end try
	}//end loadConfiguration()

	/**
	 * Import the register configuration through OpenRegister's ConfigurationService
	 * and report the outcome.
	 *
	 * @param array $configData The decoded hermiq_register.json.
	 * @param bool $force Whether to force the import.
	 *
	 * @return array{success: bool, message: string, version?: string}
	 */
	private function importConfiguration(array $configData, bool $force): array {
		$configVersion = ($configData['info']['version'] ?? '0.0.0');
		$configurationService = $this->container->get('OCA\OpenRegister\Service\ConfigurationService');

		$result = (new OpenRegisterAppImport())->run(
			importer: $configurationService,
			import: ['appId' => AppIdentity::APP_ID, 'data' => $configData, 'version' => $configVersion, 'force' => $force]
		);

		if (empty($result) === true) {
			return $this->failure(message: 'Import returned an empty result.');
		}

		$this->logger->info('Hermiq: register configuration imported successfully');
		return [
			'success' => true,
			'message' => 'Configuration imported successfully.',
			'version' => ($result['version'] ?? $configVersion),
		];
	}//end importConfiguration()

	/**
	 * A failed outcome with its message.
	 *
	 * @param string $message Why it failed.
	 *
	 * @return array{success: false, message: string}
	 */
	private function failure(string $message): array {
		return [
			'success' => false,
			'message' => $message,
		];
	}//end failure()

	/**
	 * Read and decode hermiq_register.json.
	 *
	 * @return array{config?: mixed, failure?: array<string, mixed>} The decoded
	 *         configuration, or the failed load result to return.
	 *
	 * @spec openspec/specs/settings-management/spec.md#req-cfg-003-reload-configuration-from-json-file-admin-only
	 */
	private function readRegisterConfig(): array {
		$configPath = __DIR__ . '/../Settings/hermiq_register.json';
		if (file_exists($configPath) === false) {
			$this->logger->error('Hermiq: hermiq_register.json not found at ' . $configPath);
			return ['failure' => $this->failure(message: 'Configuration file hermiq_register.json not found.')];
		}

		$configContent = file_get_contents($configPath);
		if ($configContent === false) {
			$this->logger->error('Hermiq: failed to read hermiq_register.json');
			return ['failure' => $this->failure(message: 'Failed to read configuration file.')];
		}

		$configData = json_decode($configContent, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			$this->logger->error('Hermiq: failed to parse hermiq_register.json: ' . json_last_error_msg());
			return ['failure' => $this->failure(message: 'Failed to parse configuration file: ' . json_last_error_msg())];
		}

		return ['config' => $configData];
	}//end readRegisterConfig()
}//end class
