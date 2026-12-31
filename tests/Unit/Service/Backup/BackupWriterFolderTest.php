<?php

/**
 * BackupWriter: an unreadable descriptor, the backup folder's states and replacing a file of the same name.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Backup
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Backup;

use DateTime;
use OCA\Hermiq\Service\Backup\BackupSettings;
use OCA\Hermiq\Service\Backup\BackupWriter;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Backup\BackupWriter::class)]
#[UsesClass(\OCA\Hermiq\Service\Backup\BackupSettings::class)]
final class BackupWriterFolderTest extends TestCase {

	/**
	 * The register descriptor file.
	 *
	 * @var string
	 */
	private string $descriptorFile = '';

	/**
	 * Write a one-schema descriptor.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->descriptorFile = (string)tempnam(sys_get_temp_dir(), 'hermiq-register-');
		file_put_contents(
			$this->descriptorFile,
			(string)json_encode(['info' => ['version' => '0.54.0'], 'components' => ['schemas' => ['Agent' => ['slug' => 'agent']]]])
		);
	}//end setUp()

	/**
	 * Remove the descriptor.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		@unlink($this->descriptorFile);
		parent::tearDown();
	}//end tearDown()

	/**
	 * The writer over a home folder.
	 *
	 * @param Folder      $home         The owner's home folder.
	 * @param string|null $registerFile The descriptor path.
	 *
	 * @return BackupWriter
	 */
	private function writer(Folder $home, ?string $registerFile = null): BackupWriter {
		$agent = new ObjectEntity();
		$agent->setUuid('a1');
		$agent->setOrganisation('tilburg');
		$agent->setObject(['id' => 'a1']);
		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturn(['junk', $agent]);

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('admin')->willReturn($home);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-09-28 02:00:00'));

		return new BackupWriter(
			objectService: $objects,
			rootFolder: $root,
			appManager: $this->createMock(IAppManager::class),
			time: $time,
			logger: $this->createMock(LoggerInterface::class),
			registerFile: ($registerFile ?? $this->descriptorFile),
		);
	}//end writer()

	/**
	 * An unreadable descriptor is refused.
	 *
	 * @return void
	 */
	public function testAnUnreadableDescriptorIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The hermiq register descriptor cannot be read.');
		$this->writer(home: $this->createMock(Folder::class), registerFile: '/nonexistent/register.json')->descriptor();
	}//end testAnUnreadableDescriptorIsRefused()

	/**
	 * A missing folder is created; an existing backup of the same name is overwritten in place.
	 *
	 * @return void
	 */
	public function testAMissingFolderIsCreatedAndAnExistingFileReplaced(): void {
		$existing = $this->createMock(File::class);
		$existing->expects($this->once())->method('putContent')->with(
			$this->callback(static fn (string $gz): bool => json_decode((string)gzdecode($gz), true)['objects']['agent'][0]['id'] === 'a1')
		);
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->with('hermiq-backup-tilburg-2026-09-28-0200.json.gz')->willReturn($existing);
		$folder->expects($this->never())->method('newFile');
		$folder->method('getDirectoryListing')->willReturn([]);
		$home = $this->createMock(Folder::class);
		$home->method('nodeExists')->with('Hermiq backups')->willReturn(false);
		$home->expects($this->once())->method('newFolder')->with('Hermiq backups')->willReturn($folder);

		$report = $this->writer(home: $home)->backUp(settings: new BackupSettings(ownerUid: 'admin'));

		$this->assertSame(['agent' => 1], $report['tilburg']['counts']);
	}//end testAMissingFolderIsCreatedAndAnExistingFileReplaced()

	/**
	 * A file where the folder should be is refused.
	 *
	 * @return void
	 */
	public function testAFileInPlaceOfTheFolderIsRefused(): void {
		$home = $this->createMock(Folder::class);
		$home->method('nodeExists')->willReturn(true);
		$home->method('get')->willReturn($this->createMock(File::class));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The backup folder Hermiq backups is a file, not a folder.');
		$this->writer(home: $home)->backUp(settings: new BackupSettings(ownerUid: 'admin'));
	}//end testAFileInPlaceOfTheFolderIsRefused()
}//end class
