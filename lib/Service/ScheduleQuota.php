<?php

/**
 * Hermiq schedule quota, read from OpenRegister's per-organisation object quota.
 *
 * The Schedule schema declares `x-openregister-quota: {"perOrganisation": N}`;
 * OpenRegister refuses a create past it and counts the organisation's real total.
 * This class reads that cap and count for the caller's active organisation.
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
 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Repair\Support\RegisterScopedSchema;
use OCP\App\IAppManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The schedule cap and count OpenRegister enforces, or null when it enforces none.
 *
 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
 */
class ScheduleQuota {

	/**
	 * Hermiq's register slug.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * The schedule schema slug.
	 *
	 * @var string
	 */
	private const SCHEDULE_SCHEMA = 'schedule';

	/**
	 * OpenRegister's quota service, resolved lazily (absent on an older OpenRegister).
	 *
	 * @var string
	 */
	private const QUOTA_SERVICE = 'OCA\OpenRegister\Service\Quota\ObjectQuotaServiceInterface';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container   Resolves OpenRegister's mappers and quota service.
	 * @param RegisterScopedSchema $schemas     Resolves hermiq's own schedule schema.
	 * @param IUserSession         $userSession The caller.
	 * @param LoggerInterface      $logger      Logs a failed read.
	 * @param IAppManager          $appManager  Tells whether OpenRegister is installed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly RegisterScopedSchema $schemas,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		private readonly IAppManager $appManager,
	) {
	}//end __construct()

	/**
	 * The caller's organisation's schedule count and the cap the schema declares.
	 *
	 * @return array{count: int, limit: int}|null Null when OpenRegister is not installed
	 *                                            or has no quota service, the schema declares no cap, or
	 *                                            the caller has no organisation.
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
	 */
	public function status(): ?array {
		$uid = (string)$this->userSession->getUser()?->getUID();
		if ($uid === '' || $this->appManager->isInstalled('openregister') === false) {
			return null;
		}

		if (interface_exists(self::QUOTA_SERVICE) === false) {
			return null;
		}

		// Hermiq's own container answers has() false for another app's service,
		// while get() resolves it through the server container; so get() it.
		try {
			return $this->organisationStatus(uid: $uid);
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] schedule quota could not be read from OpenRegister: ' . $e->getMessage());
			return null;
		}
	}//end status()

	/**
	 * The quota status of the user's active organisation, or null when it has none or the schema is absent.
	 *
	 * @param string $uid The signed-in user.
	 *
	 * @return array{count: int, limit: int}|null The status.
	 *
	 * @throws Throwable When OpenRegister cannot be read.
	 *
	 * @psalm-suppress UnusedMethod Psalm cannot see the call: it treats the interface_exists() guard in status() as always false.
	 */
	private function organisationStatus(string $uid): ?array {
		$organisation = (string)($this->container->get('OCA\OpenRegister\Db\OrganisationMapper')
			->getActiveOrganisationWithFallback($uid) ?? '');
		$schemaId = $this->schemas->idFor(registerSlug: self::REGISTER_SLUG, schemaSlug: self::SCHEDULE_SCHEMA);
		if ($organisation === '' || $schemaId === null) {
			return null;
		}

		return $this->countAndLimit(organisation: $organisation, schemaId: $schemaId);
	}//end organisationStatus()

	/**
	 * The organisation's schedule count against the cap the schedule schema declares.
	 *
	 * @param string     $organisation The organisation's uuid.
	 * @param string $schemaId     The schedule schema's id.
	 *
	 * @return array{count: int, limit: int}|null Null when the schema declares no cap.
	 *
	 * @psalm-suppress UnusedMethod Psalm cannot see the call: it treats the interface_exists() guard in status() as always false.
	 */
	private function countAndLimit(string $organisation, string $schemaId): ?array {
		$schema = $this->container->get('OCA\OpenRegister\Db\SchemaMapper')
			->find(id: $schemaId, _rbac: false, _multitenancy: false);
		$quota  = $this->container->get(self::QUOTA_SERVICE);
		$limit  = $quota->limitFor(schema: $schema);
		if ($limit === null) {
			return null;
		}

		$register = $this->container->get('OCA\OpenRegister\Db\RegisterMapper')
			->find(id: self::REGISTER_SLUG, _rbac: false, _multitenancy: false);

		return [
			'count' => $quota->count(registerId: (int)$register->getId(), schema: $schema, organisationUuid: $organisation),
			'limit' => $limit,
		];
	}//end countAndLimit()
}//end class
