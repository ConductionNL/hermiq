<?php

/**
 * Hermiq ScheduleRunAsResolver: whose identity a scheduled run uses.
 *
 * The agent's acting user goes first, then the schedule's owner, and only an
 * existing, enabled account is ever returned. OpenRegister and the user manager
 * are doubles.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use OCA\Hermiq\Service\Schedule\ScheduleRunAsResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for ScheduleRunAsResolver.
 */
class ScheduleRunAsResolverTest extends TestCase {

	/**
	 * A resolver whose agent lookup returns or throws the given value.
	 *
	 * @param ObjectEntity|RuntimeException|null $agent   What the agent lookup gives.
	 * @param array<string, bool>                $enabled The accounts that exist, by uid, and whether each is enabled.
	 *
	 * @return ScheduleRunAsResolver The resolver.
	 */
	private function resolver(ObjectEntity|RuntimeException|null $agent, array $enabled): ScheduleRunAsResolver {
		$objects = $this->createStub(type: ObjectService::class);
		if ($agent instanceof RuntimeException) {
			$objects->method('find')->willThrowException($agent);
		} else {
			$objects->method('find')->willReturn($agent);
		}

		$users = $this->createStub(type: IUserManager::class);
		$users->method('get')->willReturnCallback(
			function (string $uid) use ($enabled): ?IUser {
				if (array_key_exists($uid, $enabled) === false) {
					return null;
				}

				$user = $this->createStub(type: IUser::class);
				$user->method('isEnabled')->willReturn($enabled[$uid]);
				return $user;
			}
		);

		return new ScheduleRunAsResolver(objectService: $objects, userManager: $users);
	}//end resolver()

	/**
	 * A schedule for the given agent, owned by the given uid.
	 *
	 * @param string      $agentId The agent the schedule runs.
	 * @param string|null $owner   The schedule's owner.
	 *
	 * @return ObjectEntity The schedule.
	 */
	private static function schedule(string $agentId, ?string $owner): ObjectEntity {
		$schedule = new ObjectEntity();
		$schedule->setObject(['agentId' => $agentId]);
		$schedule->setOwner($owner);
		return $schedule;
	}//end schedule()

	/**
	 * An agent with the given acting user.
	 *
	 * @param string $actingUser The acting user, or an empty string for none.
	 *
	 * @return ObjectEntity The agent.
	 */
	private static function agent(string $actingUser): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setObject(['actingUser' => $actingUser]);
		return $agent;
	}//end agent()

	/**
	 * The agent's acting user wins over the schedule's owner.
	 *
	 * @return void
	 */
	public function testTheAgentsActingUserGoesFirst(): void {
		$resolver = $this->resolver(agent: self::agent(actingUser: ' svc-bot '), enabled: ['svc-bot' => true, 'alice' => true]);

		$this->assertSame(expected: 'svc-bot', actual: $resolver->resolveRunAs(schedule: self::schedule(agentId: 'a-1', owner: 'alice')));
	}//end testTheAgentsActingUserGoesFirst()

	/**
	 * A disabled or missing acting user falls back to the owner.
	 *
	 * @return void
	 */
	public function testADisabledOrMissingActingUserFallsBackToTheOwner(): void {
		$disabled = $this->resolver(agent: self::agent(actingUser: 'svc-bot'), enabled: ['svc-bot' => false, 'alice' => true]);
		$missing  = $this->resolver(agent: self::agent(actingUser: 'gone'), enabled: ['alice' => true]);

		$this->assertSame(expected: 'alice', actual: $disabled->resolveRunAs(schedule: self::schedule(agentId: 'a-1', owner: 'alice')));
		$this->assertSame(expected: 'alice', actual: $missing->resolveRunAs(schedule: self::schedule(agentId: 'a-1', owner: 'alice')));
	}//end testADisabledOrMissingActingUserFallsBackToTheOwner()

	/**
	 * An agent without an acting user, one that is not found, and one whose lookup fails all fall back to the owner.
	 *
	 * @return void
	 */
	public function testNoActingUserFallsBackToTheOwner(): void {
		$schedule = self::schedule(agentId: 'a-1', owner: 'alice');

		foreach ([self::agent(actingUser: ''), null, new RuntimeException(message: 'register down')] as $agent) {
			$resolver = $this->resolver(agent: $agent, enabled: ['alice' => true]);
			$this->assertSame(expected: 'alice', actual: $resolver->resolveRunAs(schedule: $schedule));
		}
	}//end testNoActingUserFallsBackToTheOwner()

	/**
	 * A schedule without an agent id does not look the agent up and runs as its owner.
	 *
	 * @return void
	 */
	public function testAScheduleWithoutAnAgentRunsAsItsOwner(): void {
		$objects = $this->createMock(type: ObjectService::class);
		$objects->expects($this->never())->method('find');
		$users = $this->createStub(type: IUserManager::class);
		$user  = $this->createStub(type: IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$users->method('get')->willReturn($user);

		$resolver = new ScheduleRunAsResolver(objectService: $objects, userManager: $users);

		$this->assertSame(expected: 'alice', actual: $resolver->resolveRunAs(schedule: self::schedule(agentId: '', owner: 'alice')));
	}//end testAScheduleWithoutAnAgentRunsAsItsOwner()

	/**
	 * No usable acting user and a blank, disabled or missing owner gives no identity.
	 *
	 * @return void
	 */
	public function testNoLiveIdentityGivesNull(): void {
		$resolver = $this->resolver(agent: self::agent(actingUser: ''), enabled: ['bob' => false]);

		$this->assertNull(actual: $resolver->resolveRunAs(schedule: self::schedule(agentId: 'a-1', owner: '  ')));
		$this->assertNull(actual: $resolver->resolveRunAs(schedule: self::schedule(agentId: 'a-1', owner: null)));
		$this->assertNull(actual: $resolver->resolveRunAs(schedule: self::schedule(agentId: 'a-1', owner: 'bob')));
		$this->assertNull(actual: $resolver->resolveRunAs(schedule: self::schedule(agentId: 'a-1', owner: 'nobody')));
	}//end testNoLiveIdentityGivesNull()
}//end class
