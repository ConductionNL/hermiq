<?php

/**
 * Test stub for OpenRegister's FlowTimerInterface.
 *
 * Stands in for OCA\OpenRegister\Kernel\Contracts\FlowTimerInterface when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Kernel/Contracts/FlowTimerInterface.php). The real class ships with OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenRegister\Kernel\Contracts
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

namespace OCA\OpenRegister\Kernel\Contracts;

/**
 * Minimal FlowTimerInterface stub: a marker, the members hermiq reads are the
 * entity's magic accessors.
 */
interface FlowTimerInterface {
}//end interface
