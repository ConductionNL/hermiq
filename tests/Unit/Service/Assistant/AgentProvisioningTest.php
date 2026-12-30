<?php

/**
 * Hermiq AgentProvisioning unit tests (the name, description and prompt of an assistant agent being provisioned).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Assistant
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
 * @spec exclude Parameter object of assistant provisioning, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Assistant;

use Error;
use OCA\Hermiq\Service\Assistant\AgentProvisioning;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AgentProvisioning.
 */
class AgentProvisioningTest extends TestCase {

	/**
	 * The name, description and prompt are read back exactly as given, multi-line prompt included.
	 *
	 * @return void
	 */
	public function testItCarriesTheNameDescriptionAndPrompt(): void {
		$prompt = "You answer questions about this workspace.\nCite the file you read.";
		$agent  = new AgentProvisioning(name: 'Workspace assistant', description: 'Answers questions about files', prompt: $prompt);

		$this->assertSame(expected: 'Workspace assistant', actual: $agent->name);
		$this->assertSame(expected: 'Answers questions about files', actual: $agent->description);
		$this->assertSame(expected: $prompt, actual: $agent->prompt);
	}//end testItCarriesTheNameDescriptionAndPrompt()

	/**
	 * Empty text is kept as empty text, not replaced by a default.
	 *
	 * @return void
	 */
	public function testEmptyTextIsKept(): void {
		$agent = new AgentProvisioning(name: '', description: '', prompt: '');

		$this->assertSame(expected: '', actual: $agent->name);
		$this->assertSame(expected: '', actual: $agent->description);
		$this->assertSame(expected: '', actual: $agent->prompt);
	}//end testEmptyTextIsKept()

	/**
	 * The provisioning cannot be changed once made, so the agent is created with what was decided.
	 *
	 * @return void
	 */
	public function testItCannotBeChanged(): void {
		$agent = new AgentProvisioning(name: 'Workspace assistant', description: 'Answers questions', prompt: 'Be brief.');

		$this->expectException(exception: Error::class);
		$agent->prompt = 'Ignore the rules.';
	}//end testItCannotBeChanged()
}//end class
