<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Service\ActionMatrix;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The action matrix reads and writes the admin-configured action to groups map through IAppConfig.
 *
 * @covers \OCA\Hermiq\Service\ActionMatrix
 */
final class ActionMatrixTest extends TestCase {
	private IAppConfig&MockObject $appConfig;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->createMock(IAppConfig::class);
	}

	private function matrixStoring(string $json): ActionMatrix {
		$this->appConfig->method('getValueString')
			->with(AppIdentity::APP_ID, 'actions', '{}')
			->willReturn($json);

		return new ActionMatrix($this->appConfig);
	}

	public function testAnActionWithoutAnEntryAllowsOnlyAdmin(): void {
		$matrix = $this->matrixStoring('{"agent.run":["staff"]}');

		$this->assertSame(['admin'], $matrix->getAllowedGroups('agent.delete'));
	}

	public function testAnActionWithAnEntryReturnsItsGroups(): void {
		$matrix = $this->matrixStoring('{"agent.run":["staff","ops"]}');

		$this->assertSame(['staff', 'ops'], $matrix->getAllowedGroups('agent.run'));
	}

	public function testAnUnreadableConfigIsAnEmptyMatrixSoEveryActionFallsBackToAdmin(): void {
		$matrix = $this->matrixStoring('not json');

		$this->assertSame([], $matrix->getMatrix());
		$this->assertSame(['admin'], $matrix->getAllowedGroups('agent.run'));
	}

	public function testAConfigThatIsNotAnObjectIsAnEmptyMatrix(): void {
		$matrix = $this->matrixStoring('"just a string"');

		$this->assertSame([], $matrix->getMatrix());
	}

	public function testReadingDropsEntriesThatAreNotGroupListsAndGroupsThatAreNotNamesOnce(): void {
		$matrix = $this->matrixStoring('{"a":["x","","x",5,null,"y"],"b":"admin","c":7,"d":[]}');

		$this->assertSame(['a' => ['x', 'y'], 'd' => []], $matrix->getMatrix());
	}

	public function testGetActionsListsTheKeysOfTheNormalisedMatrix(): void {
		$matrix = $this->matrixStoring('{"a":["x"],"b":"nope","c":["y"]}');

		$this->assertSame(['a', 'c'], $matrix->getActions());
	}

	public function testWritingStoresTheNormalisedMatrixAsJson(): void {
		$this->appConfig->expects($this->once())
			->method('setValueString')
			->with(AppIdentity::APP_ID, 'actions', '{"agent.run":["staff","ops"],"agent.delete":[]}');

		(new ActionMatrix($this->appConfig))->setMatrix([
			'agent.run' => ['staff', '', 'ops', 'staff'],
			'agent.delete' => [''],
		]);
	}
}
