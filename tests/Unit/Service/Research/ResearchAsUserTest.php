<?php

/**
 * Unit tests for ResearchAsUser: a research run executes as the person who asked for it.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Research
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\Hermiq\Service\Research\ResearchAsUser;
use OCA\Hermiq\Service\Research\ResearchRunner;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ResearchAsUserTest extends TestCase {

	private ResearchRunner&MockObject $runner;

	private HandoffService&MockObject $handoffs;

	private IUserManager&MockObject $users;

	private IUserSession&MockObject $session;

	protected function setUp(): void {
		$this->runner   = $this->createMock(ResearchRunner::class);
		$this->handoffs = $this->createMock(HandoffService::class);
		$this->users    = $this->createMock(IUserManager::class);
		$this->session  = $this->createMock(IUserSession::class);
	}

	public function testTheRunExecutesAsTheRequesterAndTheSessionIsRestored(): void {
		$prior  = $this->createMock(IUser::class);
		$sanne  = $this->createMock(IUser::class);
		$this->handoffs->method('find')->with('h-1')->willReturn(['requestedBy' => 'sanne']);
		$this->users->method('get')->with('sanne')->willReturn($sanne);
		$this->session->method('getUser')->willReturn($prior);
		$calls = [];
		$this->session->expects(self::exactly(2))->method('setUser')
			->willReturnCallback(static function (?IUser $user) use (&$calls): void {
				$calls[] = $user;
			});
		$this->runner->expects(self::once())->method('run')->with('h-1')->willReturn('done');

		$this->subject()->run('h-1');

		self::assertSame([$sanne, $prior], $calls);
	}

	public function testTheSessionIsRestoredWhenTheRunThrows(): void {
		$prior = $this->createMock(IUser::class);
		$this->handoffs->method('find')->willReturn(['requestedBy' => 'sanne']);
		$this->users->method('get')->willReturn($this->createMock(IUser::class));
		$this->session->method('getUser')->willReturn($prior);
		$last = null;
		$this->session->method('setUser')->willReturnCallback(static function (?IUser $user) use (&$last): void {
			$last = $user;
		});
		$this->runner->method('run')->willThrowException(new RuntimeException('provider down'));

		try {
			$this->subject()->run('h-1');
			self::fail('The failure should pass through.');
		} catch (RuntimeException $e) {
			self::assertSame('provider down', $e->getMessage());
		}

		self::assertSame($prior, $last);
	}

	public function testAHandoffWithoutARequesterIsNotRun(): void {
		$this->handoffs->method('find')->willReturn(['label' => 'question']);
		$this->runner->expects(self::never())->method('run');
		$this->session->expects(self::never())->method('setUser');

		$this->subject()->run('h-1');
	}

	public function testAMissingHandoffIsNotRun(): void {
		$this->handoffs->method('find')->willReturn(null);
		$this->runner->expects(self::never())->method('run');

		$this->subject()->run('h-404');
	}

	public function testARequesterWhoNoLongerExistsIsNotRun(): void {
		$this->handoffs->method('find')->willReturn(['requestedBy' => 'gone']);
		$this->users->method('get')->with('gone')->willReturn(null);
		$this->runner->expects(self::never())->method('run');
		$this->session->expects(self::never())->method('setUser');

		$this->subject()->run('h-1');
	}

	private function subject(): ResearchAsUser {
		return new ResearchAsUser($this->runner, $this->handoffs, $this->users, $this->session);
	}
}
