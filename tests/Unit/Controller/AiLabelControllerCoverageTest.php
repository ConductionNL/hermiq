<?php

/**
 * Coverage tests for AiLabelController: a file id below one or a file lookup that throws is not found, and nothing is marked.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\AiLabelController;
use OCA\Hermiq\Kernel\Contracts\AgentArtefactMarkerInterface;
use OCA\Hermiq\Kernel\Contracts\AiLabelStatsServiceInterface;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Not-found paths of marking an AI-made file as reviewed.
 */
#[CoversClass(\OCA\Hermiq\Controller\AiLabelController::class)]
class AiLabelControllerCoverageTest extends TestCase {

	/**
	 * A session with alice signed in.
	 *
	 * @return IUserSession
	 */
	private function session(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	public function testAFileIdBelowOneIsNotFoundWithoutALookup(): void {
		$root = $this->createMock(IRootFolder::class);
		$root->expects($this->never())->method('getUserFolder');
		$marker = $this->createMock(AgentArtefactMarkerInterface::class);
		$marker->expects($this->never())->method('markReviewed');

		$response = (new AiLabelController($this->createMock(IRequest::class), $marker, $this->createMock(AiLabelStatsServiceInterface::class), $root, $this->session()))
			->markReviewed(0);

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'File not found.'], $response->getData());
	}//end testAFileIdBelowOneIsNotFoundWithoutALookup()

	public function testAFileLookupThatThrowsIsNotFound(): void {
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willThrowException(new RuntimeException('no folder'));
		$marker = $this->createMock(AgentArtefactMarkerInterface::class);
		$marker->expects($this->never())->method('markReviewed');

		$response = (new AiLabelController($this->createMock(IRequest::class), $marker, $this->createMock(AiLabelStatsServiceInterface::class), $root, $this->session()))
			->markReviewed(42);

		$this->assertSame(404, $response->getStatus());
	}//end testAFileLookupThatThrowsIsNotFound()
}//end class
