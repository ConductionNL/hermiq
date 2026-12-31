<?php

/**
 * The NC-native write tools declare their reach and destructiveness honestly.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\NcNativeWriteToolDescriptors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Mcp\NcNativeWriteToolDescriptors::class)]
class NcNativeWriteToolDescriptorsTest extends TestCase {

	/**
	 * The catalogue indexed by tool id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function byId(): array {
		return array_column(NcNativeWriteToolDescriptors::ALL, null, 'id');
	}//end byId()

	/**
	 * The catalogue lists the write tools in order, each id once.
	 *
	 * @return void
	 */
	public function testTheCatalogueListsTheToolsInOrderWithUniqueIds(): void {
		$ids = array_column(NcNativeWriteToolDescriptors::ALL, 'id');

		$this->assertSame(
			[
				'hermiq.createCalendarEvent',
				'hermiq.upsertContact',
				'hermiq.listNotes',
				'hermiq.createNote',
				'hermiq.updateNote',
				'hermiq.createFile',
				'hermiq.moveFile',
			],
			$ids
		);
		$this->assertSame($ids, array_values(array_unique($ids)));
	}//end testTheCatalogueListsTheToolsInOrderWithUniqueIds()

	/**
	 * A calendar event can invite third parties, so it is the one tool that reaches outside the user, and it is destructive.
	 *
	 * @return void
	 */
	public function testOnlyTheCalendarEventReachesOutsideTheUser(): void {
		$external = array_keys(array_filter(
			$this->byId(),
			static fn (array $tool): bool => $tool['reach'] === 'external'
		));

		$this->assertSame(['hermiq.createCalendarEvent'], $external);
		$this->assertTrue($this->byId()['hermiq.createCalendarEvent']['destructiveHint']);
		$this->assertStringContainsString('INVITATION EMAILS', $this->byId()['hermiq.createCalendarEvent']['description']);
	}//end testOnlyTheCalendarEventReachesOutsideTheUser()

	/**
	 * Only the two irreversible tools are flagged destructive; updating a note replaces content that is never versioned.
	 *
	 * @return void
	 */
	public function testOnlyTheIrreversibleToolsAreDestructive(): void {
		$destructive = array_keys(array_filter(
			$this->byId(),
			static fn (array $tool): bool => $tool['destructiveHint'] === true
		));

		$this->assertSame(['hermiq.createCalendarEvent', 'hermiq.updateNote'], $destructive);
		$this->assertStringContainsString('NO version', $this->byId()['hermiq.updateNote']['description']);
	}//end testOnlyTheIrreversibleToolsAreDestructive()

	/**
	 * Listing notes is the only read tool: read scope, read-only and idempotent; every other tool changes something.
	 *
	 * @return void
	 */
	public function testListingNotesIsTheOnlyReadTool(): void {
		$readOnly = array_keys(array_filter(
			$this->byId(),
			static fn (array $tool): bool => $tool['readOnlyHint'] === true
		));

		$this->assertSame(['hermiq.listNotes'], $readOnly);
		$this->assertSame('read', $this->byId()['hermiq.listNotes']['scope']);
		$this->assertTrue($this->byId()['hermiq.listNotes']['idempotentHint']);
		foreach ($this->byId() as $id => $tool) {
			if ($id !== 'hermiq.listNotes') {
				$this->assertNotSame('read', $tool['scope'], $id);
			}
		}
	}//end testListingNotesIsTheOnlyReadTool()

	/**
	 * Every tool has a name, a description, a known scope and an object schema whose required inputs are declared.
	 *
	 * @return void
	 */
	public function testEveryDescriptorIsWellFormed(): void {
		foreach ($this->byId() as $id => $tool) {
			$this->assertNotSame('', $tool['name'], $id);
			$this->assertNotSame('', $tool['description'], $id);
			$this->assertContains($tool['scope'], ['read', 'create', 'update'], $id);
			$this->assertSame('object', $tool['inputSchema']['type'], $id);
			foreach ($tool['inputSchema']['required'] as $required) {
				$this->assertArrayHasKey($required, $tool['inputSchema']['properties'], $id . ' requires ' . $required);
			}
		}
	}//end testEveryDescriptorIsWellFormed()

	/**
	 * Each write tool names the input it cannot run without.
	 *
	 * @return void
	 */
	public function testEachToolNamesItsRequiredInputs(): void {
		$required = array_map(static fn (array $tool): array => $tool['inputSchema']['required'], $this->byId());

		$this->assertSame(['summary', 'start', 'end'], $required['hermiq.createCalendarEvent']);
		$this->assertSame(['name'], $required['hermiq.upsertContact']);
		$this->assertSame([], $required['hermiq.listNotes']);
		$this->assertSame(['title'], $required['hermiq.createNote']);
		$this->assertSame(['id'], $required['hermiq.updateNote']);
		$this->assertSame(['path'], $required['hermiq.createFile']);
		$this->assertSame(['from', 'to'], $required['hermiq.moveFile']);
	}//end testEachToolNamesItsRequiredInputs()
}//end class
