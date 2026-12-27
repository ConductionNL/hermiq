<?php

/**
 * Coverage tests for ScheduleWhenController's model fallback and timezone: a
 * one-off time from the model is read back with its single run, a one-off
 * without a time is unreadable, and an unknown timezone falls back to UTC.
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

use DateTimeImmutable;
use OCA\Hermiq\Controller\ScheduleWhenController;
use OCA\Hermiq\Kernel\Contracts\ProviderFactoryInterface;
use OCA\Hermiq\Service\ScheduleWhenParser;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Once-rules from the model and the timezone fallback.
 */
#[CoversClass(\OCA\Hermiq\Controller\ScheduleWhenController::class)]
#[UsesClass(\OCA\Hermiq\Service\ScheduleWhenParser::class)]
class ScheduleWhenControllerCoverageTest extends TestCase {

	/**
	 * The controller for lead in the given timezone, whose model answers $answer.
	 *
	 * @param string $answer The model's answer.
	 * @param string $zone   The user's timezone setting.
	 *
	 * @return ScheduleWhenController
	 */
	private function controller(string $answer, string $zone): ScheduleWhenController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('lead');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn($zone);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new DateTimeImmutable('2026-11-13T09:00:00+00:00'));
		$providers = $this->createMock(ProviderFactoryInterface::class);
		$providers->method('generateText')->willReturn($answer);

		return new ScheduleWhenController(
			appName: 'hermiq',
			request: $this->createMock(IRequest::class),
			parser: new ScheduleWhenParser(),
			providers: $providers,
			userSession: $session,
			config: $config,
			time: $time,
			logger: new NullLogger()
		);
	}//end controller()

	public function testAOneOffTimeFromTheModelHasItsSingleRunInUtcForAnUnknownZone(): void {
		$response = $this->controller('{"kind":"once","runAt":"2026-12-24T18:00:00+00:00"}', 'Mars/Olympus')
			->parse(text: 'on christmas eve in the evening', locale: 'en');

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('once', $data['kind']);
		$this->assertSame('2026-12-24T18:00:00+00:00', $data['runAt']);
		$this->assertSame(['2026-12-24T18:00:00+00:00'], $data['nextRuns']);
		$this->assertSame('model', $data['source']);
		$this->assertStringEndsWith(', UTC', $data['readback']);
	}//end testAOneOffTimeFromTheModelHasItsSingleRunInUtcForAnUnknownZone()

	public function testAOneOffWithoutATimeIsUnreadable(): void {
		$response = $this->controller('{"kind":"once","runAt":20261224}', 'Europe/Amsterdam')
			->parse(text: 'on christmas eve in the evening', locale: 'nl');

		$this->assertSame(422, $response->getStatus());
		$this->assertSame('Dat kon ik niet lezen. Probeer bijvoorbeeld: elke werkdag om 8:00.', $response->getData()['message']);
	}//end testAOneOffWithoutATimeIsUnreadable()
}//end class
