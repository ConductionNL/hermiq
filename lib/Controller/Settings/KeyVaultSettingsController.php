<?php

/**
 * Hermiq KeyVaultSettingsController.
 *
 * The admin read behind the "Used by" column of the General tab's Key vault
 * card (board HmAdmin, admin-settings-tabs 1.9). It answers credential uuids
 * and counts only: names, providers and rotation go through OpenRegister's own
 * credential API, which keeps its owner and organisation checks.
 *
 * Admin-gated via `#[AuthorizedAdminSetting]`, mirroring `LlmSettingsController`.
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller\Settings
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
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller\Settings;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\KeyVaultUsageInterface;
use OCA\Hermiq\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reports where Hermiq uses each broker credential.
 *
 * @psalm-api
 *
 * @spec openspec/changes/admin-settings-tabs/specs/admin-settings-page/spec.md#requirement-general-draws-the-key-vault-req-ast-002
 */
class KeyVaultSettingsController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest               $request The request.
	 * @param KeyVaultUsageInterface $usage   Counts where each credential is used.
	 * @param LoggerInterface        $logger  PSR-3 logger.
	 */
	public function __construct(
		IRequest $request,
		private readonly KeyVaultUsageInterface $usage,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * Read the usage per credential uuid.
	 *
	 * @return JSONResponse `{usage: {<uuid>: {instance: string[], agents: int}}}`, or a 500.
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/admin-settings-page/spec.md#requirement-general-draws-the-key-vault-req-ast-002
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function usage(): JSONResponse {
		try {
			return new JSONResponse($this->usage->describe());
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[KeyVaultSettingsController] Failed to read the key vault usage',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return new JSONResponse(
				['error' => 'Failed to read where the keys are used'],
				Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}

	}//end usage()
}//end class
