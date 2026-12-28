<?php

/**
 * Coverage tests for RecordSummaryController: a parameter that is not a scalar is read as empty.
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

use OCA\Hermiq\Controller\RecordSummaryController;
use OCA\Hermiq\Kernel\Contracts\RecordSummaryServiceInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Parameter reading of the record summary routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\RecordSummaryController::class)]
class RecordSummaryControllerCoverageTest extends TestCase {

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

	public function testANonScalarParameterIsReadAsEmpty(): void {
		$summaries = $this->createMock(RecordSummaryServiceInterface::class);
		$summaries->expects($this->once())->method('status')->with('alice', '', 'zaak', '42')->willReturn(['summary' => null]);

		$response = (new RecordSummaryController($this->request(['register' => ['x'], 'schema' => 'zaak', 'objectId' => 42]), $summaries, $this->session()))
			->show();

		$this->assertSame(['summary' => null], $response->getData());
	}//end testANonScalarParameterIsReadAsEmpty()
}//end class
