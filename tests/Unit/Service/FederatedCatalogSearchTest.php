<?php

/**
 * FederatedCatalogSearch: a topic without its `topic:` qualifier.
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

use OCA\Hermiq\Service\FederatedCatalogSearch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The federated catalogue search helpers.
 */
#[CoversClass(\OCA\Hermiq\Service\FederatedCatalogSearch::class)]
final class FederatedCatalogSearchTest extends TestCase {

	/**
	 * The qualifier is stripped when present; a bare topic is only trimmed.
	 *
	 * @return void
	 */
	public function testTheBareTopic(): void {
		$this->assertSame('hermiq-agent', FederatedCatalogSearch::bareTopic(topic: ' topic:hermiq-agent '));
		$this->assertSame('hermiq-agent', FederatedCatalogSearch::bareTopic(topic: ' hermiq-agent '));
	}//end testTheBareTopic()
}//end class
