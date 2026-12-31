<?php

/**
 * Hermiq StageResultMapper.
 *
 * Maps the stage runner's response body onto a stage result: an allowlist of
 * the keys a flow may see (exitCode, output, ref, files, push). Split out of
 * StageDispatchService, which keeps a protected mapResult() seam over it.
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
 * @spec openspec/changes/exapp-stage-workload/specs/exapp-stage-workload/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use RuntimeException;

/**
 * The runner's answer read as a stage result.
 *
 * @spec openspec/changes/exapp-stage-workload/specs/exapp-stage-workload/spec.md
 */
final class StageResultMapper {

	/**
	 * Map the runner's response body onto a stage result.
	 *
	 * A body that is not a stage result throws; a command that ran and exited
	 * non-zero is the result and is returned. `files` and `push` are ABSENT,
	 * not null, when the runner sent none, so "this stage does not write" stays
	 * distinguishable from "this stage wrote nothing".
	 *
	 * @param string $body The raw response body from the runner.
	 *
	 * @return array{exitCode: int, output: string, ref: string, files?: array, push?: array}
	 *         The stage result.
	 *
	 * @throws RuntimeException When the body is not a stage result.
	 *
	 * @spec openspec/changes/exapp-stage-workload/specs/exapp-stage-workload/spec.md
	 */
	public function map(string $body): array {
		$decoded = json_decode($body, true);
		if (is_array($decoded) === false || array_key_exists('exitCode', $decoded) === false) {
			throw new RuntimeException('The runner answered with something that is not a stage result.');
		}

		$result = [
			'exitCode' => (int)$decoded['exitCode'],
			'output' => (string)($decoded['output'] ?? ''),
			'ref' => (string)($decoded['ref'] ?? ''),
		];

		// The collected artefacts, kept under the key the runner used; dropping
		// them would make `collect` a no-op that still looks like it works.
		if (is_array(($decoded['files'] ?? null)) === true) {
			$result['files'] = $decoded['files'];
		}

		if (is_array(($decoded['push'] ?? null)) === true) {
			$result['push'] = [
				'pushed' => (bool)($decoded['push']['pushed'] ?? false),
				'branch' => (string)($decoded['push']['branch'] ?? ''),
				'commit' => (string)($decoded['push']['commit'] ?? ''),
				'files' => array_values((array)($decoded['push']['files'] ?? [])),
			];
		}

		return $result;
	}//end map()
}//end class
