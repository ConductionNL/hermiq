<?php

/**
 * Hermiq GuardrailPolicyReader.
 *
 * Lenient (non-throwing) reads of the stored GuardrailPolicy fields: garbage
 * falls back to the fully-open value instead of failing a read. Split out of
 * GuardrailPolicyService to keep that class within the method-count limit.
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
 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-organisation-guardrail-policy-with-a-fully-open-fallback
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Lenient readers for stored GuardrailPolicy fields.
 *
 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-organisation-guardrail-policy-with-a-fully-open-fallback
 */
class GuardrailPolicyReader {
	/**
	 * Allowed input/output PII action values.
	 *
	 * @var array<int, string>
	 */
	public const PII_ACTIONS = ['off', 'redact', 'block'];

	/**
	 * Allowed input prompt-injection action values.
	 *
	 * @var array<int, string>
	 */
	public const INJECTION_ACTIONS = ['off', 'block'];

	/**
	 * Allowed per-tool classification values.
	 *
	 * @var array<int, string>
	 */
	public const TOOL_CLASSIFICATIONS = ['auto', 'confirm', 'deny'];

	/**
	 * A lenient read of a stored `packageAllowlist`: the non-empty strings,
	 * trimmed; anything else reads as no list.
	 *
	 * @param mixed $raw The stored `packageAllowlist` value.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/specs/agent-workspace/spec.md#requirement-an-agent-installs-command-line-tools-only-from-an-allowlisted-registry-without-install-scripts-req-wksp-004
	 */
	public function lenientPackageAllowlist(mixed $raw): array {
		if (is_array($raw) === false) {
			return [];
		}

		$entries = [];
		foreach ($raw as $entry) {
			if (is_string($entry) === true && trim($entry) !== '') {
				$entries[] = trim($entry);
			}
		}

		return array_values(array_unique($entries));
	}//end lenientPackageAllowlist()

	/**
	 * A lenient (non-throwing) read of a stored `inputFilters` value — falls
	 * back to `off`/`off` for garbage rather than failing a read.
	 *
	 * @param mixed $raw The stored `inputFilters` value.
	 *
	 * @return array{piiAction:string,promptInjectionAction:string}
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-organisation-guardrail-policy-with-a-fully-open-fallback
	 */
	public function lenientInputFilters(mixed $raw): array {
		if (is_array($raw) === false) {
			$raw = [];
		}

		$piiAction = (string)($raw['piiAction'] ?? 'off');
		if (in_array($piiAction, self::PII_ACTIONS, true) === false) {
			$piiAction = 'off';
		}

		$injectionAction = (string)($raw['promptInjectionAction'] ?? 'off');
		if (in_array($injectionAction, self::INJECTION_ACTIONS, true) === false) {
			$injectionAction = 'off';
		}

		return ['piiAction' => $piiAction, 'promptInjectionAction' => $injectionAction];
	}//end lenientInputFilters()

	/**
	 * A lenient (non-throwing) read of a stored `outputFilters` value.
	 *
	 * @param mixed $raw The stored `outputFilters` value.
	 *
	 * @return array{piiAction:string}
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-organisation-guardrail-policy-with-a-fully-open-fallback
	 */
	public function lenientOutputFilters(mixed $raw): array {
		if (is_array($raw) === false) {
			$raw = [];
		}

		$piiAction = (string)($raw['piiAction'] ?? 'off');
		if (in_array($piiAction, self::PII_ACTIONS, true) === false) {
			$piiAction = 'off';
		}

		return ['piiAction' => $piiAction];
	}//end lenientOutputFilters()

	/**
	 * A lenient (non-throwing) read of a stored `toolPolicy` value.
	 *
	 * @param mixed $raw The stored `toolPolicy` value.
	 *
	 * @return list<array{toolId:string,classification:string}>
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-organisation-guardrail-policy-with-a-fully-open-fallback
	 */
	public function lenientToolPolicy(mixed $raw): array {
		if (is_array($raw) === false) {
			return [];
		}

		$out = [];
		foreach ($raw as $entry) {
			$policyEntry = $this->storedToolPolicyEntry(entry: $entry);
			if ($policyEntry !== null) {
				$out[] = $policyEntry;
			}
		}

		return $out;
	}//end lenientToolPolicy()

	/**
	 * Read one stored toolPolicy entry; a malformed one is skipped and an unknown
	 * classification reads as `auto`.
	 *
	 * @param mixed $entry The entry.
	 *
	 * @return array{toolId: string, classification: string}|null The entry, or null when skipped.
	 */
	private function storedToolPolicyEntry(mixed $entry): ?array {
		if (is_array($entry) === false) {
			return null;
		}

		$toolId = (string)($entry['toolId'] ?? '');
		if ($toolId === '') {
			return null;
		}

		$classification = (string)($entry['classification'] ?? 'auto');
		if (in_array($classification, self::TOOL_CLASSIFICATIONS, true) === false) {
			$classification = 'auto';
		}

		return ['toolId' => $toolId, 'classification' => $classification];

	}//end storedToolPolicyEntry()

	/**
	 * One stored policy in the shape the policy list answers: its own values,
	 * never the effective fallback, so a disabled policy reads as disabled.
	 * Without a source, an organisation-less policy is the instance default.
	 *
	 * @param ObjectEntity $policy The stored policy.
	 * @param string       $source `organisation` or `instance`; '' derives it.
	 *
	 * @return array<string, mixed> The shaped policy.
	 *
	 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md#requirement-the-guardrail-policy-page-is-manifest-config
	 */
	public function describe(ObjectEntity $policy, string $source = ''): array {
		$organisation = (string)($policy->getOrganisation() ?? '');
		$source       = $this->sourceOf(organisation: $organisation, source: $source);

		$data = $policy->getObject();

		return [
			'id' => (string)($policy->getUuid() ?? ''),
			'organisation' => $organisation,
			'source' => $source,
			'inputFilters' => $this->lenientInputFilters(raw: $data['inputFilters'] ?? []),
			'outputFilters' => $this->lenientOutputFilters(raw: $data['outputFilters'] ?? []),
			'toolPolicy' => $this->lenientToolPolicy(raw: $data['toolPolicy'] ?? []),
			'packageAllowlist' => $this->lenientPackageAllowlist(raw: $data['packageAllowlist'] ?? []),
			'enabled' => ($data['enabled'] ?? true) !== false,
		];
	}//end describe()

	/**
	 * What a policy applies as: the given source, else its organisation's own,
	 * or the instance default when it has no organisation.
	 *
	 * @param string $organisation The policy's organisation, '' for none.
	 * @param string $source       The source the caller already knows, '' to derive it.
	 *
	 * @return string The source: `organisation` or `instance` when derived.
	 */
	private function sourceOf(string $organisation, string $source): string {
		if ($source !== '') {
			return $source;
		}

		if ($organisation === '') {
			return 'instance';
		}

		return 'organisation';
	}//end sourceOf()
}//end class
