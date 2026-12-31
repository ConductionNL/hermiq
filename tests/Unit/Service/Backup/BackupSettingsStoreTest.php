<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service\Backup;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Service\Backup\BackupSettings;
use OCA\Hermiq\Service\Backup\BackupSettingsStore;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * The backup settings store reads the saved settings, and falls back to "off" when they are missing or out of range.
 *
 * @covers \OCA\Hermiq\Service\Backup\BackupSettingsStore
 */
final class BackupSettingsStoreTest extends TestCase {
	/**
	 * @var array<string, string>
	 */
	private array $config = [];

	private BackupSettingsStore $store;

	protected function setUp(): void {
		$this->config = [];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->config[$app . '/' . $key] ?? $default
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$app . '/' . $key] = $value;
				return true;
			}
		);
		$this->store = new BackupSettingsStore($appConfig);
	}

	public function testNothingStoredGivesTheDefaultsWithBackupsOff(): void {
		$settings = $this->store->get();

		$this->assertFalse($settings->enabled);
		$this->assertSame(BackupSettings::DEFAULT_FOLDER, $settings->folder);
		$this->assertSame(BackupSettings::DEFAULT_HOUR, $settings->hour);
		$this->assertSame(BackupSettings::DEFAULT_KEEP, $settings->keep);
	}

	public function testUnreadableJsonGivesTheDefaults(): void {
		$this->config[AppIdentity::APP_ID . '/' . BackupSettingsStore::CONFIG_KEY] = '{not json';

		$this->assertFalse($this->store->get()->enabled);
	}

	public function testAStoredValueOutOfRangeTurnsBackupsOffInsteadOfThrowing(): void {
		$this->config[AppIdentity::APP_ID . '/' . BackupSettingsStore::CONFIG_KEY] = (string)json_encode(['enabled' => true, 'hour' => 99]);

		$settings = $this->store->get();

		$this->assertFalse($settings->enabled);
		$this->assertSame(BackupSettings::DEFAULT_HOUR, $settings->hour);
	}

	public function testSavedSettingsComeBackAsSaved(): void {
		$saved = new BackupSettings(enabled: true, folder: 'Nightly', hour: 4, keep: 30, includeSessions: true, ownerUid: 'alice');

		$this->assertSame($saved, $this->store->save($saved));

		$read = $this->store->get();
		$this->assertTrue($read->enabled);
		$this->assertSame('Nightly', $read->folder);
		$this->assertSame(4, $read->hour);
		$this->assertSame(30, $read->keep);
		$this->assertTrue($read->includeSessions);
		$this->assertSame('alice', $read->ownerUid);
	}

	public function testTheLastRunDateIsEmptyUntilARunIsMarked(): void {
		$this->assertSame('', $this->store->lastRunDate());

		$this->store->markRun('2026-12-30');

		$this->assertSame('2026-12-30', $this->store->lastRunDate());
	}

	public function testMarkingARunLeavesTheSettingsAlone(): void {
		$this->store->save(new BackupSettings(enabled: true, hour: 5));
		$this->store->markRun('2026-12-30');

		$this->assertTrue($this->store->get()->enabled);
		$this->assertSame(5, $this->store->get()->hour);
	}
}
