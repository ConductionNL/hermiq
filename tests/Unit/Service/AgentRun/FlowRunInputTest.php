<?php

/**
 * Hermiq FlowRunInput unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\AgentRun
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
 * @spec exclude Parameter object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\AgentRun;

use OCA\Hermiq\Service\AgentRun\FlowRunInput;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for FlowRunInput.
 */
class FlowRunInputTest extends TestCase {

	/**
	 * The payload and organisation are kept as given.
	 *
	 * @return void
	 */
	public function testKeepsPayloadAndOrganisation(): void {
		$input = new FlowRunInput(['id' => 5], 'org-1');

		$this->assertSame(['id' => 5], $input->payload);
		$this->assertSame('org-1', $input->organisation);
	}//end testKeepsPayloadAndOrganisation()

	/**
	 * Without an organisation the value is the empty string.
	 *
	 * @return void
	 */
	public function testOrganisationDefaultsToEmpty(): void {
		$this->assertSame('', (new FlowRunInput([]))->organisation);
	}//end testOrganisationDefaultsToEmpty()
}//end class
