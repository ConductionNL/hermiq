<?php

/**
 * Hermiq reaches vector search only through OpenRegister's public facade (vector-rag).
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Architecture
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/vector-rag/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Scans the code (not the comments) of lib/ for OpenRegister's internal vectorization classes.
 */
class NoInternalVectorizationTest extends TestCase {

	/**
	 * The namespaces of OpenRegister's vectorization internals.
	 *
	 * @var list<string>
	 */
	private const INTERNAL = [
		'OCA\\OpenRegister\\Service\\Vectorization\\',
		'OCA\\OpenRegister\\Search\\Service\\Vectorization\\',
	];


	/**
	 * Every class name or string in the given PHP source that names a vectorization internal.
	 *
	 * Comments and docblocks are skipped: explaining what was removed is not a reference.
	 *
	 * @param string $source PHP source.
	 *
	 * @return list<string>
	 */
	public static function internalReferences(string $source): array {
		$found = [];
		foreach (token_get_all($source) as $token) {
			if (is_array($token) === false || in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) === true) {
				continue;
			}

			$text = ltrim(str_replace('\\\\', '\\', trim($token[1], '\'"')), '\\');
			foreach (self::INTERNAL as $prefix) {
				if (str_starts_with($text, $prefix) === true || str_starts_with($text, rtrim($prefix, '\\')) === true) {
					$found[] = $text;
				}
			}
		}

		return $found;

	}//end internalReferences()


	/**
	 * The scan sees a reference in code and a string, and none in a comment.
	 *
	 * @return void
	 */
	public function testTheScanSeesCodeAndStringsButNotComments(): void {
		$source = "<?php\n// OCA\\OpenRegister\\Service\\Vectorization\\VectorEmbeddings was removed\n"
			. "use OCA\\OpenRegister\\Service\\Vectorization\\VectorEmbeddings;\n"
			. "class_exists('OCA\\\\OpenRegister\\\\Search\\\\Service\\\\Vectorization\\\\VectorEmbeddings');\n"
			. "new \\OCA\\OpenRegister\\Service\\VectorSearchFacade();\n";

		$this->assertSame(
			[
				'OCA\\OpenRegister\\Service\\Vectorization\\VectorEmbeddings',
				'OCA\\OpenRegister\\Search\\Service\\Vectorization\\VectorEmbeddings',
			],
			self::internalReferences(source: $source)
		);

	}//end testTheScanSeesCodeAndStringsButNotComments()


	/**
	 * No file in lib/ references a vectorization internal.
	 *
	 * @spec openspec/specs/vector-rag/spec.md#no-internal-vectorization-class-is-referenced
	 *
	 * @return void
	 */
	public function testNoInternalVectorizationClassIsReferenced(): void {
		$lib      = dirname(__DIR__, 3) . '/lib';
		$offences = [];
		$files    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lib, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			foreach (self::internalReferences(source: (string)file_get_contents($file->getPathname())) as $reference) {
				$offences[] = substr($file->getPathname(), strlen($lib) + 1) . ': ' . $reference;
			}
		}

		$this->assertGreaterThan(500, iterator_count($files), 'the scan must actually walk lib/');
		$this->assertSame([], $offences);

	}//end testNoInternalVectorizationClassIsReferenced()
}//end class
