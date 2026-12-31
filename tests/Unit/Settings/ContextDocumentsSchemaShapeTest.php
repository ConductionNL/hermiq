<?php

/**
 * The Context schema's inline `documents` source kind (context-documents):
 * declared, optional, shaped like `files`, and a real entry validates.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Settings
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/context-documents/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Validates real Context payloads against the register's own Context schema.
 */
class ContextDocumentsSchemaShapeTest extends TestCase {

	private const DOCUMENT_FIELDS = ['name', 'body', 'format', 'description'];

	/**
	 * The register's Context schema, as objects.
	 *
	 * @var object
	 */
	private object $context;


	/**
	 * Load the register fresh for each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$register = json_decode(json: (string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'));
		$this->context = $register->components->schemas->Context;

	}//end setUp()


	/**
	 * Whether a payload validates against the Context schema.
	 *
	 * @param array<string, mixed> $payload The object to validate.
	 *
	 * @return bool
	 */
	private function validContext(array $payload): bool {
		$node = json_decode(json: (string)json_encode($this->context));
		return (new Validator())->validate(json_decode(json: (string)json_encode($payload)), $node)->isValid();

	}//end validContext()


	/**
	 * `documents` is an optional array of `{name, body, format, description}` with
	 * `format` defaulting to markdown.
	 *
	 * @spec openspec/specs/context-documents/spec.md#the-widened-schema-is-imported
	 *
	 * @return void
	 */
	public function testTheContextSchemaDeclaresAnOptionalDocumentsArray(): void {
		$documents = $this->context->properties->documents;

		$this->assertSame('array', $documents->type);
		$this->assertSame('object', $documents->items->type);
		$this->assertSame(self::DOCUMENT_FIELDS, array_keys((array)$documents->items->properties));
		$this->assertSame('markdown', $documents->items->properties->format->default);
		$this->assertNotContains('documents', (array)($this->context->required ?? []));

	}//end testTheContextSchemaDeclaresAnOptionalDocumentsArray()


	/**
	 * A Context with one documents entry validates, a Context without documents
	 * validates too (defaulting to `[]`), and a malformed entry is refused.
	 *
	 * @spec openspec/specs/context-documents/spec.md#a-context-object-persists-a-documents-entry
	 *
	 * @return void
	 */
	public function testAContextWithOrWithoutDocumentsValidates(): void {
		$entry = ['name' => 'design.md', 'body' => '# Design', 'format' => 'markdown', 'description' => 'Why we build it'];

		$this->assertTrue($this->validContext(payload: ['name' => 'Project', 'documents' => [$entry]]));
		$this->assertTrue($this->validContext(payload: ['name' => 'Project']));
		$this->assertSame([], $this->context->properties->documents->default);
		$this->assertFalse($this->validContext(payload: ['name' => 'Project', 'documents' => 'design.md']));
		$this->assertFalse($this->validContext(payload: ['name' => 'Project', 'documents' => [['name' => 'x', 'body' => 42]]]));

	}//end testAContextWithOrWithoutDocumentsValidates()


	/**
	 * `documents` and `files` are both arrays of typed objects defaulting to `[]`,
	 * and every documents sub-property carries its own title and description.
	 *
	 * @spec openspec/specs/context-documents/spec.md#shape-parity-with-files
	 *
	 * @return void
	 */
	public function testDocumentsMirrorsTheShapeOfFiles(): void {
		$documents = $this->context->properties->documents;
		$files = $this->context->properties->files;

		foreach ([$documents, $files] as $field) {
			$this->assertSame('array', $field->type);
			$this->assertSame([], $field->default);
			$this->assertSame('object', $field->items->type);
		}

		foreach (self::DOCUMENT_FIELDS as $name) {
			$property = $documents->items->properties->$name;
			$this->assertNotSame('', trim((string)($property->title ?? '')), $name . ' title');
			$this->assertNotSame('', trim((string)($property->description ?? '')), $name . ' description');
		}

	}//end testDocumentsMirrorsTheShapeOfFiles()
}//end class
