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
use OCA\Hermiq\Service\MemoryService;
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

	/**
	 * The project a new session asks for: none (null), a key and name, or false
	 * when the key is malformed. A new project may be named without a key; its
	 * key is then made from the name.
	 *
	 * @param array<string, mixed> $data The request parameters (`projectKey`, `projectName`).
	 *
	 * @return array{projectKey: string, projectName: string}|false|null
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) MemoryService is used through its static API (a pure helper or
	 * named constructor) with no state to inject.
	 */
	public function requestedProject(array $data): array|false|null {
		$key  = trim((string)($data['projectKey'] ?? ''));
		$name = trim((string)($data['projectName'] ?? ''));
		if ($key === '' && $name === '') {
			return null;
		}

		if ($key === '') {
			$key = $this->projectKeyFromName(name: $name);
		}

		if (MemoryService::isProjectKey(key: $key) === false) {
			return false;
		}

		return ['projectKey' => $key, 'projectName' => mb_substr($name, 0, 200)];
	}//end requestedProject()

	/**
	 * A project key made from a readable name: lower case, letters and digits
	 * kept, everything else one hyphen, at most 64 characters.
	 *
	 * @param string $name The project's name.
	 *
	 * @return string The key; '' when the name has no letter or digit.
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
	 */
	public function projectKeyFromName(string $name): string {
		$ascii = $name;
		if (function_exists('iconv') === true) {
			$converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
			if ($converted !== false) {
				$ascii = $converted;
			}
		}

		$slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');

		return rtrim(substr($slug, 0, 64), '-');
	}//end projectKeyFromName()
}//end class
