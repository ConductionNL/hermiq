<?php

/**
 * Hermiq SeedsOneObjectByName trait.
 *
 * The whole body of a repair step that seeds one object, matched by name:
 * resolve OpenRegister's ObjectService lazily (skip with a warning when it is
 * not there), work under the system identity, and save the object only when
 * no object of that schema carries its name yet. An admin's edit or removal
 * of a later field is never overwritten, because an existing object is left
 * as it is.
 *
 * The using class provides `$container` (ContainerInterface), `$logger`
 * (LoggerInterface) and the REGISTER_SLUG constant, and also uses
 * FindsSeedObjectByName and RunsUnderSystemIdentity.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Support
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
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Support;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use Throwable;

/**
 * Seed one object by name, idempotently, under the system identity.
 */
trait SeedsOneObjectByName {
	/**
	 * Seed $object into $schema unless an object with its name exists.
	 *
	 * Never fails the upgrade: a missing OpenRegister or a failed write is a
	 * warning on the output and a log line.
	 *
	 * @param IOutput              $output Progress reporting.
	 * @param string               $schema The schema slug in the hermiq register.
	 * @param array<string, mixed> $object The object to seed; its 'name' is the match key and names it in the output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	private function seedOneByName(IOutput $output, string $schema, array $object): void {
		$name  = (string)($object['name'] ?? '');
		$store = null;
		try {
			$store = $this->container->get(ObjectService::class);
		} catch (Throwable $e) {
			$output->warning(sprintf('OpenRegister not available, skipping the %s seed.', $name));
			$this->logger->warning(sprintf('[hermiq] %s seed skipped: %s', $name, $e->getMessage()));
			return;
		}

		$this->withSystemIdentity(
			objectService: $store,
			work: function () use ($store, $output, $schema, $object): void {
				$this->saveWhenNameIsFree(store: $store, output: $output, schema: $schema, object: $object);
			}
		);
	}//end seedOneByName()

	/**
	 * Save the object when no object of the schema carries its name.
	 *
	 * @param ObjectService        $store  OpenRegister's ObjectService.
	 * @param IOutput              $output Progress reporting.
	 * @param string               $schema The schema slug in the hermiq register.
	 * @param array<string, mixed> $object The object to seed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	private function saveWhenNameIsFree(ObjectService $store, IOutput $output, string $schema, array $object): void {
		$name = (string)($object['name'] ?? '');
		try {
			$existing = $this->findByName(objectService: $store, schema: $schema, name: $name);
			if ($existing !== null) {
				$output->info(sprintf('%s already present, left as it is.', $name));
				return;
			}

			$target = new ObjectFindTarget(register: self::REGISTER_SLUG, schema: $schema);
			$store->saveObject(object: $object, options: new ObjectSaveOptions(target: $target), _rbac: false, _multitenancy: false);
			$output->info(sprintf('%s seeded.', $name));
		} catch (Throwable $e) {
			$output->warning(sprintf('Could not seed the %s: %s', $name, $e->getMessage()));
			$this->logger->error(sprintf('[hermiq] %s seed failed: %s', $name, $e->getMessage()));
		}
	}//end saveWhenNameIsFree()
}//end trait
