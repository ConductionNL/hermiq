<?php

/**
 * Test stub for OpenRegister's FlowTimerMapper.
 *
 * Stands in for OCA\OpenRegister\Db\FlowTimerMapper when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Db/FlowTimerMapper.php). The real class ships with OpenRegister.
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

/**
 * Minimal FlowTimerMapper stub.
 */
class FlowTimerMapper {

	/**
	 * One timer by uuid.
	 *
	 * @param string $uuid The timer uuid.
	 *
	 * @return FlowTimer The timer.
	 *
	 * @throws \RuntimeException Always in the stub; tests mock it.
	 */
	public function findByUuid(string $uuid): FlowTimer {
		throw new \RuntimeException('FlowTimerMapper stub: ' . $uuid . ' not found.');
	}//end findByUuid()
}//end class
