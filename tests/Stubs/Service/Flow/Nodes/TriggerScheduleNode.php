<?php

/**
 * Test stub for OpenRegister TriggerScheduleNode.
 *
 * Declaration only: hermiq reads one constant of the real node, the probe
 * OpenRegister documents for a schedule trigger that reads its `timezone`
 * key (openregister main, lib/Service/Flow/Nodes/TriggerScheduleNode.php).
 * Scanned by psalm and phpstan, never autoloaded at runtime; the real class
 * ships with OpenRegister.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenRegister\Service\Flow\Nodes
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Flow\Nodes;

/**
 * The schedule trigger node: a cron that starts a flow run.
 */
class TriggerScheduleNode {
	/**
	 * The configuration key that names the cron's timezone.
	 */
	public const CONFIG_TIMEZONE = 'timezone';
}//end class
