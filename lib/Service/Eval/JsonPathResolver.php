<?php

/**
 * Hermiq JsonPathResolver.
 *
 * Reads the value at a simple dot/bracket path in decoded JSON, for the
 * `jsonPathEquals` eval expectation.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Eval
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
 * @spec openspec/specs/agent-evals/spec.md#requirement-deterministic-scoring
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Eval;

/**
 * Resolves a simple dot/bracket JSON path (e.g. `result.status` or
 * `items[0].name`). Not a full JSONPath implementation (no wildcards, filters or
 * recursive descent): the eval brief scopes this to a dependency-free assertion.
 *
 * @spec openspec/specs/agent-evals/spec.md#requirement-deterministic-scoring
 */
final class JsonPathResolver {
	/**
	 * The value at a path as the string an expectation compares against: a scalar
	 * as itself, anything else as its JSON encoding.
	 *
	 * @param array<mixed> $data The decoded JSON data.
	 * @param string $path The dot/bracket path (a leading `$.` is stripped).
	 *
	 * @return string|null The value, or null when a segment does not resolve.
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-deterministic-scoring
	 */
	public function valueAt(array $data, string $path): ?string {
		[$found, $value] = $this->resolve(data: $data, path: $path);
		if ($found === false) {
			return null;
		}

		if (is_scalar($value) === true) {
			return (string)$value;
		}

		return (string)json_encode($value);
	}//end valueAt()

	/**
	 * Walk the path's segments through the data.
	 *
	 * @param array<mixed> $data The decoded JSON data.
	 * @param string $path The dot/bracket path (a leading `$.` is stripped).
	 *
	 * @return array{0:bool,1:mixed} `[found, value]`; found is false when any
	 *                               segment does not resolve or the path is empty.
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-deterministic-scoring
	 */
	public function resolve(array $data, string $path): array {
		$segments = $this->segments(path: ltrim(ltrim($path, '$'), '.'));
		if ($segments === []) {
			return [false, null];
		}

		$cursor = $data;
		foreach ($segments as $segment) {
			if (is_array($cursor) === false || array_key_exists($segment, $cursor) === false) {
				return [false, null];
			}

			$cursor = $cursor[$segment];
		}

		return [true, $cursor];
	}//end resolve()

	/**
	 * Split a path into keys and list indexes: `items[0].name` is items, 0, name.
	 *
	 * @param string $path The path without its leading `$.`.
	 *
	 * @return list<string|int> The segments; empty for an empty path.
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-deterministic-scoring
	 */
	private function segments(string $path): array {
		$segments = [];
		foreach (explode('.', $path) as $part) {
			while (preg_match('/^([^\[\]]*)\[(\d+)\](.*)$/', $part, $matches) === 1) {
				if ($matches[1] !== '') {
					$segments[] = $matches[1];
				}

				$segments[] = (int)$matches[2];
				$part       = $matches[3];
			}

			if ($part !== '') {
				$segments[] = $part;
			}
		}

		return $segments;
	}//end segments()
}//end class
