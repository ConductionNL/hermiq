<?php

/**
 * Coverage tests for ChatImageController: an image that was created but whose
 * turns cannot be stored is reported as `not_stored`, with the file id logged.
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

use OCA\Hermiq\Controller\ChatImageController;
use OCA\Hermiq\Kernel\Contracts\ImageGenerationServiceInterface;
use OCA\Hermiq\Service\Chat\SessionTurns;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The store-failure path of creating an image in a chat.
 */
#[CoversClass(\OCA\Hermiq\Controller\ChatImageController::class)]
#[UsesClass(\OCA\Hermiq\Controller\Chat\ImageTurn::class)]
class ChatImageControllerCoverageTest extends TestCase {

	public function testAnImageWhoseTurnsCannotBeStoredIsReportedAsNotStored(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('anne');
		$user->method('getDisplayName')->willReturn('Anne');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$images = $this->createMock(ImageGenerationServiceInterface::class);
		$images->method('create')->willReturn(['fileId' => 902, 'name' => 'image-1.png']);
		$images->method('asAttachment')->willReturn(['fileId' => 902, 'name' => 'image-1.png']);

		$turns = $this->createMock(SessionTurns::class);
		$turns->method('refusalFor')->willReturn(null);
		$turns->expects($this->once())->method('store')->willThrowException(new RuntimeException('register offline'));

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'[ChatImageController] The image was created but the turns could not be stored',
			$this->callback(static fn (array $context): bool => $context['fileId'] === 902 && $context['exception'] instanceof RuntimeException)
		);

		$controller = new ChatImageController('hermiq', $this->createMock(IRequest::class), $session, $images, $turns, $l10n, $logger);
		$response = $controller->create('sess-1', 'A lighthouse');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(
			['error' => 'The image is in your Files, but it could not be added to the chat.', 'code' => 'not_stored'],
			$response->getData()
		);
	}//end testAnImageWhoseTurnsCannotBeStoredIsReportedAsNotStored()
}//end class
