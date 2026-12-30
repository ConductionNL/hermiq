<?php

/**
 * Hermiq AiFeatureBindingService.
 *
 * The write side of the join: binding one `AiFeature` to a provider and model, and
 * declaring the residency that feature demands. The organisation's effective
 * `ModelPolicy` is the ceiling, so a binding outside it is refused here, naming the
 * policy that forbids it. The write-time refusal is a courtesy to whoever is typing;
 * the refusal that matters is the run-time one in `FeatureProviderResolver`, because
 * a policy narrowed later must take effect without anybody revisiting the feature.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\AiFeature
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
 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-an-ai-feature-may-bind-its-own-provider-and-model
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\AiFeature;

use InvalidArgumentException;
use OCA\Hermiq\Kernel\Contracts\AiFeatureBindingServiceInterface;
use OCA\Hermiq\Service\AiFeatureService;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Writes an AI feature's provider binding and required residency.
 *
 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-an-ai-feature-may-bind-its-own-provider-and-model
 *
 * @psalm-api Reached through AiFeatureBindingServiceInterface, so psalm sees no caller of its public methods.
 */
class AiFeatureBindingService implements AiFeatureBindingServiceInterface {

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for AiFeature objects.
	 *
	 * @var string
	 */
	private const AIFEATURE_SCHEMA = 'agentaifeature';

	/**
	 * Constructor.
	 *
	 * @param AiFeatureService $features Reads the AiFeature register (RBAC + tenancy scoped).
	 * @param EffectiveModelPolicy $modelPolicy The ceiling a binding must stay within.
	 * @param ProviderResidencyRegistry $residency Validates the residency vocabulary.
	 * @param ObjectService $objectService OpenRegister single write-path.
	 */
	public function __construct(
		private readonly AiFeatureService $features,
		private readonly EffectiveModelPolicy $modelPolicy,
		private readonly ProviderResidencyRegistry $residency,
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * Bind a provider and model to a feature, and set the residency it requires.
	 *
	 * Passing an empty provider and model clears the binding, which returns the
	 * feature to the organisation's effective `ModelPolicy` default: the behaviour
	 * every feature had before this change.
	 *
	 * @param string $id The AiFeature UUID.
	 * @param string|null $provider The provider to bind, '' or null to clear.
	 * @param string|null $model The model to bind, '' or null to clear.
	 * @param string|null $requiredResidency The residency the feature demands, '' or null to clear.
	 *
	 * @return ObjectEntity|null The stored feature, or null when there is no such feature.
	 *
	 * @throws InvalidArgumentException When the pair is outside the effective policy, when only
	 *                                  one half of the pair is given, or when the residency is
	 *                                  not one an administrator may state.
	 *
	 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-an-ai-feature-may-bind-its-own-provider-and-model
	 */
	public function bind(string $id, ?string $provider, ?string $model, ?string $requiredResidency = null): ?ObjectEntity {
		$feature = $this->features->getFeature(id: $id);
		if ($feature === null) {
			return null;
		}

		$provider = trim((string)$provider);
		$model = trim((string)$model);
		$requiredResidency = trim((string)$requiredResidency);

		$this->assertWholePair(provider: $provider, model: $model);
		$this->assertDeclarableResidency(residency: $requiredResidency);

		if ($provider !== '') {
			$this->assertWithinPolicy(organisation: (string)($feature->getOrganisation() ?? ''), provider: $provider, model: $model);
		}

		$binding = ['provider' => $provider, 'model' => $model, 'requiredResidency' => $requiredResidency];

		return $this->objectService->saveObject(
			object: array_merge($feature->getObject(), $binding),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AIFEATURE_SCHEMA),
				uuid: (string)$feature->getUuid()
			)
		);

	}//end bind()

	/**
	 * A binding names both a provider and a model, or neither.
	 *
	 * @param string $provider The provider, trimmed.
	 * @param string $model    The model, trimmed.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When only one half is given.
	 */
	private function assertWholePair(string $provider, string $model): void {
		if (($provider === '') !== ($model === '')) {
			throw new InvalidArgumentException(
				'A binding needs both a provider and a model, or neither: a provider without a model '
				. 'would leave the model to the instance configuration and the binding would not mean what it says.'
			);
		}

	}//end assertWholePair()

	/**
	 * A required residency is empty or one an administrator may state.
	 *
	 * @param string $residency The residency, trimmed.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the residency is not declarable.
	 */
	private function assertDeclarableResidency(string $residency): void {
		if ($residency !== ''
			&& in_array($residency, ProviderResidencyRegistry::DECLARABLE_RESIDENCIES, true) === false
		) {
			throw new InvalidArgumentException(
				"Unsupported residency '{$residency}' — must be one of: "
				. implode(', ', ProviderResidencyRegistry::DECLARABLE_RESIDENCIES)
			);
		}

	}//end assertDeclarableResidency()

	/**
	 * What the feature register shows about where each feature's runs will go: the
	 * provider it will use, where it was resolved from, and the residency of that
	 * provider. What leaves the building is then readable in one place.
	 *
	 * @param FeatureProviderResolver $resolver Resolves each feature's effective binding.
	 *
	 * @return array<int, array<string, mixed>> One row per feature.
	 *
	 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-a-split-deployment-must-be-expressible-as-configuration
	 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
	 */
	public function overview(FeatureProviderResolver $resolver): array {
		$rows     = [];
		$policies = [];
		foreach ($this->features->listFeatures() as $feature) {
			$data = $feature->getObject();
			$organisation = (string)($feature->getOrganisation() ?? '');

			// The listed object is the feature: resolving it by slug again read the register once per row,
			// and the organisation's policy is read once per organisation, not once per feature.
			$binding = $resolver->bindingForFeature(
				data: $data,
				policy: function () use (&$policies, $organisation): array {
					if (array_key_exists($organisation, $policies) === false) {
						$policies[$organisation] = $this->modelPolicy->effectivePolicyFor(organisation: $organisation);
					}

					return $policies[$organisation];
				}
			);
			$rows[] = $this->overviewRow(feature: $feature, data: $data, binding: $binding);
		}//end foreach

		return $rows;
	}//end overview()

	/**
	 * One overview row: the feature, its effective binding and that provider's residency.
	 *
	 * @param ObjectEntity $feature The feature object.
	 * @param array<string, mixed> $data The feature's data.
	 * @param array<string, mixed> $binding The feature's effective binding.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-a-split-deployment-must-be-expressible-as-configuration
	 */
	private function overviewRow(ObjectEntity $feature, array $data, array $binding): array {
		$declaration = ['residency' => ProviderResidencyRegistry::RESIDENCY_UNDECLARED, 'location' => ''];
		if ($binding['provider'] !== null) {
			$declaration = $this->residency->forProvider(provider: $binding['provider']);
		}

		return [
			'id' => (string)($feature->getUuid() ?? ''),
			'slug' => (string)($data['slug'] ?? ''),
			'name' => (string)($data['name'] ?? ''),
			'provider' => $binding['provider'],
			'model' => $binding['model'],
			'source' => $binding['source'],
			'requiredResidency' => $binding['requiredResidency'],
			'residency' => $declaration['residency'],
			'location' => $declaration['location'],
		];
	}//end overviewRow()

	/**
	 * Refuse a binding the organisation's effective policy does not permit, naming
	 * the policy that forbids it.
	 *
	 * @param string $organisation The feature's organisation.
	 * @param string $provider The provider being bound.
	 * @param string $model The model being bound.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the pair is outside the effective policy.
	 */
	private function assertWithinPolicy(string $organisation, string $provider, string $model): void {
		if ($this->modelPolicy->isAllowed(organisation: $organisation, provider: $provider, model: $model) === true) {
			return;
		}

		$policy = $this->modelPolicy->effectivePolicyFor(organisation: $organisation);
		$orgLabel = $organisation;
		if ($orgLabel === '') {
			$orgLabel = '(instance-wide)';
		}

		throw new InvalidArgumentException(
			sprintf(
				"Refused by the model-policy check: the %s model policy for '%s' does not permit provider '%s' model '%s'.",
				(string)($policy['source'] ?? 'effective'),
				$orgLabel,
				$provider,
				$model
			)
		);

	}//end assertWithinPolicy()
}//end class
