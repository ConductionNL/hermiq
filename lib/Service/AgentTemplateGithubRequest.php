<?php

/**
 * Hermiq AgentTemplateGithubRequest.
 *
 * The GitHub install and publish of one agent template request: validates the
 * repository coordinates, fetches or pushes the package and answers with the
 * response the route returns. Moved out of AgentTemplateController.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-install-a-discovered-template-through-the-existing-quarantine-gate
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Kernel\Contracts\AgentTemplateServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplateCatalogServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplatePushServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Installs a GitHub template or publishes one to GitHub for one request.
 *
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-install-a-discovered-template-through-the-existing-quarantine-gate
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
 */
final class AgentTemplateGithubRequest {
	/**
	 * Safe GitHub owner/repo pattern (agent-template-github-store), validated before
	 * any path interpolation on the search/install/publish endpoints — mirrors
	 * OpenBuild's `ShopController::OWNER_REPO_PATTERN` exactly.
	 *
	 * @var string
	 */
	private const OWNER_REPO_PATTERN = '/^[A-Za-z0-9._-]{1,100}$/';

	/**
	 * Safe git-ref pattern (agent-template-github-store).
	 *
	 * @var string
	 */
	private const REF_PATTERN = '/^[A-Za-z0-9._\/-]{1,255}$/';

	/**
	 * Constructor.
	 *
	 * @param IRequest                              $request         The request carrying owner, repo, ref, visibility and credentialId.
	 * @param AgentTemplateServiceInterface         $templateService The template read/write path.
	 * @param GitHubTemplateCatalogServiceInterface $catalogService  GitHub fetch.
	 * @param GitHubTemplatePushServiceInterface    $pushService     GitHub publish.
	 * @param LoggerInterface                       $logger          PSR-3 logger.
	 */
	public function __construct(
		private readonly IRequest $request,
		private readonly AgentTemplateServiceInterface $templateService,
		private readonly GitHubTemplateCatalogServiceInterface $catalogService,
		private readonly GitHubTemplatePushServiceInterface $pushService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Install the requested repository's template: refuse invalid coordinates (400), else fetch and import it.
	 *
	 * @param string $userId The caller's UID.
	 *
	 * @return JSONResponse 201 with the created (quarantined) template; 400/404/500 on failure.
	 *
	 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-install-a-discovered-template-through-the-existing-quarantine-gate
	 */
	public function installTemplate(string $userId): JSONResponse {
		$refusal = $this->githubCoordinatesRefusal();
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->installFromGithub(userId: $userId);
	}//end installTemplate()

	/**
	 * Publish a template to the requested new repository: refuse an incomplete request, else push and record it.
	 *
	 * @param string $id     The AgentTemplate UUID.
	 * @param string $userId The caller's UID.
	 *
	 * @return JSONResponse 201 with {repoUrl, commitSha}; 400/404/422/500/503 on failure.
	 *
	 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
	 */
	public function publish(string $id, string $userId): JSONResponse {
		return $this->publishRequestRefusal() ?? $this->publishTemplate(id: $id, userId: $userId);
	}//end publish()


	/**
	 * Refuse GitHub coordinates (owner, repo, optional ref) that do not match the
	 * allowed patterns, before any GitHub call.
	 *
	 * @return JSONResponse|null The 400 refusal, or null when the coordinates are valid.
	 */
	private function githubCoordinatesRefusal(): ?JSONResponse {
		$owner = $this->stringParam(key: 'owner');
		$repo = $this->stringParam(key: 'repo');
		$ref = $this->nonEmptyStringParam(key: 'ref');
		if ($this->isValidRepo(owner: $owner, repo: $repo) === false) {
			return new JSONResponse(['error' => 'invalid_repo'], Http::STATUS_BAD_REQUEST);
		}

		if ($ref !== null && preg_match(self::REF_PATTERN, $ref) !== 1) {
			return new JSONResponse(['error' => 'invalid_ref'], Http::STATUS_BAD_REQUEST);
		}

		return null;

	}//end githubCoordinatesRefusal()

	/**
	 * Fetch the requested repository's template package and import it.
	 *
	 * @param string $userId The caller's UID.
	 *
	 * @return JSONResponse 201 with the created (quarantined) template; 404 or 500 on failure.
	 */
	private function installFromGithub(string $userId): JSONResponse {
		try {
			$package = $this->catalogService->fetchTemplateFile(
				owner: $this->stringParam(key: 'owner'),
				repo: $this->stringParam(key: 'repo'),
				ref: $this->nonEmptyStringParam(key: 'ref'),
				actingUserId: $userId,
				credentialId: $this->nonEmptyStringParam(key: 'credentialId')
			);
			return $this->importGithubPackage(package: $package, userId: $userId);
		} catch (DoesNotExistException $e) {
			// An unknown OpenRegister object: ApiContractMiddleware answers 404.
			throw $e;
		} catch (Throwable $e) {
			$this->logger->error('Hermiq agent-template github install failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Install failed'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

	}//end installFromGithub()

	/**
	 * Import a fetched package through the unchanged hub import path, so it lands
	 * quarantined and content-scanned.
	 *
	 * @param string|null $package The fetched package, or null when it was unreachable.
	 * @param string $userId The caller's UID.
	 *
	 * @return JSONResponse 201 with the created template, or 404 when nothing was fetched.
	 */
	private function importGithubPackage(?string $package, string $userId): JSONResponse {
		if ($package === null) {
			return new JSONResponse(['error' => GitHubTemplateCatalogServiceInterface::OUTCOME_UNREACHABLE], Http::STATUS_NOT_FOUND);
		}

		$template = $this->templateService->importPackage(package: $package, source: 'hub', createdBy: $userId);
		$data = $template->getObject();
		$data['uuid'] = (string)$template->getUuid();
		return new JSONResponse($data, Http::STATUS_CREATED);

	}//end importGithubPackage()

	/**
	 * Refuse a publish request whose target repository does not match the allowed
	 * pattern (400) or that names no broker credential (422).
	 *
	 * @return JSONResponse|null The refusal, or null when the request is complete.
	 */
	private function publishRequestRefusal(): ?JSONResponse {
		if ($this->isValidRepo(owner: $this->stringParam(key: 'owner'), repo: $this->stringParam(key: 'repo')) === false) {
			return new JSONResponse(['error' => 'invalid_repo'], Http::STATUS_BAD_REQUEST);
		}

		if ($this->stringParam(key: 'credentialId') === '') {
			return new JSONResponse(['error' => 'A broker credentialId is required to publish'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return null;

	}//end publishRequestRefusal()

	/**
	 * Publish a template the caller can see and record the provenance on success.
	 *
	 * Tenant-scoped read: a template outside the caller's organisation's visibility
	 * is 404, identical to show()/update()'s existing behaviour (never a 403 that
	 * would confirm existence).
	 *
	 * @param string $id The AgentTemplate UUID.
	 * @param string $userId The caller's UID.
	 *
	 * @return JSONResponse 201 with `{repoUrl, commitSha}`; 404/422/500/503 on failure.
	 */
	private function publishTemplate(string $id, string $userId): JSONResponse {
		$package = $this->templateService->exportTemplate(templateId: $id);
		if ($package === null) {
			return new JSONResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
		}

		if ($this->pushService->isBrokerAvailable() === false) {
			return new JSONResponse(['error' => 'The GitHub credential broker is not available'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$pushed = $this->pushPackage(package: $package, userId: $userId);
		if ($pushed instanceof JSONResponse) {
			return $pushed;
		}

		$this->recordGithubProvenance(id: $id);
		return new JSONResponse($pushed, Http::STATUS_CREATED);

	}//end publishTemplate()

	/**
	 * Push a package to the requested new repository; a refusal from the push service
	 * is answered with its own message (422), any other failure with 500.
	 *
	 * @param string $package The exported package.
	 * @param string $userId The caller's UID.
	 *
	 * @return array<string, mixed>|JSONResponse The push result, or the failure response.
	 */
	private function pushPackage(string $package, string $userId): array|JSONResponse {
		try {
			return $this->pushToGithub(package: $package, userId: $userId);
		} catch (RuntimeException $e) {
			$this->logger->warning('Hermiq agent-template github publish refused: ' . $e->getMessage());
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (DoesNotExistException $e) {
			// An unknown OpenRegister object: ApiContractMiddleware answers 404.
			throw $e;
		} catch (Throwable $e) {
			$this->logger->error('Hermiq agent-template github publish failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Publish failed'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

	}//end pushPackage()

	/**
	 * Push a package to the repository, visibility and credential the request names.
	 *
	 * @param string $package The exported package.
	 * @param string $userId The caller's UID.
	 *
	 * @return array<string, mixed> The push result (`{repoUrl, commitSha}`).
	 */
	private function pushToGithub(string $package, string $userId): array {
		$target = new GitHubRepoTarget(owner: $this->stringParam(key: 'owner'), repo: $this->stringParam(key: 'repo'));

		return $this->pushService->push(
			package: $package,
			target: $target,
			credential: $target->withCredential(credentialId: $this->stringParam(key: 'credentialId'), actingUserId: $userId),
			visibility: $this->visibilityParam()
		);

	}//end pushToGithub()

	/**
	 * Record `githubOwner`/`githubRepo`/`publishedAt` on a published template —
	 * provenance only, never round-tripped through the exported package.
	 *
	 * @param string $id The AgentTemplate UUID.
	 *
	 * @return void
	 */
	private function recordGithubProvenance(string $id): void {
		$this->templateService->update(
			templateId: $id,
			payload: [
				'githubOwner' => $this->stringParam(key: 'owner'),
				'githubRepo' => $this->stringParam(key: 'repo'),
				'publishedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c'),
			]
		);

	}//end recordGithubProvenance()

	/**
	 * The requested repository visibility: `public` or `private`, `private` otherwise.
	 *
	 * @return string The visibility.
	 */
	private function visibilityParam(): string {
		$visibility = (string)($this->request->getParam('visibility') ?? 'private');
		if (in_array($visibility, ['public', 'private'], true) === false) {
			return 'private';
		}

		return $visibility;

	}//end visibilityParam()

	/**
	 * Whether a GitHub owner and repository name both match the allowed pattern.
	 *
	 * @param string $owner The GitHub owner.
	 * @param string $repo The repository name.
	 *
	 * @return bool True when both are valid.
	 */
	private function isValidRepo(string $owner, string $repo): bool {
		return preg_match(self::OWNER_REPO_PATTERN, $owner) === 1 && preg_match(self::OWNER_REPO_PATTERN, $repo) === 1;

	}//end isValidRepo()

	/**
	 * A request parameter as a string, `''` when absent.
	 *
	 * @param string $key The parameter name.
	 *
	 * @return string The parameter value.
	 */
	private function stringParam(string $key): string {
		return (string)($this->request->getParam($key) ?? '');

	}//end stringParam()

	/**
	 * A request parameter when it is a non-empty string, null otherwise.
	 *
	 * @param string $key The parameter name.
	 *
	 * @return string|null The parameter value, or null.
	 */
	private function nonEmptyStringParam(string $key): ?string {
		$value = $this->request->getParam($key);
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;

	}//end nonEmptyStringParam()
}//end class
