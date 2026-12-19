<?php

/**
 * Hermiq CheckoutRequest.
 *
 * What a run asks to open: the repository and ref it names, and the clone URL
 * and history depth the server resolved for it.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Workspace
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
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-model-never-learns-a-filesystem-path
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Workspace;

/**
 * One checkout a run asks for.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-model-never-learns-a-filesystem-path
 */
final class CheckoutRequest {

	/**
	 * The server-resolved clone URL.
	 *
	 * @var string
	 */
	public string $cloneUrl = '';

	/**
	 * The history depth asked for (clamped when cloning).
	 *
	 * @var int
	 */
	public int $depth = 1;

	/**
	 * Build the request.
	 *
	 * @param string $repository The forge-relative slug.
	 * @param string $ref        The branch or tag.
	 */
	public function __construct(
		public readonly string $repository,
		public readonly string $ref,
	) {
	}//end __construct()

	/**
	 * Refuse a checkout that differs from the one a workspace already holds.
	 *
	 * @param array<string, mixed> $meta The workspace metadata.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException When the repository or ref differs.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-model-never-learns-a-filesystem-path
	 */
	public function assertMatches(array $meta): void {
		if ($meta['repository'] !== $this->repository || $meta['ref'] !== $this->ref) {
			throw new WorkspaceException(
				errorCode: WorkspaceException::INVALID_ARGUMENT,
				message: 'This run already has a workspace on another repository or ref. One run works on one checkout.'
			);
		}
	}//end assertMatches()

	/**
	 * The metadata of a freshly opened workspace.
	 *
	 * @param string $runKey The workspace key.
	 * @param int    $now    The current time.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionWorkspaceKey is a pure static helper with no state to inject.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-model-never-learns-a-filesystem-path
	 */
	public function freshMeta(string $runKey, int $now): array {
		$meta = [
			'repository' => $this->repository,
			'ref' => $this->ref,
			'createdAt' => $now,
			'lastUsedAt' => $now,
		];

		$conversationId = SessionWorkspaceKey::conversationOf(key: $runKey);
		if ($conversationId !== null) {
			$meta['lifetime']       = SessionWorkspaceKey::MODE_SESSION;
			$meta['conversationId'] = $conversationId;
		}

		return $meta;
	}//end freshMeta()
}//end class
