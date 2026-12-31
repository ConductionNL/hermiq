<?php

/**
 * The flat form fields of a guardrail policy, mapped onto its stored shape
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
 *
 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md#requirement-the-guardrail-policy-page-is-manifest-config
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

/**
 * A manifest form page edits flat fields, while a policy stores its filters as
 * nested objects. This maps between the two: `inputPiiAction`,
 * `promptInjectionAction` and `outputPiiAction` on one side,
 * `inputFilters.piiAction`, `inputFilters.promptInjectionAction` and
 * `outputFilters.piiAction` on the other. A flat key wins over its nested
 * twin: the form page sends the record it loaded back with the user's edits,
 * so the nested objects it carries are the values from before the edit.
 *
 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md#requirement-the-guardrail-policy-page-is-manifest-config
 */
class GuardrailPolicyFormPayload {
	/**
	 * Flat form key to the nested filter key it stands for.
	 */
	private const FLAT = [
		'inputPiiAction' => ['inputFilters', 'piiAction'],
		'promptInjectionAction' => ['inputFilters', 'promptInjectionAction'],
		'outputPiiAction' => ['outputFilters', 'piiAction'],
	];

	/**
	 * The payload with the flat form keys folded into the nested filters.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md#requirement-the-guardrail-policy-page-is-manifest-config
	 */
	public function nested(array $payload): array {
		foreach (self::FLAT as $flat => [$group, $key]) {
			if (array_key_exists($flat, $payload) === false) {
				continue;
			}

			$filters         = (array)($payload[$group] ?? []);
			$filters[$key]   = $payload[$flat];
			$payload[$group] = $filters;
			unset($payload[$flat]);
		}

		return $payload;
	}//end nested()

	/**
	 * The shaped policy with the flat form keys beside its nested filters, so
	 * a form page opens with them filled.
	 *
	 * @param array<string, mixed> $policy The shaped policy.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md#requirement-the-guardrail-policy-page-is-manifest-config
	 */
	public function flat(array $policy): array {
		foreach (self::FLAT as $flat => [$group, $key]) {
			$policy[$flat] = ((array)($policy[$group] ?? []))[$key] ?? 'off';
		}

		return $policy;
	}//end flat()
}//end class
