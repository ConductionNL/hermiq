<?php

/**
 * No consumer splits a tool or grant id on its dots; the coordinates come from the codec.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Architecture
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
 * @spec openspec/specs/structured-tool-grants/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Scans lib/ for `explode('.', <an id>)`, so the legacy grant grammar stays in one place.
 */
class NoConsumerSplitsAToolIdTest extends TestCase {

	/**
	 * The variable names that hold a tool or grant id.
	 */
	private const ID_VARIABLES = 'id|toolId|toolName|tool|grant|grantId|grantString';

	/**
	 * Every explode of an id on a dot in lib/ is a consumer parsing the grant grammar itself.
	 *
	 * @return void
	 */
	public function testNoConsumerSplitsAToolOrGrantId(): void {
		$offenders = [];
		$root      = dirname(__DIR__, 3) . '/lib';
		$files     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$code = (string)file_get_contents($file->getPathname());
			if (preg_match('/explode\(\s*\'\.\'\s*,\s*(?:trim\(\s*)?\$(?:' . self::ID_VARIABLES . ')\b/', $code) === 1) {
				$offenders[] = substr($file->getPathname(), (strlen($root) + 1));
			}
		}

		$this->assertSame([], $offenders, 'read the coordinates with ToolGrantCodec::coordinatesFor() instead of splitting the id');
	}//end testNoConsumerSplitsAToolOrGrantId()

}//end class
