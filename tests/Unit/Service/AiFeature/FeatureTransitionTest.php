<?php

/**
 * FeatureTransition: the value object keeps its target and sources.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\AiFeature
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\AiFeature;

use OCA\Hermiq\Service\AiFeature\FeatureTransition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The feature transition value object.
 */
#[CoversClass(\OCA\Hermiq\Service\AiFeature\FeatureTransition::class)]
final class FeatureTransitionTest extends TestCase {

	/**
	 * The constructor stores both properties as given.
	 *
	 * @return void
	 */
	public function testItKeepsItsProperties(): void {
		$transition = new FeatureTransition(target: 'enabled', from: ['draft', 'paused']);
		$this->assertSame('enabled', $transition->target);
		$this->assertSame(['draft', 'paused'], $transition->from);
	}//end testItKeepsItsProperties()
}//end class
