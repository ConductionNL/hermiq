<?php

/**
 * Hermiq's organisation kill switch on OpenRegister's organisation halt.
 *
 * OpenRegister keeps one list of halts, each scoped to an organisation and an app
 * (organisation-capability-halt). Its OrganisationHaltCheck refuses every flow step
 * whose node type starts with `hermiq.` for a halted organisation. Hermiq engages and
 * releases its halt there, and reads it back for the work it checks outside flows.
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
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-the-tenant-kill-switch-reaches-every-hermiq-flow-hop
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Engage, release and read hermiq's halts in OpenRegister. Every call is fail-soft:
 * on an OpenRegister without the halt service nothing happens and nothing is halted,
 * and the tenant control record stays the switch.
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-the-tenant-kill-switch-reaches-every-hermiq-flow-hop
 */
class OrganisationHalts {

	/**
	 * The app a hermiq halt is scoped to; its node-type prefix defaults to `hermiq.`.
	 *
	 * @var string
	 */
	public const APP = 'hermiq';

	/**
	 * The reason written when the switch is engaged without one.
	 *
	 * @var string
	 */
	public const DEFAULT_REASON = 'Agent work stopped in hermiq\'s organisation controls.';

	/**
	 * OpenRegister's halt service.
	 *
	 * @var string
	 */
	private const SERVICE = 'OCA\OpenRegister\Service\Flow\Oversight\OrganisationHaltServiceInterface';

	/**
	 * OpenRegister's engage request.
	 *
	 * @var string
	 */
	private const REQUEST = 'OCA\OpenRegister\Service\Flow\Oversight\HaltRequest';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's halt service.
	 * @param LoggerInterface    $logger    Logs a failed call.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The organisations with a hermiq halt in OpenRegister.
	 *
	 * @return array<int, string> The organisation uuids.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-the-tenant-kill-switch-reaches-every-hermiq-flow-hop
	 */
	public function haltedOrganisations(): array {
		$organisations = array_map(
			static fn (array $halt): string => (string)($halt['organisation'] ?? ''),
			$this->hermiqHalts(organisation: null)
		);

		return array_values(array_unique(array_filter($organisations, static fn (string $uuid): bool => $uuid !== '')));
	}//end haltedOrganisations()

	/**
	 * Engage the organisation's hermiq halt, unless one is already engaged.
	 *
	 * @param string      $organisation The organisation uuid.
	 * @param string|null $reason       Why; the default reason when empty.
	 *
	 * @return bool Whether a halt for the organisation is engaged afterwards.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-the-tenant-kill-switch-reaches-every-hermiq-flow-hop
	 */
	public function engage(string $organisation, ?string $reason): bool {
		$service = $this->service();
		if ($service === null || $organisation === '' || class_exists(self::REQUEST) === false) {
			return false;
		}

		if ($this->hermiqHalts(organisation: $organisation) !== []) {
			return true;
		}

		return $this->engageWith(
			service: $service,
			halt: ['organisation' => $organisation, 'reason' => self::reasonText(reason: $reason)]
		);
	}//end engage()

	/**
	 * Ask OpenRegister's halt service to engage a halt; a failure is logged, never thrown.
	 *
	 * @param object                                     $service The OpenRegister halt service.
	 * @param array{organisation: string, reason: string} $halt    The organisation and the reason.
	 *
	 * @return bool True when the halt was engaged.
	 */
	private function engageWith(object $service, array $halt): bool {
		try {
			$request = self::REQUEST;
			$service->engage(new $request(organisation: $halt['organisation'], app: self::APP, reason: $halt['reason']));
			return true;
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] could not engage the OpenRegister halt for ' . $halt['organisation'] . ': ' . $e->getMessage());
			return false;
		}
	}//end engageWith()

	/**
	 * The halt reason as given, or the default reason when none was given.
	 *
	 * @param string|null $reason The reason.
	 *
	 * @return string The reason text.
	 */
	private static function reasonText(?string $reason): string {
		$text = trim((string)$reason);
		if ($text === '') {
			return self::DEFAULT_REASON;
		}

		return $text;
	}//end reasonText()

	/**
	 * Release every hermiq halt of the organisation.
	 *
	 * @param string $organisation The organisation uuid.
	 *
	 * @return int How many halts were released.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-the-tenant-kill-switch-reaches-every-hermiq-flow-hop
	 */
	public function release(string $organisation): int {
		$service = $this->service();
		if ($service === null || $organisation === '') {
			return 0;
		}

		$released = 0;
		foreach ($this->hermiqHalts(organisation: $organisation) as $halt) {
			if ($this->releaseOne(service: $service, haltId: (string)($halt['id'] ?? '')) === true) {
				$released++;
			}
		}

		return $released;
	}//end release()

	/**
	 * Ask OpenRegister's halt service to release one halt; a failure is logged, never thrown.
	 *
	 * @param object $service The OpenRegister halt service.
	 * @param string $haltId  The halt id.
	 *
	 * @return bool True when the halt was released.
	 */
	private function releaseOne(object $service, string $haltId): bool {
		try {
			return ($service->release($haltId) === true);
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] could not release OpenRegister halt ' . $haltId . ': ' . $e->getMessage());
			return false;
		}
	}//end releaseOne()

	/**
	 * The hermiq halts, of one organisation or of all.
	 *
	 * @param string|null $organisation The organisation uuid, or null for all.
	 *
	 * @return array<int, array<string, string>> The halts.
	 */
	private function hermiqHalts(?string $organisation): array {
		$service = $this->service();
		if ($service === null) {
			return [];
		}

		try {
			$halts = $service->list($organisation);
		} catch (Throwable $e) {
			$this->logger->error('[hermiq] could not read OpenRegister halts: ' . $e->getMessage());
			return [];
		}

		return array_values(
			array_filter(
				$halts,
				static fn (mixed $halt): bool => is_array($halt) === true && ($halt['app'] ?? '') === self::APP
			)
		);
	}//end hermiqHalts()

	/**
	 * OpenRegister's halt service, or null on an OpenRegister without it.
	 *
	 * @return object|null The service.
	 */
	private function service(): ?object {
		if (interface_exists(self::SERVICE) === false) {
			return null;
		}

		// Hermiq's own container answers has() false for another app's service,
		// while get() resolves it through the server container; so get() it.
		try {
			return $this->container->get(self::SERVICE);
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] OpenRegister halt service unavailable: ' . $e->getMessage());
			return null;
		}
	}//end service()
}//end class
