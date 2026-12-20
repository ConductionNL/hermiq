<?php

/**
 * Hermiq AgentTemplateOwnership.
 *
 * Whether the caller may write an agent template: its owner, or an instance
 * admin acting as custodian of a seeded one.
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
 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-agenttemplate-carries-no-secrets-and-no-tenant-data
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\Contracts\AgentTemplateServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The write guard of the agent template routes, moved out of AgentTemplateController.
 *
 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-agenttemplate-carries-no-secrets-and-no-tenant-data
 */
final class AgentTemplateOwnership {

	/**
	 * Constructor.
	 *
	 * @param IUserSession                $userSession   Resolves the requesting user.
	 * @param ObjectService               $objectService OpenRegister object read.
	 * @param SeedCustodyServiceInterface $seedCustody   Owner-or-seed-custodian check.
	 * @param LoggerInterface             $logger        PSR-3 logger.
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly ObjectService $objectService,
		private readonly SeedCustodyServiceInterface $seedCustody,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * IDOR guard for `update()`/`destroy()`: the caller must own the template, or
	 * be an instance admin acting as custodian of a `__system__`-seeded one (the
	 * seeded starter templates have no human owner, so without the custodian arm
	 * nobody could ever curate them). Same predicate the owner-guarded skill
	 * routes already use.
	 *
	 * A refusal is a 404, never a 403 — the gallery is org-readable, but who owns
	 * a template is not something a non-owner needs confirmed.
	 *
	 * @param string $templateId The AgentTemplate UUID taken off the URL.
	 *
	 * @return bool True when the caller may write this template.
	 *
	 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-agenttemplate-carries-no-secrets-and-no-tenant-data
	 */
	public function mayWrite(string $templateId): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}

		try {
			// Read through OpenRegister directly (ADR-022/ADR-083) — the tenant-scoped
			// read defaults `_rbac`/`_multitenancy` to TRUE, so a template outside the
			// caller's tenant never reaches the ownership comparison below.
			$template = $this->objectService->find(
				id: $templateId,
				options: new ObjectFindOptions(
					register: AgentTemplateServiceInterface::REGISTER_SLUG,
					schema: AgentTemplateServiceInterface::TEMPLATE_SCHEMA
				)
			);
		} catch (Throwable $e) {
			// `ObjectService::find()` throws when the object is absent and this
			// guard runs OUTSIDE the caller's try block — an escape would be a
			// framework 500 on a #[NoAdminRequired] route (gate-49).
			$this->logger->warning(
				'Hermiq agent-template lookup failed for ' . $templateId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}

		if (($template instanceof ObjectEntity) === false) {
			return false;
		}

		return $this->seedCustody->actsAsOwner(owner: $template->getOwner(), uid: $user->getUID());
	}//end mayWrite()
}//end class
