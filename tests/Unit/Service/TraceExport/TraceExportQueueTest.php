<?php

/**
 * TraceExportQueue: chat turns are queued, and empty or malformed batches read as nothing.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\TraceExport
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\TraceExport;

use OCA\Hermiq\BackgroundJob\TraceExportJob;
use OCA\Hermiq\Service\TraceExport\TraceExporter;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\Hermiq\Service\TraceExport\TraceExportSettings;
use OCP\BackgroundJob\IJobList;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The trace-export queue over a doubled app-data store.
 */
#[CoversClass(\OCA\Hermiq\Service\TraceExport\TraceExportQueue::class)]
final class TraceExportQueueTest extends TestCase {

	/**
	 * The folder every lookup resolves to.
	 *
	 * @var ISimpleFolder&\PHPUnit\Framework\MockObject\MockObject
	 */
	private ISimpleFolder $folder;

	/**
	 * The job list double.
	 *
	 * @var IJobList&\PHPUnit\Framework\MockObject\MockObject
	 */
	private IJobList $jobs;

	/**
	 * The queue over doubles; the folder does not exist yet, so it is created on first use.
	 *
	 * @param TraceExporter|null   $exporter The exporter.
	 * @param LoggerInterface|null $logger   The logger.
	 *
	 * @return TraceExportQueue
	 */
	private function queue(?TraceExporter $exporter = null, ?LoggerInterface $logger = null): TraceExportQueue {
		$this->folder = $this->createMock(originalClassName: ISimpleFolder::class);
		$appData = $this->createMock(originalClassName: IAppData::class);
		$appData->method('getFolder')->willThrowException(new NotFoundException());
		$appData->method('newFolder')->willReturn($this->folder);
		$factory = $this->createMock(originalClassName: IAppDataFactory::class);
		$factory->method('get')->willReturn($appData);

		$settings = $this->createMock(originalClassName: TraceExportSettings::class);
		$settings->method('exports')->willReturn(true);
		$settings->method('get')->willReturn(['content' => 'full']);
		$this->jobs = $this->createMock(originalClassName: IJobList::class);

		return new TraceExportQueue(
			$settings,
			($exporter ?? $this->createMock(originalClassName: TraceExporter::class)),
			$this->jobs,
			$factory,
			($logger ?? $this->createMock(originalClassName: LoggerInterface::class))
		);
	}//end queue()

	/**
	 * A chat turn is exported with the configured content level, stored as its trace id and drained by one job.
	 *
	 * @return void
	 */
	public function testAChatTurnIsQueued(): void {
		$exporter = $this->createMock(originalClassName: TraceExporter::class);
		$exporter->expects($this->once())->method('fromChatTurn')->with(['q' => 1], 'full', 'org-1')->willReturn(['traceId' => 't1']);
		$queue = $this->queue(exporter: $exporter);
		$this->folder->expects($this->once())->method('newFile')->with('t1.json', '{"traceId":"t1"}');
		$this->jobs->expects($this->once())->method('add')->with(TraceExportJob::class, []);

		$this->assertTrue($queue->enqueueChatTurn(turn: ['q' => 1], organisation: 'org-1'));
	}//end testAChatTurnIsQueued()

	/**
	 * A failing export is logged and reported as not queued.
	 *
	 * @return void
	 */
	public function testAFailingChatTurnIsNotQueued(): void {
		$exporter = $this->createMock(originalClassName: TraceExporter::class);
		$exporter->method('fromChatTurn')->willThrowException(new RuntimeException('bad turn'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('bad turn'));

		$this->assertFalse($this->queue(exporter: $exporter, logger: $logger)->enqueueChatTurn(turn: []));
	}//end testAFailingChatTurnIsNotQueued()

	/**
	 * Pending files that are not traces are consumed, and no batch is made of nothing.
	 *
	 * @return void
	 */
	public function testABatchOfOnlyMalformedFilesIsNull(): void {
		$queue = $this->queue();
		$file = $this->createMock(originalClassName: ISimpleFile::class);
		$file->method('getContent')->willReturn('not json');
		$file->expects($this->once())->method('delete');
		$this->folder->method('getDirectoryListing')->willReturn([$file]);
		$this->folder->expects($this->never())->method('newFile');

		$this->assertNull($queue->takeBatch());
	}//end testABatchOfOnlyMalformedFilesIsNull()

	/**
	 * A batch whose content is not a list reads as null; dropping a missing batch is quiet.
	 *
	 * @return void
	 */
	public function testMalformedAndMissingBatches(): void {
		$queue = $this->queue();
		$file = $this->createMock(originalClassName: ISimpleFile::class);
		$file->method('getContent')->willReturn('"a string"');
		$this->folder->method('getFile')->willReturnCallback(
			static function (string $name) use ($file): ISimpleFile {
				if ($name === 'gone.json') {
					throw new NotFoundException();
				}

				return $file;
			}
		);

		$this->assertNull($queue->readBatch(name: 'batch.json'));
		$queue->dropBatch(name: 'gone.json');
		$this->assertNull($queue->readBatch(name: 'gone.json'));
	}//end testMalformedAndMissingBatches()
}//end class
