<?php

/**
 * Hermiq KeyVaultUsageInterface.
 *
 * @category  Kernel
 * @package   OCA\Hermiq\Kernel\Contracts
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/hermiq
 *
 * @spec exclude Structural contract, no functional requirement.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Kernel\Contracts;

/**
 * Contract of KeyVaultUsage.
 *
 * @category Kernel
 * @package  OCA\Hermiq\Kernel\Contracts
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/hermiq
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface KeyVaultUsageInterface {

	/**
	 * Which broker credentials Hermiq uses, and where.
	 *
	 * @return array{usage: array<string, array{instance: list<string>, agents: int}>} Per credential uuid: the
	 *               instance providers that name it and the number of agents that pin it.
	 *
	 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
	 */
	public function describe(): array;
}//end interface
