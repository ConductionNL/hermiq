<?php

/**
 * The bundled flow definitions are read by file name, in order, and a file that is
 * not a named flow definition reports why instead of throwing.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-hermiq-seed-hydra-flows/tasks.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\BundledFlowDefinitions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Repair\BundledFlowDefinitions::class)]
final class BundledFlowDefinitionsTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/hermiq-flows-' . bin2hex(random_bytes(6));
		mkdir($this->directory);
	}

	protected function tearDown(): void {
		foreach (glob($this->directory . '/*') ?: [] as $file) {
			unlink($file);
		}

		rmdir($this->directory);
	}

	private function write(string $name, string $contents): void {
		file_put_contents($this->directory . '/' . $name, $contents);
	}

	public function testDefinitionsComeBackByFileNameInOrder(): void {
		$this->write('b.flow.json', '{"name": "Second"}');
		$this->write('a.flow.json', '{"name": "First", "nodes": []}');
		$this->write('notes.txt', 'not a flow file');

		$definitions = (new BundledFlowDefinitions($this->directory))->all();

		self::assertSame(['a.flow.json', 'b.flow.json'], array_keys($definitions));
		self::assertSame(['data' => ['name' => 'First', 'nodes' => []], 'error' => null], $definitions['a.flow.json']);
		self::assertSame(['data' => ['name' => 'Second'], 'error' => null], $definitions['b.flow.json']);
	}

	public function testABrokenFileReportsItsErrorAndTheOthersStillLoad(): void {
		$this->write('broken.flow.json', '{"name": ');
		$this->write('good.flow.json', '{"name": "Good"}');

		$definitions = (new BundledFlowDefinitions($this->directory))->all();

		self::assertNull($definitions['broken.flow.json']['data']);
		self::assertStringStartsWith('invalid JSON: ', (string)$definitions['broken.flow.json']['error']);
		self::assertNull($definitions['good.flow.json']['error']);
	}

	public function testAFileWithoutANameIsNotADefinition(): void {
		$this->write('anonymous.flow.json', '{"name": "   "}');
		$this->write('list.flow.json', '[1, 2]');
		$this->write('scalar.flow.json', '"text"');

		$definitions = (new BundledFlowDefinitions($this->directory))->all();

		foreach (['anonymous.flow.json', 'list.flow.json', 'scalar.flow.json'] as $file) {
			self::assertSame(['data' => null, 'error' => 'not a flow definition with a name'], $definitions[$file], $file);
		}
	}

	public function testAnEmptyOrMissingDirectoryHasNoDefinitions(): void {
		self::assertSame([], (new BundledFlowDefinitions($this->directory))->all());
		self::assertSame([], (new BundledFlowDefinitions($this->directory . '/missing'))->all());
	}

	public function testTheShippedDefinitionsAllLoadWithANameByDefault(): void {
		$definitions = (new BundledFlowDefinitions())->all();

		self::assertNotSame([], $definitions);
		foreach ($definitions as $file => $definition) {
			self::assertNull($definition['error'], $file);
		}
	}
}
