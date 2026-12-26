<?php

/**
 * Hermiq CredentialScopeResolver.
 *
 * Given a broker provider identifier, the acting user, and an organisation,
 * picks the best-scoped OpenRegister credential-broker credential id: the
 * acting user's own personal credential for that provider (if it allows
 * `hermiq`), else the organisation's organisation-scope credential for that
 * provider (if it allows `hermiq`), else `null` (meaning: fall back to the
 * instance-wide configured credential — unchanged behaviour).
 *
 * Reads OpenRegister's own `credential-broker`/`brokeredcredential` register —
 * the SAME register/schema {@see \OCA\OpenRegister\Service\Credential\CredentialBrokerService}
 * itself reads from — directly via {@see ObjectService}, mirroring
 * `OrganisationModelPolicyService`/`ScheduleWebhookSecretService`'s existing
 * precedent in this codebase for reading a small, admin/user-curated
 * OpenRegister collection. `owner` is read via `ObjectEntity::getOwner()`
 * (the system field the broker's own `assertPersonalOwner()` guard checks
 * against); `provider`/`scope`/`organisation`/`allowedApps` are read from the
 * object's own data (`getObject()`) — the same split
 * `CredentialBrokerService` itself uses (its `organisation`/`scope`/
 * `allowedApps`/`provider` guards all read `$data[...]`, only the owner guard
 * reads `$credential->getOwner()`).
 *
 * This is a mere CANDIDATE selector, not a new trust boundary: every id this
 * class returns is re-validated in full by `CredentialBrokerService::request()`'s
 * four guards (owner/membership, allowedApps, provider allow-rules, host-lock)
 * before any secret is ever touched — see design.md "Security Considerations".
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Credential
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
 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
 * @spec openspec/specs/agent-credentials/spec.md#requirement-resolver-selections-never-bypass-the-brokers-own-guards
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Credential;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IGroupManager;

/**
 * Resolves the best-scoped broker credential id for a (provider, user, organisation)
 * tuple: personal → organisation → null (instance fallback).
 *
 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
 */
class CredentialScopeResolver {

	/**
	 * OpenRegister register slug holding brokered-credential metadata objects.
	 * The SAME register `CredentialBrokerService::REGISTER` reads from — this
	 * class is a second, read-only consumer of that one collection.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'credential-broker';

	/**
	 * OpenRegister schema slug for brokered-credential metadata objects.
	 *
	 * @var string
	 */
	private const SCHEMA_SLUG = 'brokeredcredential';

	/**
	 * The app id a credential's `allowedApps[]` must contain for hermiq to be
	 * permitted to select it. Matches `BrokerHttpClient::APP_ID`.
	 *
	 * @var string
	 */
	private const APP_ID = 'hermiq';

	/**
	 * The personal (owner-scoped) credential scope — the default when the
	 * credential's own `scope` field is absent.
	 *
	 * @var string
	 */
	private const SCOPE_PERSONAL = 'personal';

	/**
	 * The organisation (membership-scoped) credential scope.
	 *
	 * @var string
	 */
	private const SCOPE_ORGANISATION = 'organisation';

	/**
	 * Whether a credential is shared with the actor.
	 *
	 * @var CredentialShareMatch
	 */
	private readonly CredentialShareMatch $shares;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read (single read-path;
	 *                                     this class never writes a credential).
	 * @param IGroupManager|null $groupManager Answers group shares; without it a group
	 *                                         share selects nothing.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		?IGroupManager $groupManager = null,
	) {
		$this->shares = new CredentialShareMatch(groupManager: $groupManager);
	}//end __construct()

	/**
	 * Resolve the best-scoped broker credential id for the given provider.
	 *
	 * @param string $provider The provider identifier (e.g. "openai", "fireworks").
	 * @param string|null $actingUserId The acting user's uid, or null when there is no
	 *                                  identity to check a personal credential against
	 *                                  (the personal branch is then skipped entirely).
	 * @param string|null $organisation The agent's organisation, or null/'' to skip the
	 *                                  organisation branch (matches the
	 *                                  `createChatDriver()`/`enforceModelPolicy()` opt-in
	 *                                  shape — an organisation-less call never resolves
	 *                                  an organisation-scope credential).
	 * @param array<string, string>|null $pinned The agent's own credential per provider
	 *                                  (`credentialIds`). A pin for `$provider` goes first
	 *                                  and is never bypassed: when it cannot be used the
	 *                                  resolution stops rather than trying another.
	 *
	 * @return string|null The resolved credential uuid, or null when neither a personal
	 *                     nor an organisation match exists (fall back to instance).
	 *
	 * @throws PinnedCredentialRefusedException When the pin for `$provider` cannot be used.
	 *
	 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
	 * @spec openspec/specs/agent-credentials/spec.md#requirement-a-pinned-credential-goes-first-and-is-never-bypassed-req-agcred-002
	 */
	public function resolve(string $provider, ?string $actingUserId, ?string $organisation, ?array $pinned = null): ?string {
		$lookup = new CredentialLookup(
			provider: $provider,
			actor: new CredentialActor(userId: $actingUserId, organisation: $organisation)
		);

		return $this->resolveLookup(lookup: $lookup, pin: $this->pinFor(pinned: $pinned, provider: $provider));
	}//end resolve()

	/**
	 * Resolve a lookup over every stored credential: the pin when there is one, and
	 * nothing else; otherwise personal, then organisation.
	 *
	 * @param CredentialLookup $lookup The provider and actor.
	 * @param string|null $pin The trimmed pinned uuid, or null when none is pinned.
	 *
	 * @return string|null The resolved credential uuid, or null.
	 *
	 * @throws PinnedCredentialRefusedException When the pin cannot be used.
	 */
	private function resolveLookup(CredentialLookup $lookup, ?string $pin): ?string {
		$candidates = $this->loadCandidates();
		if ($pin !== null) {
			return $this->usablePin(pinned: $this->candidateWithUuid(candidates: $candidates, uuid: $pin), lookup: $lookup);
		}

		return $this->personalMatch(candidates: $candidates, lookup: $lookup)
			?? $this->organisationMatch(candidates: $candidates, lookup: $lookup)
			?? $this->sharedMatch(candidates: $candidates, lookup: $lookup);
	}//end resolveLookup()

	/**
	 * The trimmed credential uuid pinned for `$provider`, or null when there is none.
	 *
	 * @param array<string, mixed>|null $pinned The agent's own credential per provider.
	 * @param string $provider The provider of the turn.
	 *
	 * @return string|null The pin.
	 */
	private function pinFor(?array $pinned, string $provider): ?string {
		$pin = $pinned[$provider] ?? null;
		if (is_string($pin) === true && trim($pin) !== '') {
			return trim($pin);
		}

		return null;
	}//end pinFor()

	/**
	 * The acting user's own personal credential for the provider, when there is an acting user.
	 *
	 * @param array<int, ObjectEntity> $candidates Every brokered-credential object.
	 * @param CredentialLookup $lookup The provider and actor.
	 *
	 * @return string|null The credential uuid, or null.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The personal-scope predicate closure
	 *   must keep `$_data`: `firstMatch()`'s callable contract is (ObjectEntity, array)
	 *   even when a predicate only inspects the entity.
	 */
	private function personalMatch(array $candidates, CredentialLookup $lookup): ?string {
		if ($lookup->actor->hasUser() === false) {
			return null;
		}

		$actingUserId = $lookup->actor->userId;
		return $this->firstMatch(
			candidates: $candidates,
			provider: $lookup->provider,
			scope: self::SCOPE_PERSONAL,
			predicate: static fn (ObjectEntity $candidate, array $_data): bool => $candidate->getOwner() === $actingUserId
		);
	}//end personalMatch()

	/**
	 * The agent's organisation's credential for the provider, when there is an organisation.
	 *
	 * @param array<int, ObjectEntity> $candidates Every brokered-credential object.
	 * @param CredentialLookup $lookup The provider and actor.
	 *
	 * @return string|null The credential uuid, or null.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The organisation-scope predicate closure
	 *   must keep `$candidate`: `firstMatch()`'s callable contract is (ObjectEntity, array)
	 *   even when a predicate only inspects the data.
	 */
	private function organisationMatch(array $candidates, CredentialLookup $lookup): ?string {
		if ($lookup->actor->hasOrganisation() === false) {
			return null;
		}

		$organisation = $lookup->actor->organisation;
		return $this->firstMatch(
			candidates: $candidates,
			provider: $lookup->provider,
			scope: self::SCOPE_ORGANISATION,
			predicate: static fn (ObjectEntity $candidate, array $data): bool => (string)($data['organisation'] ?? '') === $organisation
		);
	}//end organisationMatch()

	/**
	 * A credential someone shared with the acting user, for the provider.
	 *
	 * Tried after the user's own and the organisation's keys, so a share never
	 * displaces either. Like the broker's share guard: an entry names the user
	 * or a group they are in and grants `use`, and a credential that declares an
	 * organisation is only selected inside it. The broker re-runs that guard on use.
	 *
	 * @param array<int, ObjectEntity> $candidates Every brokered-credential object.
	 * @param CredentialLookup $lookup The provider and actor.
	 *
	 * @return string|null The credential uuid, or null.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The predicate closure must keep
	 *   `$candidate`: `firstMatch()`'s callable contract is (ObjectEntity, array).
	 *
	 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
	 */
	private function sharedMatch(array $candidates, CredentialLookup $lookup): ?string {
		if ($lookup->actor->hasUser() === false) {
			return null;
		}

		$actor = $lookup->actor;
		foreach ([self::SCOPE_PERSONAL, self::SCOPE_ORGANISATION] as $scope) {
			$match = $this->firstMatch(
				candidates: $candidates,
				provider: $lookup->provider,
				scope: $scope,
				predicate: fn (ObjectEntity $candidate, array $data): bool => $this->shares->grantsUse(data: $data, actor: $actor)
			);
			if ($match !== null) {
				return $match;
			}
		}

		return null;
	}//end sharedMatch()

	/**
	 * Resolve the scope of ONE known credential id.
	 *
	 * A companion to {@see resolve()}, which picks a credential id by provider. This
	 * answers the inverse question — "what scope is THIS id?" — which the `anthropic-cli`
	 * (Claude Max/Pro subscription) path needs: that credential is PERSONAL-SCOPE ONLY per
	 * the Anthropic Terms of Service and must be refused at organisation scope.
	 *
	 * The broker cannot answer this: `CredentialBrokerService::resolveInjectable()` returns
	 * a bare `string|null`, its `scopeOf()` is private, and its Guard 1 deliberately ADMITS
	 * any organisation member for an organisation-scope credential
	 * (`loadAdmittedCredential()` → `assertOrganisationMember()`). Enforcing a
	 * personal-only ToS constraint therefore has to happen caller-side, and this class is
	 * already this app's sanctioned reader of that one collection (see the class docblock).
	 *
	 * Read-only and guard-free by design: like {@see resolve()}, this is a policy input, not
	 * a trust boundary — the broker still re-runs its own guards before any secret is
	 * touched.
	 *
	 * @param string $credentialId The `credential` object UUID.
	 *
	 * @return string|null `personal`|`organisation`, or null when no such credential exists.
	 *
	 * @spec openspec/changes/cli-runner-text-turn-dispatch/specs/cli-execution-mode/spec.md#requirement-the-subscription-token-is-resolved-through-the-broker-and-never-persisted-by-hermiq
	 */
	public function scopeOfCredential(string $credentialId): ?string {
		foreach ($this->loadCandidates() as $candidate) {
			if ((string)$candidate->getUuid() === $credentialId) {
				return $this->scopeOf(data: $candidate->getObject());
			}
		}

		return null;
	}//end scopeOfCredential()

	/**
	 * The owner of ONE known credential id, or null when no such credential exists.
	 *
	 * The companion of {@see scopeOfCredential()} that the governed push needs: a run
	 * that would assemble two people's personal credentials is refused, and only the
	 * owners can tell (hermiq-runner-git-capability).
	 *
	 * @param string $credentialId The `credential` object UUID.
	 *
	 * @return string|null The owner's uid, or null.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-mismatched-credential-owners-are-refused
	 */
	public function ownerOfCredential(string $credentialId): ?string {
		foreach ($this->loadCandidates() as $candidate) {
			if ((string)$candidate->getUuid() === $credentialId) {
				return (string)($candidate->getOwner() ?? '');
			}
		}

		return null;
	}//end ownerOfCredential()

	/**
	 * The pinned credential, when the broker would admit it for this run; else a stop.
	 *
	 * The same tests the broker runs before it touches a secret, read from the same
	 * collection: the credential exists, is for this provider, allows hermiq, and is
	 * the acting user's own personal key or a key of the agent's organisation. The
	 * broker still re-runs its own guards on use; this check is what keeps a refusal
	 * from ever reaching another credential.
	 *
	 * @param ObjectEntity|null $pinned The first credential with the pinned uuid, or null.
	 * @param CredentialLookup $lookup The provider and actor.
	 *
	 * @return string The pinned uuid.
	 *
	 * @throws PinnedCredentialRefusedException When the pin cannot be used for this run.
	 *
	 * @spec openspec/specs/agent-credentials/spec.md#requirement-a-pinned-credential-goes-first-and-is-never-bypassed-req-agcred-002
	 */
	private function usablePin(?ObjectEntity $pinned, CredentialLookup $lookup): string {
		if ($pinned !== null && $this->admitsPin(candidate: $pinned, lookup: $lookup) === true) {
			return (string)$pinned->getUuid();
		}

		throw new PinnedCredentialRefusedException(provider: $lookup->provider);
	}//end usablePin()

	/**
	 * The first candidate with the given uuid; only that one is ever considered for a pin.
	 *
	 * @param array<int, ObjectEntity> $candidates Every brokered-credential object.
	 * @param string $uuid The pinned uuid.
	 *
	 * @return ObjectEntity|null The candidate, or null when none has that uuid.
	 */
	private function candidateWithUuid(array $candidates, string $uuid): ?ObjectEntity {
		foreach ($candidates as $candidate) {
			if ((string)$candidate->getUuid() === $uuid) {
				return $candidate;
			}
		}

		return null;
	}//end candidateWithUuid()

	/**
	 * Whether the broker would admit this pinned credential for the lookup.
	 *
	 * @param ObjectEntity $candidate The pinned credential.
	 * @param CredentialLookup $lookup The provider and actor.
	 *
	 * @return bool True when it is for the provider, allows hermiq, and is the actor's.
	 */
	private function admitsPin(ObjectEntity $candidate, CredentialLookup $lookup): bool {
		$data = $candidate->getObject();

		return ($data['provider'] ?? null) === $lookup->provider
			&& $this->allowsHermiq(data: $data) === true
			&& $this->belongsToActor(candidate: $candidate, actor: $lookup->actor) === true;
	}//end admitsPin()

	/**
	 * Whether a credential is the actor's: the acting user's own personal key, a
	 * key of the agent's organisation, or a key shared with the acting user.
	 *
	 * @param ObjectEntity $candidate The credential.
	 * @param CredentialActor $actor The acting user and organisation.
	 *
	 * @return bool True when the credential belongs to the actor.
	 */
	private function belongsToActor(ObjectEntity $candidate, CredentialActor $actor): bool {
		$data = $candidate->getObject();
		if ($this->shares->grantsUse(data: $data, actor: $actor) === true) {
			return true;
		}

		if ($this->scopeOf(data: $data) === self::SCOPE_ORGANISATION) {
			return (string)($data['organisation'] ?? '') === (string)$actor->organisation && $actor->hasOrganisation() === true;
		}

		return $candidate->getOwner() === $actor->userId && $actor->hasUser() === true;
	}//end belongsToActor()

	/**
	 * Load every brokered-credential object, system-wide — the same small,
	 * admin/user-curated collection `OrganisationModelPolicyService::getForOrganisation()`
	 * and `ScheduleWebhookSecretService` read in the same `_rbac: false,
	 * _multitenancy: false` shape (this class filters ownership/membership
	 * itself; RBAC/multitenancy scoping would be the wrong lens for a
	 * cross-user, cross-organisation catalogue read).
	 *
	 * @return array<int, ObjectEntity> Every brokered-credential object.
	 */
	private function loadCandidates(): array {
		$objects = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::SCHEMA_SLUG)
			->findAll(config: [], _rbac: false, _multitenancy: false);

		return array_values(array_filter($objects, static fn ($object): bool => $object instanceof ObjectEntity));
	}//end loadCandidates()

	/**
	 * Find the first candidate matching `provider`, the given `scope`,
	 * `hermiq` in `allowedApps`, and the scope-specific `$predicate` (owner
	 * equality for personal, organisation equality for organisation).
	 *
	 * @param array<int, ObjectEntity> $candidates Every brokered-credential object.
	 * @param string $provider The provider identifier to match.
	 * @param string $scope The scope to match (`personal`|`organisation`).
	 * @param callable(ObjectEntity, array<string,mixed>): bool $predicate The scope-specific match (owner/organisation).
	 *
	 * @return string|null The first match's uuid, or null.
	 */
	private function firstMatch(array $candidates, string $provider, string $scope, callable $predicate): string|null {
		foreach ($candidates as $candidate) {
			$data = $candidate->getObject();

			if ($this->fits(data: $data, provider: $provider, scope: $scope) === false) {
				continue;
			}

			if ($predicate($candidate, $data) === false) {
				continue;
			}

			return (string)$candidate->getUuid();
		}//end foreach

		return null;
	}//end firstMatch()

	/**
	 * Whether a credential is for the provider, open to Hermiq and in the scope.
	 *
	 * @param array  $data     The credential data.
	 * @param string $provider The provider key.
	 * @param string $scope    The scope.
	 *
	 * @return bool
	 */
	private function fits(array $data, string $provider, string $scope): bool {
		return ($data['provider'] ?? null) === $provider
			&& $this->allowsHermiq(data: $data) === true
			&& $this->scopeOf(data: $data) === $scope;
	}//end fits()

	/**
	 * Resolve a credential's scope from its serialised data (absent ⇒ personal) —
	 * mirrors `CredentialBrokerService::scopeOf()` exactly.
	 *
	 * @param array<string, mixed> $data The credential's data (`getObject()`).
	 *
	 * @return string The scope (`personal`|`organisation`).
	 */
	private function scopeOf(array $data): string {
		$scope = (string)($data['scope'] ?? self::SCOPE_PERSONAL);
		if ($scope === self::SCOPE_ORGANISATION) {
			return self::SCOPE_ORGANISATION;
		}

		return self::SCOPE_PERSONAL;
	}//end scopeOf()

	/**
	 * Whether a credential's `allowedApps[]` contains `hermiq`.
	 *
	 * @param array<string, mixed> $data The credential's data (`getObject()`).
	 *
	 * @return bool True when hermiq is allowed to use this credential.
	 */
	private function allowsHermiq(array $data): bool {
		$allowedApps = ($data['allowedApps'] ?? []);
		if (is_array($allowedApps) === false) {
			return false;
		}

		return in_array(self::APP_ID, $allowedApps, true);
	}//end allowsHermiq()
}//end class
