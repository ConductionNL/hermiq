<?php

/**
 * Hermiq: The project a new conversation starts in.
 *
 * Split out of SessionController, which keeps the routes and their order of checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\MemoryServiceInterface;
use OCP\AppFramework\Http\JSONResponse;

/**
 * The project a new conversation starts in.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class SessionProjects {

	/**
	 * Constructor.
	 *
	 * @param MemoryServiceInterface|null $memoryService Ensures a project's memory; null skips it.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ?MemoryServiceInterface $memoryService = null,
	) {
	}//end __construct()

	/**
	 * The session start in its project, with the project's memory named; unchanged without a project.
	 *
	 * @param array{agentId: string, title: mixed, metadata: mixed}  $start   The session start.
	 * @param array{projectKey: string, projectName: string}|null    $project The requested project, or null.
	 *
	 * @return array{agentId: string, title: mixed, metadata: mixed, projectKey?: string}
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
	 */
	public function inProject(array $start, ?array $project): array {
		if ($project === null) {
			return $start;
		}

		$this->memoryService?->ensureProjectMemory(
			agentId: $start['agentId'],
			projectKey: $project['projectKey'],
			projectName: $project['projectName']
		);

		return $start + ['projectKey' => $project['projectKey']];
	}//end inProject()

	/**
	 * The 400 answer to a malformed project key.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
	 */
	public function invalidProjectResponse(): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'Invalid project',
				'message' => 'A project key is a short slug of lower-case letters, digits and hyphens.',
			],
			statusCode: 400
		);
	}//end invalidProjectResponse()
}//end class
