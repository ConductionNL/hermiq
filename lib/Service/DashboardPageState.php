<?php

/**
 * Hermiq Dashboard Page State
 *
 * The initial state the main Hermiq page hands the SPA: the kill-switch
 * capability with the manageable organisations, the admin and OpenCatalogi
 * flags, and whether the viewer may name an agent's acting user. Moved out of
 * DashboardController so the default route takes one collaborator.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Controller\SetupController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Service\AnswerCache\SimilarQuestionSearch;
use OCA\Hermiq\Tenant\ManageableOrganisations;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Services\IInitialState;
use OCA\Hermiq\Kernel\AppIdentity;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Provides the dashboard page's capabilities to the SPA via IInitialState.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Provides the kill-switch capability
 *   initial-state, which needs instance-admin + OpenRegister organisation resolution.
 *
 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-ui/tasks.md#task-4-1
 */
class DashboardPageState {
	/**
	 * The governance action that names an agent's acting user. A literal, not
	 * AgentActingUserGuardListener::ACTION: this default route stays loadable
	 * without OpenRegister (ADR-083 rule 3), and that listener names its events.
	 *
	 * @var string
	 */
	private const SET_ACTING_USER = 'agent.set-acting-user';

	/**
	 * The walkthrough's `completionConfigKey` in `src/manifest.json`; its progress is this key plus `-progress`.
	 *
	 * @var string
	 */
	public const WALKTHROUGH_KEY = 'walkthrough_completed_version';

	/**
	 * Constructor.
	 *
	 * @param IInitialState $initialState Provides the kill-switch capability to the SPA (human-approval-gate-ui).
	 * @param IUserSession $userSession Resolves the current user.
	 * @param IGroupManager $groupManager Instance-admin check.
	 * @param ManageableOrganisations $organisations Tenant-scope lookup. A hermiq
	 *   contract, NOT OpenRegister's mapper: ADR-083 rule 3 requires the default
	 *   route to stay core-only so an instance without OpenRegister still reaches
	 *   a start screen that explains itself. The OpenRegister reach lives behind
	 *   an availability guard in OpenRegisterManageableOrganisations.
	 * @param IAppManager $appManager Runtime app availability (OpenCatalogi publication seam).
	 * @param ActionAuthServiceInterface $actions The action matrix (agent.set-acting-user).
	 * @param SimilarQuestionSearch|null $similarQuestions Whether OpenRegister's vector search
	 *   can match similar questions (answer cache). Resolves the facade lazily and
	 *   guarded, so this route stays loadable without OpenRegister.
	 * @param IConfig|null $config User values, read for the walkthrough preferences the page carries.
	 * @param ContainerInterface|null $container Resolves the setup controller only when the page renders.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly ManageableOrganisations $organisations,
		private readonly IAppManager $appManager,
		private readonly ActionAuthServiceInterface $actions,
		private readonly ?SimilarQuestionSearch $similarQuestions=null,
		private readonly ?IConfig $config=null,
		private readonly ?ContainerInterface $container=null,
	) {
	}//end __construct()

	/**
	 * Provide every capability of the page.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dashboard-page/spec.md#REQ-DASH-001
	 */
	public function provide(): void {
		$this->provideKillSwitchCapability();
		$this->provideActingUserCapability();
		$this->provideVectorSearchCapability();
		// Speed: an administrator's page carries the setup status, so the shell skips GET /api/setup/status.
		if ($this->container !== null) {
			$this->initialState->provideLazyInitialState('setup_status', fn (): ?array => $this->setupStatusPayload());
		}

		$this->initialState->provideLazyInitialState('walkthrough_preferences', fn (): array => $this->walkthroughPreferences());
		$this->initialState->provideLazyInitialState('user_preferences', fn (): ?array => $this->userPreferences());
	}//end provide()

	/**
	 * The document `GET /api/setup/status` answers an administrator, or null for anyone else or on failure.
	 *
	 * Only a full administrator gets it; anyone else, a delegated admin included, is left to ask the endpoint,
	 * which answers them 403 (the shell treats that as settled). Null also means the shell asks, so a page never fails on it.
	 *
	 * @return array<string, mixed>|null The status document, or null.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	private function setupStatusPayload(): ?array {
		try {
			if ($this->isFullAdministrator() === false) {
				return null;
			}

			return $this->okDocument(response: $this->container?->get(SetupController::class)->status());
		} catch (Throwable) {
			return null;
		}
	}//end setupStatusPayload()

	/**
	 * The body of a 200 response that carries a document, or null for anything else.
	 *
	 * @param JSONResponse|null $response The response, or null when there was none.
	 *
	 * @return array<string, mixed>|null The document, or null.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	private function okDocument(?JSONResponse $response): ?array {
		if ($response === null || $response->getStatus() !== Http::STATUS_OK) {
			return null;
		}

		$data = $response->getData();
		if (is_array($data) === false) {
			return null;
		}

		return $data;
	}//end okDocument()

	/**
	 * Whether the signed-in user is a full administrator.
	 *
	 * @return bool True for a full administrator, false for anyone else or no user.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	private function isFullAdministrator(): bool {
		$user = $this->userSession->getUser();
		return $user !== null && $this->groupManager->isAdmin($user->getUID()) === true;
	}//end isFullAdministrator()

	/**
	 * Tell the agent form whether similar questions can be matched
	 * (`vector_search_available`): OpenRegister's vector facade is there and can
	 * answer. UX only: the answer cache checks the facade again on every turn.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#scenario-no-vector-search-no-similarity-layer
	 */
	private function provideVectorSearchCapability(): void {
		$this->initialState->provideInitialState(
			'vector_search_available',
			$this->similarQuestions?->isAvailable() === true
		);
	}//end provideVectorSearchCapability()

	/**
	 * Provide the kill-switch capability + manageable organisations to the SPA.
	 *
	 * Tenant model (ADR-001 multi-tenancy): an organisation is an OpenRegister
	 * organisation identified by its UUID — the same value schedules carry in
	 * `_organisation`, so the kill-switch actually matches the runs it halts. An instance
	 * admin governs every organisation; a plain user manages only the organisations they
	 * own. The toggle endpoint re-checks this server-side.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity) Single defensive capability
	 * assembly (admin/ownership/fallback branches); splitting would separate the
	 * checks from the payload they guard.
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-ui/tasks.md#task-4-1
	 */
	private function provideKillSwitchCapability(): void {
		$organisations = [];
		$canManage = false;

		$user = $this->userSession->getUser();
		if ($user !== null) {
			$uid = $user->getUID();
			$isAdmin = ($this->groupManager->isAdmin($uid) === true);

			// The tenant scope is an OpenRegister organisation (the value schedules
			// carry in `_organisation`), NOT an NC group. An instance admin governs
			// every organisation; a plain user manages only the organisations they
			// own (Organisation.owner). Members without ownership cannot halt runs.
			//
			// Resolved through hermiq's own ManageableOrganisations contract so this
			// controller — the app's DEFAULT ROUTE — names no OpenRegister type and
			// stays constructable without it (ADR-083 rule 3). The implementation
			// never throws; an unavailable store answers with an empty list.
			$organisations = $this->organisations->forUser(userId: $uid, isAdmin: $isAdmin);

			if ($isAdmin === true || $organisations !== []) {
				$canManage = true;
			}//end if
		}//end if

		$this->initialState->provideInitialState('can_manage_killswitch', $canManage);
		$this->initialState->provideInitialState('managed_organisations', $organisations);

		// Algoritmeregister publication (algoritmeregister-publication): admin-only publish
		// /withdraw actions, and hidden entirely when the fleet publication leaf is absent.
		// UX gating only — the action-auth gate + runtime seam remain the real boundaries.
		$isAdminNow = ($user !== null && $this->groupManager->isAdmin($user->getUID()) === true);
		$this->initialState->provideInitialState('is_admin', $isAdminNow);
		$this->initialState->provideInitialState('opencatalogi_available', $this->appManager->isInstalled('opencatalogi'));

	}//end provideKillSwitchCapability()

	/**
	 * Tell the agent edit page whether the viewer may name the account an agent
	 * works with (`can_set_acting_user`), read through the action matrix. UX
	 * gating only: AgentActingUserGuardListener refuses the write either way.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-identity/spec.md#requirement-naming-a-service-account-is-a-governance-action-checked-on-every-write-req-agid-002
	 */
	private function provideActingUserCapability(): void {
		$user = $this->userSession->getUser();
		$canSet = ($user !== null && $this->actions->can(user: $user, action: self::SET_ACTING_USER) === true);
		$this->initialState->provideInitialState('can_set_acting_user', $canSet);
	}//end provideActingUserCapability()

	/**
	 * The two walkthrough preferences the shell reads on every page, or an empty list when they cannot be read.
	 *
	 * The CnAppRoot of nextcloud-vue reads `walkthrough_preferences` (`{seen,
	 * progress}`, each the stored value or null) before it asks `GET
	 * /api/preferences/{key}` for them; carried here, those two requests leave
	 * the page's boot burst (filinq#2644). Each is the user value
	 * PreferencesController keeps: `pref_` plus the key in lower case with only
	 * a-z, 0-9 and `-` kept. An empty list (signed out, no config) is not an
	 * object, so the shell asks the endpoint as before.
	 *
	 * @return array{seen?: string|null, progress?: string|null} The preferences, or an empty list.
	 *
	 * @spec openspec/specs/personal-preferences/spec.md
	 */
	private function walkthroughPreferences(): array {
		$user = $this->userSession->getUser();
		if ($this->config === null || $user === null) {
			return [];
		}

		$read = function (string $key) use ($user): ?string {
			$safeKey = substr((string)preg_replace(pattern: '/[^a-z0-9-]/', replacement: '', subject: strtolower($key)), offset: 0, length: 59);
			$value   = (string)$this->config?->getUserValue(userId: $user->getUID(), appName: AppIdentity::APP_ID, key: 'pref_'.$safeKey, default: '');
			if ($value === '') {
				return null;
			}

			return $value;
		};

		return [
			'seen'     => $read(self::WALKTHROUGH_KEY),
			'progress' => $read(self::WALKTHROUGH_KEY.'-progress'),
		];
	}//end walkthroughPreferences()

	/**
	 * Every preference the signed-in user stored, in the shape nextcloud-vue reads from the page, or null.
	 *
	 * `{values: {<stored key>: <value>}}`, each key as `GET /api/preferences/{key}`
	 * stores it (`pref_` stripped); a key never set is absent, and `values` is
	 * always a JSON object, an empty one too. nextcloud-vue then answers the
	 * saved-view menu and list-column reads without the endpoint. Null (signed
	 * out, no config) carries nothing, so the shell asks as before.
	 *
	 * @return array{values: object}|null The carried preferences, or null.
	 *
	 * @spec openspec/specs/personal-preferences/spec.md#REQ-PREF-003
	 */
	private function userPreferences(): ?array {
		$user = $this->userSession->getUser();
		if ($this->config === null || $user === null) {
			return null;
		}

		return ['values' => (object)$this->storedPreferences(user: $user, config: $this->config)];
	}//end userPreferences()

	/**
	 * The user's non-empty `pref_` values, keyed without `pref_` (the key the preferences endpoint stores).
	 *
	 * The preferences endpoint refuses a key that sanitises to nothing, so a
	 * stored key always has something after `pref_`.
	 *
	 * @param IUser   $user   The signed-in user.
	 * @param IConfig $config The user values.
	 *
	 * @return array<string, string> Stored key to stored value.
	 *
	 * @spec openspec/specs/personal-preferences/spec.md#REQ-PREF-003
	 */
	private function storedPreferences(IUser $user, IConfig $config): array {
		$values = [];
		foreach ($config->getUserKeys(userId: $user->getUID(), appName: AppIdentity::APP_ID) as $stored) {
			$value = $config->getUserValue(userId: $user->getUID(), appName: AppIdentity::APP_ID, key: $stored, default: '');
			if (str_starts_with($stored, 'pref_') === true && $value !== '') {
				$values[substr($stored, 5)] = $value;
			}
		}

		return $values;
	}//end storedPreferences()
}//end class
