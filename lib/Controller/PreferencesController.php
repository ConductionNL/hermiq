<?php

/**
 * Hermiq Preferences Controller
 *
 * Generic per-user key/value preferences, backed by Nextcloud IConfig user
 * values. Used by shared @conduction/nextcloud-vue widgets (e.g.
 * CnSupportDialog's "seen" flag) and by Hermiq's own Talk-delivery picker
 * (the `delivertarget` preference — see src/api/talk.js) that need to
 * persist a small per-user value cross-device without a bespoke endpoint
 * per feature.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCA\Hermiq\Kernel\AppIdentity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Per-user preferences controller.
 *
 * @spec exclude Generic per-user preferences infra ported from
 *   nextcloud-app-template (shared CnSupportDialog contract) plus Hermiq's
 *   own Talk-delivery-target picker; no per-app behavioural spec of its own.
 *
 * @psalm-api Called by Nextcloud's router, so psalm sees no caller of its public methods.
 */
class PreferencesController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request.
	 * @param IConfig $config The Nextcloud config (user values).
	 * @param IUserSession $userSession The user session.
	 */
	public function __construct(
		IRequest $request,
		private readonly IConfig $config,
		private readonly IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * Read a per-user preference value.
	 *
	 * @param string $key The preference key (kebab/alphanumeric).
	 *
	 * @return JSONResponse `{value: string|null}`.
	 *
	 * @spec openspec/specs/talk-delivery/spec.md#REQ-SPCOV-011
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @no-admin-idor-exempt Reads only the signed-in caller's own user config value; no object id from the request reaches another user's data.
	 */
	public function getPreference(string $key): JSONResponse {
		$target = $this->preferenceOf(key: $key);
		if ($target instanceof JSONResponse) {
			return $target;
		}

		$value = $this->config->getUserValue(
			userId: $target['uid'],
			appName: AppIdentity::APP_ID,
			key: $target['key'],
			default: ''
		);

		$stored = null;
		if ($value !== '') {
			$stored = $value;
		}

		return new JSONResponse(data: ['value' => $stored]);
	}//end getPreference()

	/**
	 * Write a per-user preference value. An empty value clears it.
	 *
	 * @param string $key The preference key (kebab/alphanumeric).
	 * @param string $value The value to store (empty string clears it).
	 *
	 * @return JSONResponse `{value: string|null}`.
	 *
	 * @spec openspec/specs/talk-delivery/spec.md#REQ-SPCOV-011
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @no-admin-idor-exempt Writes only the signed-in caller's own user config value; no object id from the request reaches another user's data.
	 */
	public function setPreference(string $key, string $value = ''): JSONResponse {
		$target = $this->preferenceOf(key: $key);
		if ($target instanceof JSONResponse) {
			return $target;
		}

		if ($value === '') {
			$this->config->deleteUserValue(
				userId: $target['uid'],
				appName: AppIdentity::APP_ID,
				key: $target['key']
			);
			return new JSONResponse(data: ['value' => null]);
		}

		$this->config->setUserValue(
			userId: $target['uid'],
			appName: AppIdentity::APP_ID,
			key: $target['key'],
			value: $value
		);

		return new JSONResponse(data: ['value' => $value]);
	}//end setPreference()

	/**
	 * The signed-in user and the stored key of a preference, or the 401 (checked first) or the 400 for an invalid key.
	 *
	 * @param string $key The preference key as sent.
	 *
	 * @return array{uid: string, key: string}|JSONResponse
	 */
	private function preferenceOf(string $key): array|JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Not logged in'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$safeKey = $this->sanitizeKey(key: $key);
		if ($safeKey === '') {
			return new JSONResponse(data: ['message' => 'Invalid key'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		return ['uid' => $user->getUID(), 'key' => 'pref_' . $safeKey];
	}//end preferenceOf()

	/**
	 * Restrict keys to a safe charset so callers cannot reach arbitrary
	 * IConfig user values outside the `pref_` namespace.
	 *
	 * @param string $key The raw key.
	 *
	 * @return string The sanitised key, or '' when nothing safe remains.
	 */
	private function sanitizeKey(string $key): string {
		$safe = preg_replace(pattern: '/[^a-z0-9-]/', replacement: '', subject: strtolower($key));
		return substr((string)$safe, offset: 0, length: 59);
	}//end sanitizeKey()
}//end class
