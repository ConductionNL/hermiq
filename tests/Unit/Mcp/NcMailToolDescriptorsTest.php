<?php

/**
 * The mail read tools are a read-only, user-reach catalogue that never exposes message bodies in listings.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Kernel\Contracts\MailReadServiceInterface;
use OCA\Hermiq\Mcp\NcMailToolDescriptors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Mcp\NcMailToolDescriptors::class)]
class NcMailToolDescriptorsTest extends TestCase {

	/**
	 * The catalogue lists the three read tools in order.
	 *
	 * @return void
	 */
	public function testTheCatalogueListsTheThreeReadToolsInOrder(): void {
		$this->assertSame(
			['hermiq.listMailAccounts', 'hermiq.listMailMessages', 'hermiq.readMailMessage'],
			array_column(NcMailToolDescriptors::ALL, 'id')
		);
	}//end testTheCatalogueListsTheThreeReadToolsInOrder()

	/**
	 * Every tool reads only: read scope, read-only, non-destructive, idempotent, reaching the acting user only.
	 *
	 * @return void
	 */
	public function testEveryToolIsReadOnlyAndReachesTheUserOnly(): void {
		foreach (NcMailToolDescriptors::ALL as $tool) {
			$this->assertSame('user', $tool['reach'], $tool['id']);
			$this->assertSame('read', $tool['scope'], $tool['id']);
			$this->assertTrue($tool['readOnlyHint'], $tool['id']);
			$this->assertFalse($tool['destructiveHint'], $tool['id']);
			$this->assertTrue($tool['idempotentHint'], $tool['id']);
			$this->assertNotSame('', $tool['name'], $tool['id']);
			$this->assertNotSame('', $tool['description'], $tool['id']);
		}
	}//end testEveryToolIsReadOnlyAndReachesTheUserOnly()

	/**
	 * Every required input is a declared property, and each schema is an object schema.
	 *
	 * @return void
	 */
	public function testEveryRequiredInputIsDeclared(): void {
		foreach (NcMailToolDescriptors::ALL as $tool) {
			$schema = $tool['inputSchema'];

			$this->assertSame('object', $schema['type'], $tool['id']);
			foreach ($schema['required'] as $required) {
				$this->assertArrayHasKey($required, $schema['properties'], $tool['id'] . ' requires ' . $required);
			}
		}
	}//end testEveryRequiredInputIsDeclared()

	/**
	 * The account list takes no input; paging and reading each name the one thing they need.
	 *
	 * @return void
	 */
	public function testEachToolNamesTheInputItNeeds(): void {
		$byId = array_column(NcMailToolDescriptors::ALL, null, 'id');

		$this->assertSame([], $byId['hermiq.listMailAccounts']['inputSchema']['required']);
		$this->assertSame(['mailboxId'], $byId['hermiq.listMailMessages']['inputSchema']['required']);
		$this->assertSame(['id'], $byId['hermiq.readMailMessage']['inputSchema']['required']);
		$this->assertSame('boolean', $byId['hermiq.readMailMessage']['inputSchema']['properties']['includeHtml']['type']);
	}//end testEachToolNamesTheInputItNeeds()

	/**
	 * The paging tool states the server's page-size maximum, so the schema never promises more than the service gives.
	 *
	 * @return void
	 */
	public function testThePagingToolStatesTheServerMaximum(): void {
		$byId = array_column(NcMailToolDescriptors::ALL, null, 'id');
		$description = $byId['hermiq.listMailMessages']['inputSchema']['properties']['pageSize']['description'];

		$this->assertStringContainsString((string)MailReadServiceInterface::MAX_PAGE_SIZE, $description);
	}//end testThePagingToolStatesTheServerMaximum()

	/**
	 * The descriptions promise no credentials, no bodies in listings and no attachment contents.
	 *
	 * @return void
	 */
	public function testTheDescriptionsKeepTheirPrivacyPromises(): void {
		$byId = array_column(NcMailToolDescriptors::ALL, null, 'id');

		$this->assertStringContainsString('never credentials', $byId['hermiq.listMailAccounts']['description']);
		$this->assertStringContainsString('Never message bodies', $byId['hermiq.listMailMessages']['description']);
		$this->assertStringContainsString('never attachment contents', $byId['hermiq.readMailMessage']['description']);
	}//end testTheDescriptionsKeepTheirPrivacyPromises()
}//end class
