<?php

/**
 * A stage's PRIVATE target, fetched through the broker as an archive.
 *
 * Task 10 of exapp-stage-workload, option (b) (app lane hermiq, 5 Dec 2026): the
 * brokered forge credential is a host-locked proxy credential, so no token can
 * reach the ExApp to clone a private target. The broker fetches the target's
 * `GET /repos/{owner}/{name}/tarball/{ref}` server-side, under the same
 * `GET /repos/*` rule as the tool tree, and only the bytes cross as
 * `targetTarball`. No forge secret reaches the container.
 *
 * The price is the git history: an archive has none, so a stage that pushes
 * cannot take this path and is refused here rather than after its command ran.
 * A stage that asked for the archive and cannot have it is refused too: a
 * fallback clone would fail later with git's words about a repository it was
 * never meant to clone.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use Closure;
use RuntimeException;

/**
 * Adds a stage's target archive to its payload, or refuses the stage.
 *
 * @spec openspec/changes/exapp-stage-workload/specs/exapp-stage-workload/spec.md
 */
final class StageTargetArchive {

	/**
	 * The archive of one stage's target.
	 *
	 * @param StageRequest $request The stage.
	 */
	public function __construct(
		private readonly StageRequest $request,
	) {
	}//end __construct()

	/**
	 * The payload with `targetTarball` when the stage asks for its target as an archive.
	 *
	 * @param array $params The payload so far.
	 * @param Closure $fetch Fetches the target's archive at a ref through the broker:
	 *                       `fn (string $ref): ?string`, base64 or null.
	 *
	 * @return array The payload, unchanged for a cloned target.
	 *
	 * @throws RuntimeException When the stage pushes, names no broker credential, or the
	 *                          archive could not be fetched.
	 *
	 * @spec openspec/changes/exapp-stage-workload/specs/exapp-stage-workload/spec.md
	 */
	public function addTo(array $params, Closure $fetch): array {
		if ($this->request->options->targetIsArchive() === false) {
			return $params;
		}

		$this->refuseUnfetchable();

		$tarball = $fetch($this->ref());
		if ($tarball === null) {
			throw new RuntimeException(
				'The workload could not be run: the target archive could not be fetched through the broker.'
			);
		}

		$params['targetTarball'] = $tarball;

		return $params;
	}//end addTo()

	/**
	 * Refuse a stage whose target cannot come as an archive: one that pushes, or one without
	 * a broker credential to fetch it with.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the stage cannot take the archive path.
	 */
	private function refuseUnfetchable(): void {
		if ($this->request->options->push !== []) {
			throw new RuntimeException(
				'The workload could not be run: a stage whose target is fetched as an archive cannot push, '
				. 'because the archive carries no git history.'
			);
		}

		if ($this->request->options->credentialId === '') {
			throw new RuntimeException(
				'The workload could not be run: fetching the target as an archive needs a broker credential.'
			);
		}
	}//end refuseUnfetchable()

	/**
	 * The ref the target is archived at: the stage's ref, or HEAD when it names none.
	 *
	 * @return string
	 */
	private function ref(): string {
		if ($this->request->ref !== '') {
			return $this->request->ref;
		}

		return 'HEAD';
	}//end ref()
}//end class
