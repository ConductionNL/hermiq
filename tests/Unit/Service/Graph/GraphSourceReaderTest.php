<?php

/**
 * Unit tests for GraphSourceReader: mail and file sources, unknown and failing sources,
 * and a conversation that is in neither transcript store.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Graph
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Graph;

use OCA\Hermiq\Service\Graph\GraphSourceReader;
use OCA\Hermiq\Service\NcNative\MailReadService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Tests for GraphSourceReader.
 */
#[CoversClass(\OCA\Hermiq\Service\Graph\GraphSourceReader::class)]
class GraphSourceReaderTest extends TestCase {

	/**
	 * The mail reader.
	 *
	 * @var MailReadService&MockObject
	 */
	private MailReadService&MockObject $mail;

	/**
	 * The object store.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objects;

	/**
	 * The root folder.
	 *
	 * @var IRootFolder&MockObject
	 */
	private IRootFolder&MockObject $root;

	/**
	 * Fresh collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->mail = $this->createMock(MailReadService::class);
		$this->objects = $this->createMock(ObjectService::class);
		$this->root = $this->createMock(IRootFolder::class);
	}//end setUp()

	/**
	 * The reader with the given logger.
	 *
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return GraphSourceReader
	 */
	private function reader(?LoggerInterface $logger = null): GraphSourceReader {
		return new GraphSourceReader(objectService: $this->objects, rootFolder: $this->root, mail: $this->mail, logger: ($logger ?? new NullLogger()));
	}//end reader()

	/**
	 * A mail message is read as its subject and body, as the user.
	 *
	 * @return void
	 */
	public function testAMailMessageIsReadAsSubjectAndBody(): void {
		$this->mail->expects($this->once())->method('readMessage')->with('anne', ['id' => 42])
			->willReturn(['subject' => 'Permit', 'body' => 'Please renew.']);

		$this->assertSame(['text' => "Permit\nPlease renew.", 'organisation' => null], $this->reader()->read('mail', ['messageId' => '42'], 'anne'));
	}//end testAMailMessageIsReadAsSubjectAndBody()

	/**
	 * A mail message the reader answers with an error is not read.
	 *
	 * @return void
	 */
	public function testAMailErrorReadsNothing(): void {
		$this->mail->method('readMessage')->willReturn(['error' => 'not found', 'subject' => 'x']);

		$this->assertNull($this->reader()->read('mail', ['messageId' => 1], 'anne'));
	}//end testAMailErrorReadsNothing()

	/**
	 * An unknown source type reads nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownSourceReadsNothing(): void {
		$this->assertNull($this->reader()->read('calendar', [], 'anne'));
	}//end testAnUnknownSourceReadsNothing()

	/**
	 * A source that throws is logged at debug level and reads nothing.
	 *
	 * @return void
	 */
	public function testAFailingSourceIsLoggedAndReadsNothing(): void {
		$this->mail->method('readMessage')->willThrowException(new RuntimeException('imap down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')
			->with('Hermiq graph: a source record could not be read', $this->callback(static fn (array $context): bool => $context['sourceType'] === 'mail'));

		$this->assertNull($this->reader($logger)->read('mail', ['messageId' => 1], 'anne'));
	}//end testAFailingSourceIsLoggedAndReadsNothing()

	/**
	 * A file over the size limit, or a node that is not a file, is not read.
	 *
	 * @return void
	 */
	public function testAnOversizedOrNonFileNodeReadsNothing(): void {
		$big = $this->createMock(File::class);
		$big->method('getSize')->willReturn(2000000);
		$big->expects($this->never())->method('getContent');
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->willReturnOnConsecutiveCalls($big, $this->createMock(Folder::class));
		$this->root->method('getUserFolder')->with('anne')->willReturn($folder);

		$this->assertNull($this->reader()->read('file', ['fileId' => 7], 'anne'));
		$this->assertNull($this->reader()->read('file', ['fileId' => 8], 'anne'));
	}//end testAnOversizedOrNonFileNodeReadsNothing()

	/**
	 * A conversation found in neither transcript store reads nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownConversationReadsNothing(): void {
		$this->objects->expects($this->exactly(2))->method('find')->willReturn(null);

		$this->assertNull($this->reader()->read('conversation', ['conversationUuid' => 'c-1'], 'anne'));
	}//end testAnUnknownConversationReadsNothing()
}//end class
