<?php

/**
 * Tests AgentCatalog: the agent list with owner, sharing and status.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Agent
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Agent;

use OCA\Hermiq\Service\Agent\AgentAvailabilityService;
use OCA\Hermiq\Service\Agent\AgentCatalog;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\PersonalPreferences;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The catalog reads through the Agent read rule, so paging and totals count
 * only the agents the user may use; an organisation admin sees every agent.
 *
 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
 */
class AgentCatalogTest extends TestCase {

	/**
	 * Object service double.
	 *
	 * @var ObjectService&MockObject
	 */
	private $objects;

	/**
	 * The arguments of each paginated search.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $searches = [];

	/**
	 * Availability double (the organisation admin check).
	 *
	 * @var AgentAvailabilityService&MockObject
	 */
	private $availability;

	/**
	 * Build the catalog over the given page of agents.
	 *
	 * @param array<int, ObjectEntity> $page       The rows the search returns.
	 * @param int                      $total      The total it reports.
	 * @param bool                     $orgAdmin   Whether alice administers org-1.
	 * @param string                   $activeOrg  The organisation active for the user.
	 * @param string                   $preferred  The user's stored default chat agent.
	 *
	 * @return AgentCatalog
	 */
	private function catalog(array $page, int $total, bool $orgAdmin = false, string $activeOrg = 'org-1', string $preferred = ''): AgentCatalog {
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->objects->method('searchObjectsPaginated')->willReturnCallback(
			function (array $query = [], bool $_rbac = true) use ($page, $total): array {
				$this->searches[] = ['query' => $query, 'rbac' => $_rbac];
				return ['results' => $page, 'total' => $total];
			}
		);

		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(static fn (string $uid, string $gid): bool => $gid === 'planning-desk');

		$this->availability = $this->createMock(AgentAvailabilityService::class);
		$this->availability->method('activeOrganisation')->willReturn($activeOrg);
		$this->availability->method('mayAdministerOrganisation')->willReturn($orgAdmin);
		$availability = $this->availability;

		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnCallback(static fn (string $uid): ?string => ['bob' => 'Bob de Vries', 'alice' => 'Alice'][$uid] ?? null);

		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn (string $uid, string $app, string $key, mixed $default = ''): string => $key === 'pref_default-agent' ? $preferred : (string)$default
		);

		return new AgentCatalog(
			objectService: $this->objects,
			agentAccess: new AgentAccessService($this->objects, new NullLogger(), $groups),
			availability: $availability,
			userManager: $users,
			preferences: new PersonalPreferences($config),
		);

	}//end catalog()

	/**
	 * A stored agent.
	 *
	 * @param string               $uuid  Its id.
	 * @param array<string, mixed> $data  Its payload.
	 * @param string               $owner Its owner.
	 *
	 * @return ObjectEntity
	 */
	private function agent(string $uuid, array $data, string $owner): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setUuid($uuid);
		$agent->setOwner($owner);
		$agent->setOrganisation('org-1');
		$agent->setObject($data);
		return $agent;

	}//end agent()

	/**
	 * A user's page reads through the read rule, and the total counts only what they may use.
	 *
	 * @return void
	 */
	public function testAUserPageReadsThroughTheRuleWithItsOwnTotal(): void {
		$catalog = $this->catalog(
			[
				$this->agent('a-1', ['name' => 'Permit reminder', 'isPrivate' => false, 'active' => false, 'prompt' => 'p'], 'bob'),
				$this->agent('a-2', ['name' => 'Planning desk helper', 'isPrivate' => true, 'groups' => ['planning-desk']], 'bob'),
			],
			12
		);

		$page = $catalog->page(uid: 'alice', limit: 10, offset: 10);

		$this->assertTrue($this->searches[0]['rbac'], 'A user reads through the Agent read rule.');
		$this->assertSame(10, $this->searches[0]['query']['_limit']);
		$this->assertSame(10, $this->searches[0]['query']['_offset']);
		$this->assertSame(12, $page['total']);
		$this->assertCount(2, $page['results']);

		$first = $page['results'][0];
		$this->assertSame('bob', $first['owner']);
		$this->assertSame('Bob de Vries', $first['ownerDisplayName']);
		$this->assertSame('organisation', $first['sharing']);
		$this->assertFalse($first['active']);
		$this->assertSame('people-and-groups', $page['results'][1]['sharing']);
		$this->assertTrue($page['results'][1]['active']);
		$this->assertArrayNotHasKey('visibleBecause', $first);

	}//end testAUserPageReadsThroughTheRuleWithItsOwnTotal()

	/**
	 * An organisation admin reads every agent; one they could not otherwise use
	 * carries the reason and no prompt or tools.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-organisation-admin-sees-every-agent-of-the-organisation-req-agshare-004
	 *
	 * @return void
	 */
	public function testAnOrganisationAdminSeesEveryAgentWithTheReason(): void {
		$catalog = $this->catalog(
			[
				$this->agent('a-3', ['name' => 'Salary helper', 'isPrivate' => true, 'prompt' => 'secret', 'tools' => ['x.y']], 'bob'),
				$this->agent('a-4', ['name' => 'Mine', 'isPrivate' => true, 'prompt' => 'mine'], 'alice'),
			],
			2,
			true
		);

		$page = $catalog->page(uid: 'alice', limit: 50, offset: 0);

		$this->assertFalse($this->searches[0]['rbac'], 'An organisation admin reads past the rule.');
		$hidden = $page['results'][0];
		$this->assertSame('organisation admin', $hidden['visibleBecause']);
		$this->assertSame('Salary helper', $hidden['name']);
		$this->assertSame('only-me', $hidden['sharing']);
		$this->assertArrayNotHasKey('prompt', $hidden);
		$this->assertArrayNotHasKey('tools', $hidden);
		$this->assertSame('mine', $page['results'][1]['prompt']);
		$this->assertArrayNotHasKey('visibleBecause', $page['results'][1]);

	}//end testAnOrganisationAdminSeesEveryAgentWithTheReason()

	/**
	 * A user with no active organisation administers nothing: the page reads
	 * through the rule, and the admin check is never asked about an empty
	 * organisation.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-organisation-admin-sees-every-agent-of-the-organisation-req-agshare-004
	 *
	 * @return void
	 */
	public function testNoActiveOrganisationMeansNoAdminView(): void {
		$catalog = $this->catalog(
			[$this->agent('a-6', ['name' => 'Salary helper', 'isPrivate' => true, 'prompt' => 'secret'], 'bob')],
			1,
			true,
			''
		);
		$this->availability->expects($this->never())->method('mayAdministerOrganisation');

		$page = $catalog->page(uid: 'alice', limit: 20, offset: 0);

		$this->assertTrue($this->searches[0]['rbac'], 'Without an active organisation the read rule applies.');
		$this->assertSame([], $page['results'], 'A private agent of someone else is not shown.');
		$this->assertSame(1, $page['total']);

	}//end testNoActiveOrganisationMeansNoAdminView()

	/**
	 * One agent: the full row for someone who may use it, the reduced row for an
	 * organisation admin, nothing for anyone else.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-organisation-admin-sees-every-agent-of-the-organisation-req-agshare-004
	 *
	 * @return void
	 */
	public function testOneRowByWhoAsks(): void {
		$private = $this->agent('a-5', ['name' => 'Private', 'isPrivate' => true, 'prompt' => 'p'], 'bob');

		$this->assertNull($this->catalog([], 0)->row(agent: $private, uid: 'mallory'));
		$reduced = $this->catalog([], 0, true)->row(agent: $private, uid: 'alice');
		$this->assertSame('organisation admin', $reduced['visibleBecause']);
		$this->assertArrayNotHasKey('prompt', $reduced);
		$this->assertSame('p', $this->catalog([], 0)->row(agent: $private, uid: 'bob')['prompt']);

	}//end testOneRowByWhoAsks()

	/**
	 * Exact rows, in key order, for a user page, an admin page and single rows: a
	 * row the reader may not use and does not administer is left out, a non-object
	 * entry is skipped, and an admin sees the reduced fields with the reason.
	 *
	 * @return void
	 */
	public function testExactRowsByWhoAsks(): void {
		$open = $this->agent(uuid: 'a-1', data: ['name' => 'Open', 'isPrivate' => false, 'prompt' => 'p', 'icon' => 'i'], owner: 'bob');
		$closed = $this->agent(
			uuid: 'a-2',
			data: ['name' => 'Closed', 'isPrivate' => true, 'prompt' => 's', 'description' => 'd', 'active' => false, 'invitedUsers' => ['carol']],
			owner: 'zed'
		);
		$openRow = [
			'id' => 'a-1',
			'name' => 'Open',
			'isPrivate' => false,
			'prompt' => 'p',
			'icon' => 'i',
			'uuid' => 'a-1',
			'owner' => 'bob',
			'ownerDisplayName' => 'Bob de Vries',
			'organisation' => 'org-1',
			'sharing' => 'organisation',
			'active' => true,
			'created' => null,
			'updated' => null,
		];
		$reducedRow = [
			'name' => 'Closed',
			'isPrivate' => true,
			'description' => 'd',
			'active' => false,
			'visibleBecause' => 'organisation admin',
			'id' => 'a-2',
			'uuid' => 'a-2',
			'owner' => 'zed',
			'ownerDisplayName' => 'zed',
			'organisation' => 'org-1',
			'sharing' => 'people-and-groups',
		];

		$userPage = $this->catalog(page: [$open, 'junk', $closed], total: 3)->page(uid: 'alice', limit: 5, offset: 0);
		$adminPage = $this->catalog(page: [$open, $closed], total: 2, orgAdmin: true)->page(uid: 'alice', limit: 5, offset: 0);

		$this->assertSame(expected: ['results' => [$openRow], 'total' => 3, 'limit' => 5, 'offset' => 0], actual: $userPage);
		$this->assertSame(
			expected: [
				'results' => [$openRow, $reducedRow + ['created' => null, 'updated' => null]],
				'total' => 2,
				'limit' => 5,
				'offset' => 0,
			],
			actual: $adminPage
		);
		$this->assertSame(expected: $openRow, actual: $this->catalog(page: [], total: 0)->row(agent: $open, uid: 'alice'));
		$this->assertNull(actual: $this->catalog(page: [], total: 0)->row(agent: $closed, uid: 'alice'));

	}//end testExactRowsByWhoAsks()

	/**
	 * The three sharing choices, read from the three stored fields.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-agent-owner-decides-who-can-use-the-agent-req-agshare-001
	 *
	 * @return void
	 */
	public function testSharingIsReadFromTheThreeFields(): void {
		$catalog = $this->catalog([], 0);

		$this->assertSame('only-me', $catalog->sharing(data: ['isPrivate' => true]));
		$this->assertSame('only-me', $catalog->sharing(data: ['isPrivate' => true, 'invitedUsers' => [], 'groups' => []]));
		$this->assertSame('people-and-groups', $catalog->sharing(data: ['isPrivate' => true, 'invitedUsers' => ['carol']]));
		$this->assertSame('organisation', $catalog->sharing(data: ['isPrivate' => false, 'groups' => ['x']]));
		$this->assertSame('organisation', $catalog->sharing(data: []));

	}//end testSharingIsReadFromTheThreeFields()

	/**
	 * Without a stored default the plain Assistant comes first and the Agent builder last.
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 *
	 * @return void
	 */
	public function testThePlainAssistantLeadsAndTheBuilderTrails(): void {
		$catalog = $this->catalog(
			[
				$this->agent('a-b', ['name' => 'Agent builder', 'isPrivate' => false], 'admin'),
				$this->agent('a-w', ['name' => 'Woo helper', 'isPrivate' => false], 'bob'),
				$this->agent('a-a', ['name' => 'Assistant', 'isPrivate' => false], 'admin'),
				$this->agent('a-x', ['name' => 'Expense checker', 'isPrivate' => false], 'bob'),
			],
			4
		);

		$page = $catalog->page(uid: 'alice', limit: 50, offset: 0);

		$this->assertSame(['a-a', 'a-w', 'a-x', 'a-b'], array_column($page['results'], 'uuid'));
		$this->assertSame(4, $page['total']);

	}//end testThePlainAssistantLeadsAndTheBuilderTrails()

	/**
	 * The person's own default chat agent comes before the plain Assistant.
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 *
	 * @return void
	 */
	public function testThePersonsDefaultAgentComesFirst(): void {
		$catalog = $this->catalog(
			[
				$this->agent('a-a', ['name' => 'Assistant', 'isPrivate' => false], 'admin'),
				$this->agent('a-b', ['name' => 'Agent builder', 'isPrivate' => false], 'admin'),
				$this->agent('a-w', ['name' => 'Hulp bij Woo-besluit', 'isPrivate' => false], 'bob'),
			],
			3,
			preferred: 'a-w'
		);

		$page = $catalog->page(uid: 'alice', limit: 50, offset: 0);

		$this->assertSame(['a-w', 'a-a', 'a-b'], array_column($page['results'], 'uuid'));

	}//end testThePersonsDefaultAgentComesFirst()

	/**
	 * A default that is not on the page changes nothing but the usual order, and
	 * ordering never adds or drops a row.
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 *
	 * @return void
	 */
	public function testADefaultNotOnThePageKeepsTheRows(): void {
		$catalog = $this->catalog([], 0);
		$rows = [
			['uuid' => 'a-b', 'name' => 'Agent builder'],
			['uuid' => 'a-1', 'name' => 'One'],
			['uuid' => 'a-2', 'name' => 'Two'],
		];

		$this->assertSame(['a-1', 'a-2', 'a-b'], array_column($catalog->ordered(rows: $rows, preferred: 'gone'), 'uuid'));
		$this->assertSame(['a-b', 'a-1', 'a-2'], array_column($catalog->ordered(rows: $rows, preferred: 'a-b'), 'uuid'));
		$this->assertSame([], $catalog->ordered(rows: [], preferred: ''));

	}//end testADefaultNotOnThePageKeepsTheRows()
}//end class
