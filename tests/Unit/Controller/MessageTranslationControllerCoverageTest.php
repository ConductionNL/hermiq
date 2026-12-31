<?php

/**
 * Coverage tests for MessageTranslationController: a glossary that is not a list is sent as no glossary.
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

use OCA\Hermiq\Controller\MessageTranslationController;
use OCA\Hermiq\Kernel\Contracts\MessageTranslationEngineInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Glossary handling of a message translation.
 */
#[CoversClass(\OCA\Hermiq\Controller\MessageTranslationController::class)]
#[UsesClass(\OCA\Hermiq\Service\Translation\TranslationDisclosure::class)]
class MessageTranslationControllerCoverageTest extends TestCase {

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

	/**
	 * A request answering parameters from the map.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return IRequest
	 */
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));
		return $request;
	}//end request()

	public function testAGlossaryThatIsNotAListIsSentAsNone(): void {
		$engine = $this->createMock(MessageTranslationEngineInterface::class);
		$engine->expects($this->once())->method('translate')->with('Goedemorgen', 'en', [], null, '')->willReturn(['text' => 'Good morning']);

		$response = (new MessageTranslationController(
			$this->request(['sourceText' => 'Goedemorgen', 'targetLanguage' => 'en', 'glossary' => 'zaak=case']),
			$this->session(),
			$engine,
			$this->createMock(LoggerInterface::class)
		))->translate();

		$this->assertSame(['text' => 'Good morning'], $response->getData());
	}//end testAGlossaryThatIsNotAListIsSentAsNone()
}//end class
