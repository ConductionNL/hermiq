<?php

/**
 * CatalogFetch: the API path and the fullness bound.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\CatalogFetch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The catalogue fetch state.
 */
#[CoversClass(\OCA\Hermiq\Service\CatalogFetch::class)]
final class CatalogFetchTest extends TestCase {

	/**
	 * The API path URL-encodes owner and repository.
	 *
	 * @return void
	 */
	public function testApiPathEncodesTheCoordinates(): void {
		$this->assertSame('/repos/conduction/catalog', (new CatalogFetch(owner: 'conduction', repo: 'catalog'))->apiPath());
		$this->assertSame('/repos/a%20b/c%2Fd', (new CatalogFetch(owner: 'a b', repo: 'c/d'))->apiPath());
	}//end testApiPathEncodesTheCoordinates()

	/**
	 * Full once either the file or the byte bound is reached.
	 *
	 * @return void
	 */
	public function testIsFull(): void {
		$fetch = new CatalogFetch(owner: 'o', repo: 'r');
		$fetch->maxFiles = 2;
		$fetch->maxBytes = 10;
		$this->assertFalse($fetch->isFull());
		$fetch->bytes = 10;
		$this->assertTrue($fetch->isFull());
		$fetch->bytes = 0;
		$fetch->files = ['a' => 'x', 'b' => 'y'];
		$this->assertTrue($fetch->isFull());
	}//end testIsFull()
}//end class
