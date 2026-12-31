<?php

/**
 * Unit tests for TalkTurnOptions.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Talk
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
 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Talk\TalkTurnOptions;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Tests the optional collaborators of a Talk turn.
 *
 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
 */
class TalkTurnOptionsTest extends TestCase {

	/**
	 * Every collaborator is absent by default, so the turn skips what it serves.
	 *
	 * @return void
	 */
	public function testAllCollaboratorsAbsentByDefault(): void {
		$options = new TalkTurnOptions();

		$this->assertNull($options->literacy);
		$this->assertNull($options->appConfig);
		$this->assertNull($options->agentChain);
		$this->assertNull($options->urls);
	}//end testAllCollaboratorsAbsentByDefault()

	/**
	 * Named collaborators are kept and the others stay absent.
	 *
	 * @return void
	 */
	public function testNamedCollaboratorsAreKept(): void {
		$config = $this->createStub(IAppConfig::class);
		$urls = $this->createStub(IURLGenerator::class);

		$options = new TalkTurnOptions(appConfig: $config, urls: $urls);

		$this->assertSame($config, $options->appConfig);
		$this->assertSame($urls, $options->urls);
		$this->assertNull($options->literacy);
		$this->assertNull($options->agentChain);
	}//end testNamedCollaboratorsAreKept()
}//end class
