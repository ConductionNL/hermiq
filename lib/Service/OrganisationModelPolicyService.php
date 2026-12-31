<?php

/**
 * Hermiq OrganisationModelPolicyService.
 *
 * Reads and writes the per-organisation `ModelPolicy` OpenRegister object: an
 * allowlist of {provider, models[]} pairs (drawn from the four supported chat
 * drivers) plus an optional suggested default model. Mirrors
 * `OrganisationControlService`'s exact per-organisation-object pattern (`_rbac: false,
 * _multitenancy: false`, matched by `ObjectEntity.organisation`) because a policy
 * read must work for a system-wide schedule tick or flow-triggered run — which run
 * before any per-user RBAC context exists — exactly as the kill-switch read does.
 *
 * Which policy governs an organisation (own policy → instance default → fail-closed
 * fallback) is resolved by EffectiveModelPolicy.
 *
 * This is a recognised ADR-031 imperative exception: a side-effecting governance
 * service, not a derived value or declarative lifecycle (same role as
 * OrganisationControlService).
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
 *
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-per-organisation-model-policy-object
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-instance-admin-fallback-policy
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use InvalidArgumentException;
use OCA\Hermiq\Kernel\Contracts\OrganisationModelPolicyServiceInterface;
use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use RuntimeException;

/**
 * Reads/writes ModelPolicy objects. Which policy governs an organisation, and what it
 * allows, is EffectiveModelPolicy's.
 *
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-per-organisation-model-policy-object
 */
class OrganisationModelPolicyService implements OrganisationModelPolicyServiceInterface {

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for model-policy objects.
	 *
	 * @var string
	 */
	private const SCHEMA_SLUG = 'modelpolicy';

	/**
	 * The most fallbacks a policy may name (models-several-models-per-turn D1).
	 */
	public const MAX_FALLBACKS = 4;

	/**
	 * The refusal of a fallback the same policy does not allow.
	 */
	public const FALLBACK_NOT_ALLOWED = 'This fallback is not allowed by the model policy.';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write (single write-path).
	 * @param EffectiveModelPolicy $effectivePolicy Reads a stored policy and its shape, and
	 *                                              checks a pair against the effective policy.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly EffectiveModelPolicy $effectivePolicy,
	) {
	}//end __construct()

	/**
	 * Get the ModelPolicy object for an organisation, if one exists.
	 *
	 * Matched by `ObjectEntity.organisation`. An empty string matches the
	 * organisation-less INSTANCE-DEFAULT policy (a deliberate, valid lookup — not
	 * an error case, unlike `OrganisationControlService::getForOrganisation()` which
	 * treats `''` as "no organisation given").
	 *
	 * @param string $organisation The organisation identifier, or '' for the instance default.
	 *
	 * @return ObjectEntity|null The policy object, or null when none exists at this scope.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-per-organisation-model-policy-object
	 */
	public function getForOrganisation(string $organisation): ?ObjectEntity {
		return $this->effectivePolicy->getForOrganisation(organisation: $organisation);
	}//end getForOrganisation()

	/**
	 * Find a single ModelPolicy by UUID, system-wide (controller write-path
	 * authorization needs the policy's organisation before deciding whether the
	 * caller may administer it — mirrors `BudgetService::findById()`).
	 *
	 * @param string $uuid The ModelPolicy object UUID.
	 *
	 * @return ObjectEntity|null The policy, or null when not found.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-model-policy-authorization
	 */
	public function findById(string $uuid): ?ObjectEntity {
		if ($uuid === '') {
			return null;
		}

		return $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG),
			_rbac: false,
			_multitenancy: false
		);

	}//end findById()

	/**
	 * List every ModelPolicy object, system-wide (controller filters visibility).
	 *
	 * @return array<int, ObjectEntity> Every policy object.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-model-policy-authorization
	 */
	public function listAll(): array {
		$objects = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::SCHEMA_SLUG)
			->findAll(config: [], _rbac: false, _multitenancy: false);

		return array_values(array_filter($objects, static fn ($object): bool => $object instanceof ObjectEntity));
	}//end listAll()

	/**
	 * Whether a resolved (provider, model) pair is within an organisation's
	 * effective policy. An empty `models[]` for an allowed provider means "any
	 * model for that provider is permitted".
	 *
	 * @param string $organisation The organisation identifier (may be '').
	 * @param string $provider The resolved provider.
	 * @param string $model The resolved model id.
	 *
	 * @return bool True when the pair is allowed.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-run-time-enforcement-of-the-effective-model-policy
	 */
	public function isAllowed(string $organisation, string $provider, string $model): bool {
		return $this->effectivePolicy->isAllowed(organisation: $organisation, provider: $provider, model: $model);
	}//end isAllowed()

	/**
	 * The hops a turn may move to when its provider fails, from the effective
	 * policy; when that names none, the instance's default chain. Every hop
	 * still passes the policy, residency and redaction gates when it is tried.
	 *
	 * @param string $organisation The organisation identifier (may be '').
	 *
	 * @return array<int, array{provider: string, model: string}> The hops in order.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-a-temporary-provider-failure-moves-the-turn-to-the-next-allowed-hop-req-mfail-002
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 */
	public function fallbackChainFor(string $organisation): array {
		$chain = ($this->effectivePolicy->effectivePolicyFor(organisation: $organisation)['fallbackChain'] ?? []);
		if (is_array($chain) === false || $chain === []) {
			$chain = $this->effectivePolicy->instanceModelDefaults()['fallbackChain'];
		}

		$hops = [];
		foreach ($chain as $hop) {
			if (self::namesProvider(hop: $hop) === true) {
				$hops[] = ['provider' => $hop['provider'], 'model' => (string)($hop['model'] ?? '')];
			}
		}

		return $hops;
	}//end fallbackChainFor()

	/**
	 * Whether a fallback hop names a provider.
	 *
	 * @param mixed $hop The configured hop.
	 *
	 * @return bool
	 */
	private static function namesProvider(mixed $hop): bool {
		return is_array($hop) === true && is_string($hop['provider'] ?? null) === true && $hop['provider'] !== '';
	}//end namesProvider()

	/**
	 * The instance's model defaults: fallback chain, attempts, ensemble switch and default models.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-the-first-provider-may-be-tried-more-than-once-before-the-turn-moves-req-mfail-007
	 * @spec openspec/specs/model-ensemble/spec.md#requirement-the-instance-switches-several-models-answering-together-on-or-off-req-mens-005
	 */
	public function instanceModelDefaults(): array {
		return $this->effectivePolicy->instanceModelDefaults();
	}//end instanceModelDefaults()

	/**
	 * Create-or-update the ModelPolicy for an organisation (at most one per
	 * organisation, mirroring `OrganisationControlService::toggle()`'s upsert
	 * semantics). `$organisation === ''` upserts the organisation-less instance
	 * default.
	 *
	 * @param string $organisation The target organisation ('' for the instance default).
	 * @param array<string, mixed> $payload The requested `allowed`/`defaultModel` fields.
	 *
	 * @return array<string, mixed> The shaped, persisted policy.
	 *
	 * @throws InvalidArgumentException When `allowed`/`defaultModel` fail validation.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-per-organisation-model-policy-object
	 */
	public function upsertForOrganisation(string $organisation, array $payload): array {
		$allowed = $this->normaliseAllowed(raw: ($payload['allowed'] ?? []));
		$defaultModel = $this->normaliseDefaultModel(raw: ($payload['defaultModel'] ?? null), allowed: $allowed);

		$existing = $this->getForOrganisation(organisation: $organisation);

		$data = [];
		$uuid = null;
		if ($existing !== null) {
			$data = $existing->getObject();
			$uuid = (string)$existing->getUuid();
		}

		$data['allowed'] = $allowed;
		$data['defaultModel'] = $defaultModel;
		$data['requireNoTraining'] = (($payload['requireNoTraining'] ?? ($data['requireNoTraining'] ?? false)) === true);
		if (array_key_exists('fallbackChain', $payload) === true) {
			$data['fallbackChain'] = $this->normaliseFallbackChain(raw: $payload['fallbackChain'], allowed: $allowed);
		}

		// Pin the policy to the TARGET organisation, not the actor's active
		// organisation (mirrors OrganisationControlService::toggle()'s @self.organisation
		// trick) — without this an instance admin upserting a different tenant's
		// policy, or the org-less instance default, would be stamped into their
		// own active org instead.
		$self = (array)($data['@self'] ?? []);
		$self['organisation'] = $organisation;
		$data['@self'] = $self;

		$policy = $this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG),
				uuid: $uuid
			),
			_rbac: false,
			_multitenancy: false
		);

		$source = 'organisation';
		if ($organisation === '') {
			$source = 'instance';
		}

		return $this->shape(policy: $policy, source: $source);
	}//end upsertForOrganisation()

	/**
	 * Update an existing ModelPolicy by UUID (controller-gated).
	 *
	 * @param string $uuid The ModelPolicy object UUID.
	 * @param array<string, mixed> $payload The fields to update.
	 *
	 * @return array<string, mixed> The shaped, updated policy.
	 *
	 * @throws RuntimeException When the policy cannot be found.
	 * @throws InvalidArgumentException When the merged payload fails validation.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-model-policy-authorization
	 */
	public function update(string $uuid, array $payload): array {
		$existing = $this->findById(uuid: $uuid);
		if ($existing === null) {
			throw new RuntimeException("ModelPolicy '{$uuid}' does not exist");
		}

		$data    = $this->mergedPolicy(data: $existing->getObject(), payload: $payload);
		$options = new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG), uuid: $uuid);
		$policy  = $this->objectService->saveObject(object: $data, options: $options, _rbac: false, _multitenancy: false);

		return $this->shape(policy: $policy, source: self::sourceOf(organisation: (string)($existing->getOrganisation() ?? '')));
	}//end update()

	/**
	 * Where a policy applies: `instance` without an organisation, else `organisation`.
	 *
	 * @param string $organisation The policy's organisation, '' for none.
	 *
	 * @return string The source.
	 */
	private static function sourceOf(string $organisation): string {
		if ($organisation === '') {
			return 'instance';
		}

		return 'organisation';
	}//end sourceOf()

	/**
	 * The stored policy with the payload's fields merged in and validated.
	 *
	 * A field absent from the payload keeps its stored value; `allowed` and
	 * `defaultModel` are normalised again either way.
	 *
	 * @param array<string, mixed> $data    The stored policy.
	 * @param array<string, mixed> $payload The update.
	 *
	 * @return array<string, mixed> The merged policy.
	 *
	 * @throws InvalidArgumentException When the merged payload fails validation.
	 */
	private function mergedPolicy(array $data, array $payload): array {
		// Array union keeps a payload key even when its value is null.
		$raw = $payload + ['allowed' => ($data['allowed'] ?? []), 'defaultModel' => ($data['defaultModel'] ?? null)];

		$allowed = $this->normaliseAllowed(raw: $raw['allowed']);
		$data['allowed'] = $allowed;
		$data['defaultModel'] = $this->normaliseDefaultModel(raw: $raw['defaultModel'], allowed: $allowed);
		if (array_key_exists('requireNoTraining', $payload) === true) {
			$data['requireNoTraining'] = ($payload['requireNoTraining'] === true);
		}

		// A chain is checked when it is written. A policy narrowed later keeps
		// its chain: every hop is checked again at run time
		// (models-several-models-per-turn D1).
		if (array_key_exists('fallbackChain', $payload) === true) {
			$data['fallbackChain'] = $this->normaliseFallbackChain(raw: $payload['fallbackChain'], allowed: $allowed);
		}

		return $data;
	}//end mergedPolicy()

	/**
	 * Validate + normalise the `allowed` payload into a list of
	 * `{provider, models[]}` entries.
	 *
	 * @param mixed $raw The raw `allowed` payload value.
	 *
	 * @return array<int, array{provider: string, models: array<int, string>}> The normalised list.
	 *
	 * @throws InvalidArgumentException When an entry is malformed or names an
	 *                                  unsupported provider.
	 */
	private function normaliseAllowed(mixed $raw): array {
		if (is_array($raw) === false) {
			throw new InvalidArgumentException('allowed must be an array of {provider, models[]} entries');
		}

		$out = [];
		foreach ($raw as $entry) {
			if (is_array($entry) === false) {
				throw new InvalidArgumentException('Each allowed entry must be an object with provider/models');
			}

			$provider = (string)($entry['provider'] ?? '');
			if (in_array($provider, LlmSettingsHandler::ALLOWED_CHAT_PROVIDERS, true) === false) {
				throw new InvalidArgumentException(
					"Unsupported provider '{$provider}' — must be one of: " . implode(', ', LlmSettingsHandler::ALLOWED_CHAT_PROVIDERS)
				);
			}

			$models = $entry['models'] ?? [];
			if (is_array($models) === false) {
				throw new InvalidArgumentException('models must be an array of model id strings');
			}

			$out[] = [
				'provider' => $provider,
				'models' => array_values(array_map('strval', $models)),
			];
		}//end foreach

		return $out;
	}//end normaliseAllowed()

	/**
	 * Validate + normalise the `defaultModel` payload. Must itself be one of the
	 * already-normalised `allowed` combinations, or empty/null.
	 *
	 * @param mixed $raw The raw `defaultModel` payload value.
	 * @param array<int, array{provider: string, models: array<int, string>}> $allowed The normalised allowlist to validate against.
	 *
	 * @return array{provider: string, model: string}|null The normalised default, or null when unset.
	 *
	 * @throws InvalidArgumentException When `defaultModel` is not one of the allowed combinations.
	 */
	private function normaliseDefaultModel(mixed $raw, array $allowed): ?array {
		if ($raw === null || $raw === []) {
			return null;
		}

		if (is_array($raw) === false) {
			throw new InvalidArgumentException('defaultModel must be an object with provider/model');
		}

		$provider = (string)($raw['provider'] ?? '');
		$model = (string)($raw['model'] ?? '');

		if ($provider === '' || $model === '') {
			return null;
		}

		if ($this->effectivePolicy->matchesAllowed(allowed: $allowed, provider: $provider, model: $model) === false) {
			throw new InvalidArgumentException(
				"defaultModel '{$provider}/{$model}' must itself be one of the allowed provider/model combinations"
			);
		}

		return [
			'provider' => $provider,
			'model' => $model,
		];

	}//end normaliseDefaultModel()

	/**
	 * Validate + normalise the `fallbackChain` payload: an ordered list of at
	 * most four `{provider, model}` pairs, each one of the policy's own
	 * allowed combinations. Null or an empty list clears the chain.
	 *
	 * @param mixed $raw The raw `fallbackChain` payload value.
	 * @param array<int, array{provider: string, models: array<int, string>}> $allowed The normalised allowlist to validate against.
	 *
	 * @return array<int, array{provider: string, model: string}> The normalised chain.
	 *
	 * @throws InvalidArgumentException When the chain is malformed, too long, or names a pair the policy does not allow.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-a-model-policy-may-name-a-fallback-chain-req-mfail-001
	 */
	private function normaliseFallbackChain(mixed $raw, array $allowed): array {
		if ($raw === null) {
			return [];
		}

		if (is_array($raw) === false || array_is_list($raw) === false) {
			throw new InvalidArgumentException('fallbackChain must be a list of {provider, model} entries');
		}

		if (count($raw) > self::MAX_FALLBACKS) {
			throw new InvalidArgumentException('A model policy names at most ' . self::MAX_FALLBACKS . ' fallbacks.');
		}

		$chain = [];
		foreach ($raw as $entry) {
			if (is_array($entry) === false) {
				throw new InvalidArgumentException('Each fallback must be an object with provider/model');
			}

			$chain[] = $this->allowedHop(entry: $entry, allowed: $allowed);
		}

		return $chain;
	}//end normaliseFallbackChain()

	/**
	 * One fallback entry, trimmed, when its provider and model are an allowed pair.
	 *
	 * @param array<string, mixed> $entry   The raw `{provider, model}` entry.
	 * @param array<int, array{provider: string, models: array<int, string>}> $allowed The normalised allowlist.
	 *
	 * @return array{provider: string, model: string} The trimmed hop.
	 *
	 * @throws InvalidArgumentException When a field is empty or the pair is not allowed.
	 */
	private function allowedHop(array $entry, array $allowed): array {
		$provider = trim((string)($entry['provider'] ?? ''));
		$model = trim((string)($entry['model'] ?? ''));
		if (in_array('', [$provider, $model], true) === true
			|| $this->effectivePolicy->matchesAllowed(allowed: $allowed, provider: $provider, model: $model) === false
		) {
			throw new InvalidArgumentException(self::FALLBACK_NOT_ALLOWED);
		}

		return ['provider' => $provider, 'model' => $model];
	}//end allowedHop()

	/**
	 * Shape a ModelPolicy ObjectEntity into the API response payload.
	 *
	 * @param ObjectEntity $policy The policy object.
	 * @param string $source Where this policy came from ('organisation'|'instance').
	 *
	 * @return array<string, mixed> The response payload.
	 */
	private function shape(ObjectEntity $policy, string $source): array {
		return $this->effectivePolicy->shape(policy: $policy, source: $source);
	}//end shape()
}//end class
