<?php

/**
 * Coverage tests for KnowledgeBaseController: an upload request without files
 * hands the service an empty upload list.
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

use OCA\Hermiq\Controller\KnowledgeBaseController;
use OCA\Hermiq\Kernel\Contracts\KnowledgeBaseServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SourceSharingInspectorInterface;
use OCA\Hermiq\Service\KnowledgeBase\VectorFacadeProbe;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An upload request that carries no files.
 */
#[CoversClass(\OCA\Hermiq\Controller\KnowledgeBaseController::class)]
class KnowledgeBaseControllerCoverageTest extends TestCase {

	public function testAnUploadWithoutFilesHandsOnNoUploads(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getUploadedFile')->willReturn(null);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$service = $this->createMock(KnowledgeBaseServiceInterface::class);
		$service->expects($this->once())->method('upload')->with('kb-1', 'alice', [])->willReturn([]);

		$response = (new KnowledgeBaseController(
			$request,
			$service,
			$this->createMock(SourceSharingInspectorInterface::class),
			$this->createMock(VectorFacadeProbe::class),
			$session
		))->upload('kb-1');

		$this->assertSame(['results' => []], $response->getData());
	}//end testAnUploadWithoutFilesHandsOnNoUploads()
}//end class
