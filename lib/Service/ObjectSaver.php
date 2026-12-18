<?php

/**
 * Hermiq ObjectSaver.
 *
 * Saves an object through OpenRegister's object service at a register and schema,
 * so a caller does not import the save option value objects itself.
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
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Saves an object at a register and schema through OpenRegister's object service.
 *
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
 */
final class ObjectSaver {

	/**
	 * Save an object, creating it or updating the one with the given uuid.
	 *
	 * @param object               $objectService OpenRegister's object service.
	 * @param array<string, mixed> $object        The object data.
	 * @param int|string|null      $register      The register id or slug.
	 * @param int|string|null      $schema        The schema id or slug.
	 * @param string|null          $uuid          The uuid of the object to update, null to create.
	 * @param bool|null            $rbac          Whether RBAC applies; null keeps the service default.
	 * @param bool|null            $multitenancy  Whether multitenancy applies; null keeps the service default.
	 *
	 * @return mixed The saved object as the object service returns it.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 */
	public function save(
		object $objectService,
		array $object,
		int|string|null $register,
		int|string|null $schema,
		?string $uuid=null,
		?bool $rbac=null,
		?bool $multitenancy=null,
	): mixed {
		$target    = new ObjectFindTarget(register: $register, schema: $schema);
		$arguments = [
			'object'  => $object,
			'options' => new ObjectSaveOptions(target: $target),
		];
		if ($uuid !== null) {
			$arguments['options'] = new ObjectSaveOptions(target: $target, uuid: $uuid);
		}

		if ($rbac !== null) {
			$arguments['_rbac'] = $rbac;
		}

		if ($multitenancy !== null) {
			$arguments['_multitenancy'] = $multitenancy;
		}

		return $objectService->saveObject(...$arguments);
	}//end save()

	/**
	 * Find an object by id at a register and schema through OpenRegister's object service.
	 *
	 * @param object          $objectService OpenRegister's object service.
	 * @param string          $id            The object's id or uuid.
	 * @param int|string|null $register      The register id or slug.
	 * @param int|string|null $schema        The schema id or slug.
	 *
	 * @return mixed The object as the object service returns it.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 */
	public function find(object $objectService, string $id, int|string|null $register, int|string|null $schema): mixed {
		return $objectService->find(id: $id, options: new ObjectFindOptions(register: $register, schema: $schema));
	}//end find()
}//end class
