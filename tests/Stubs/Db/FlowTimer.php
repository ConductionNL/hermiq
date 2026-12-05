<?php

/**
 * Test stub for OpenRegister's FlowTimer.
 *
 * Stands in for OCA\OpenRegister\Db\FlowTimer when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Db/FlowTimer.php). The real class ships with OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenRegister\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db;

use OCA\OpenRegister\Kernel\Contracts\FlowTimerInterface;

/**
 * Minimal FlowTimer stub. The real entity is an OCP Entity: the accessors are
 * MAGIC (Entity::__call), so this stub serves them the same way and stores
 * what it is given.
 *
 * @method string|null getUuid()
 * @method void setUuid(?string $uuid)
 * @method string|null getState()
 * @method void setState(?string $state)
 * @method string|null getAppId()
 * @method void setAppId(?string $appId)
 * @method array|null getMetadata()
 * @method void setMetadata(?array $metadata)
 * @method string|null getSubjectType()
 * @method void setSubjectType(?string $subjectType)
 * @method string|null getSubjectUuid()
 * @method void setSubjectUuid(?string $subjectUuid)
 * @method \DateTime|null getFireAt()
 * @method void setFireAt(?\DateTime $fireAt)
 */
class FlowTimer implements FlowTimerInterface {

	/**
	 * Values written through the magic setters.
	 *
	 * @var array<string, mixed>
	 */
	private array $magicValues = [];

	/**
	 * Serve the magic accessors the real Entity provides via __call.
	 *
	 * @param string $name The accessor name.
	 * @param array $arguments The accessor arguments.
	 *
	 * @return mixed The property value, or null for a setter.
	 */
	public function __call(string $name, array $arguments) {
		if (str_starts_with($name, 'set') === true) {
			$this->magicValues[lcfirst(substr($name, 3))] = ($arguments[0] ?? null);
			return null;
		}

		if (str_starts_with($name, 'get') === true) {
			return ($this->magicValues[lcfirst(substr($name, 3))] ?? null);
		}

		return null;
	}//end __call()
}//end class
