<?php

/**
 * Coverage tests for AiFeatureRunController: a person who must first finish the AI course is refused with a 403 naming the course.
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

use OCA\Hermiq\Controller\AiFeatureRunController;
use OCA\Hermiq\Kernel\Contracts\DocumentFeatureRunInterface;
use OCA\Hermiq\Service\Literacy\LiteracyRequiredException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The literacy refusal of running an AI feature on a document.
 */
#[CoversClass(\OCA\Hermiq\Controller\AiFeatureRunController::class)]
#[UsesClass(\OCA\Hermiq\Service\Literacy\LiteracyRequiredException::class)]
class AiFeatureRunControllerCoverageTest extends TestCase {

	public function testARunBeforeTheCourseIsRefusedWithTheCourse(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$run = $this->createMock(DocumentFeatureRunInterface::class);
		$run->method('run')->willThrowException(new LiteracyRequiredException());

		$response = (new AiFeatureRunController($this->createMock(IRequest::class), $run, $session, $this->createMock(LoggerInterface::class)))
			->runOnDocument('samenvatten');

		$this->assertSame(403, $response->getStatus());
		$this->assertSame(
			[
				'error' => 'Finish the short course Working with AI first.',
				'errorCode' => 'ai_literacy_required',
				'courseUrl' => '/apps/hermiq/ai-literacy',
			],
			$response->getData()
		);
	}//end testARunBeforeTheCourseIsRefusedWithTheCourse()
}//end class
