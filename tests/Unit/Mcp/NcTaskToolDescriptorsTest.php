<?php

/**
 * The task tool descriptors: a read at user reach, two writes at instance reach, none that deletes.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-task-tools-are-default-denied-never-delete-and-record-identity-without-content-req-nctask-004
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\NcTaskToolDescriptors;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The task tool descriptors are honest about what each tool reads and writes.
 */
#[CoversClass(NcTaskToolDescriptors::class)]
class NcTaskToolDescriptorsTest extends TestCase {

	/**
	 * The descriptors by their id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function byId(): array {
		return array_column(NcTaskToolDescriptors::ALL, null, 'id');
	}//end byId()

	/**
	 * Every listed id has exactly one descriptor, in the same order.
	 *
	 * @return void
	 */
	public function testEveryIdHasOneDescriptorInOrder(): void {
		$this->assertSame(['hermiq.listTasks', 'hermiq.createTask', 'hermiq.completeTask'], NcTaskToolDescriptors::IDS);
		$this->assertSame(NcTaskToolDescriptors::IDS, array_column(NcTaskToolDescriptors::ALL, 'id'));
	}//end testEveryIdHasOneDescriptorInOrder()

	/**
	 * Listing shows as a read at user reach; create and complete show as writes at instance reach.
	 *
	 * @return void
	 */
	public function testTheGrantEditorShowsTheTaskToolsHonestly(): void {
		$tools = $this->byId();

		$this->assertSame(ToolReachResolver::REACH_USER, $tools['hermiq.listTasks']['reach']);
		$this->assertSame('read', $tools['hermiq.listTasks']['scope']);
		$this->assertTrue($tools['hermiq.listTasks']['readOnlyHint']);

		foreach (['hermiq.createTask', 'hermiq.completeTask'] as $id) {
			$this->assertSame(ToolReachResolver::REACH_INSTANCE, $tools[$id]['reach'], $id);
			$this->assertFalse($tools[$id]['readOnlyHint'], $id);
			$this->assertNotSame('read', $tools[$id]['scope'], $id);
		}
	}//end testTheGrantEditorShowsTheTaskToolsHonestly()

	/**
	 * No task tool deletes: none is destructive and none has a delete action.
	 *
	 * @return void
	 */
	public function testNoTaskToolDeletes(): void {
		foreach (NcTaskToolDescriptors::ALL as $tool) {
			$this->assertFalse($tool['destructiveHint'], $tool['id']);
			$this->assertNotContains($tool['action'], ['delete', 'remove'], $tool['id']);
			$this->assertSame('task', $tool['subject'], $tool['id']);
		}
	}//end testNoTaskToolDeletes()

	/**
	 * Create needs a summary and complete needs the task uid; listing needs nothing.
	 *
	 * @return void
	 */
	public function testTheInputsRequireWhatTheWriteNeeds(): void {
		$tools = $this->byId();

		$this->assertSame([], $tools['hermiq.listTasks']['inputSchema']['required']);
		$this->assertSame(['summary'], $tools['hermiq.createTask']['inputSchema']['required']);
		$this->assertSame(['uid'], $tools['hermiq.completeTask']['inputSchema']['required']);
		$this->assertSame(['open', 'completed', 'all'], $tools['hermiq.listTasks']['inputSchema']['properties']['status']['enum']);
		$createFields = array_keys($tools['hermiq.createTask']['inputSchema']['properties']);
		$this->assertSame(['summary', 'due', 'description', 'priority', 'taskListUri'], $createFields);
	}//end testTheInputsRequireWhatTheWriteNeeds()
}//end class
