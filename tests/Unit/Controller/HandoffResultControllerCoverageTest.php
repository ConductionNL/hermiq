<?php

/**
 * Coverage tests for HandoffResultController's body handling: an empty body is
 * handed on as no result, a body that is not JSON is handed on as the raw text,
 * and outside an HTTP request the body reads as empty.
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

use OCA\Hermiq\Controller\HandoffResultController;
use OCA\Hermiq\Service\Handoff\WebhookHandoffs;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A controller whose raw body is injected.
 */
class HandoffResultCoverageController extends HandoffResultController {

	/**
	 * The raw body.
	 *
	 * @var string
	 */
	public string $raw = '';

	/**
	 * The injected body.
	 *
	 * @return string
	 */
	protected function readRawBody(): string {
		return $this->raw;
	}//end readRawBody()
}//end class

/**
 * Body handling of the handoff result webhook.
 */
#[CoversClass(\OCA\Hermiq\Controller\HandoffResultController::class)]
class HandoffResultControllerCoverageTest extends TestCase {

	/**
	 * A request carrying the token header.
	 *
	 * @return IRequest
	 */
	private function request(): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ($name === HandoffResultController::TOKEN_HEADER ? ' tok-1 ' : '')
		);
		return $request;
	}//end request()

	public function testOutsideAnHttpRequestTheBodyIsEmptyAndTheResultIsNull(): void {
		$webhooks = $this->createMock(WebhookHandoffs::class);
		$webhooks->expects($this->once())->method('acceptResult')->with('handoff-1', 'tok-1', $this->identicalTo(null))->willReturn(true);

		$response = (new HandoffResultController($this->request(), $webhooks))->post('handoff-1');

		$this->assertSame(202, $response->getStatus());
		$this->assertSame(['accepted' => true], $response->getData());
	}//end testOutsideAnHttpRequestTheBodyIsEmptyAndTheResultIsNull()

	public function testABodyThatIsNotJsonIsHandedOnAsText(): void {
		$webhooks = $this->createMock(WebhookHandoffs::class);
		$webhooks->expects($this->once())->method('acceptResult')->with('handoff-1', 'tok-1', 'plain {text')->willReturn(false);
		$controller = new HandoffResultCoverageController($this->request(), $webhooks);
		$controller->raw = 'plain {text';

		$response = $controller->post('handoff-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'not_found'], $response->getData());
	}//end testABodyThatIsNotJsonIsHandedOnAsText()
}//end class
