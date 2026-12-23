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
	 * @param object                                                         $objectService OpenRegister's object service.
	 * @param array<string, mixed>                                           $object        The object data.
	 * @param ObjectFindTarget                                               $target        The register and schema to save at.
	 * @param array<string, mixed> $options       Optional: uuid to update (absent creates), rbac and multitenancy flags (absent keeps the service default).
	 *
	 * @return mixed The saved object as the object service returns it.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 */
	public function save(object $objectService, array $object, ObjectFindTarget $target, array $options=[]): mixed {
		$uuid      = ($options['uuid'] ?? null);
		$arguments = [
			'object'  => $object,
			'options' => new ObjectSaveOptions(target: $target, uuid: $uuid),
		];
		if (isset($options['rbac']) === true) {
			$arguments['_rbac'] = $options['rbac'];
		}

		if (isset($options['multitenancy']) === true) {
			$arguments['_multitenancy'] = $options['multitenancy'];
		}

		return $objectService->saveObject(...$arguments);
	}//end save()
}//end class
