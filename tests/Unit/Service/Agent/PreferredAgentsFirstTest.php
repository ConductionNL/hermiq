<?php

/**
 * The agent list order a new chat picks from (companion-starts-on-a-plain-assistant):
 * the person's default agent, then the plain Assistant, the Agent builder last.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Agent
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Agent;

use OCA\Hermiq\Service\Agent\AgentCatalog;
use OCA\Hermiq\Service\Agent\PreferredAgentsFirst;
use OCA\Hermiq\Service\PersonalPreferences;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PreferredAgentsFirst.
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */
class PreferredAgentsFirstTest extends TestCase {

	/**
	 * The catalog over one page of rows, for a user with the given default agent.
	 *
	 * @param array<int, array<string, mixed>> $rows      The page AgentCatalog returns.
	 * @param string                           $preferred The stored default agent.
	 *
	 * @return PreferredAgentsFirst
	 */
	private function catalog(array $rows, string $preferred=''): PreferredAgentsFirst {
		$inner = $this->createMock(originalClassName: AgentCatalog::class);
		$inner->method('page')->willReturn(value: ['results' => $rows, 'total' => 40, 'limit' => 20, 'offset' => 0]);
		$inner->method('row')->willReturn(value: ['uuid' => 'a-row']);

		$config = $this->createMock(originalClassName: IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			callback: static function (string $uid, string $app, string $key) use ($preferred): string {
				if ($key === 'pref_default-agent') {
					return $preferred;
				}

				return '';
			}
		);

		return new PreferredAgentsFirst(catalog: $inner, preferences: new PersonalPreferences(config: $config));

	}//end catalog()

	/**
	 * The rows the tests order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(): array {
		return [
			['uuid' => 'a-b', 'name' => 'Agent builder'],
			['uuid' => 'a-w', 'name' => 'Hulp bij Woo-besluit'],
			['uuid' => 'a-a', 'name' => 'Assistant'],
			['uuid' => 'a-x', 'name' => 'Expense checker'],
		];

	}//end rows()

	/**
	 * Without a default the plain Assistant leads and the Agent builder trails;
	 * the total and paging come through unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testThePlainAssistantLeadsAndTheBuilderTrails(): void {
		$page = $this->catalog(rows: $this->rows())->page(uid: 'alice', limit: 20, offset: 0);

		$this->assertSame(expected: ['a-a', 'a-w', 'a-x', 'a-b'], actual: array_column($page['results'], 'uuid'));
		$this->assertSame(expected: 40, actual: $page['total']);
		$this->assertSame(expected: 20, actual: $page['limit']);

	}//end testThePlainAssistantLeadsAndTheBuilderTrails()

	/**
	 * The person's own default agent comes before the plain Assistant.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testThePersonsDefaultAgentComesFirst(): void {
		$page = $this->catalog(rows: $this->rows(), preferred: 'a-w')->page(uid: 'alice', limit: 20, offset: 0);

		$this->assertSame(expected: ['a-w', 'a-a', 'a-x', 'a-b'], actual: array_column($page['results'], 'uuid'));

	}//end testThePersonsDefaultAgentComesFirst()

	/**
	 * A default that is not on the page leaves the usual order; ordering never
	 * adds or drops a row, and a row matched by its id counts as the default.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testADefaultNotOnThePageKeepsTheRows(): void {
		$catalog = $this->catalog(rows: []);
		$rows = [['uuid' => 'a-b', 'name' => 'Agent builder'], ['uuid' => 'a-1', 'name' => 'One'], ['id' => 'a-2', 'name' => 'Two']];

		$names = array_column($catalog->ordered(rows: $rows, preferred: 'gone'), 'name');

		$this->assertSame(expected: ['One', 'Two', 'Agent builder'], actual: $names);
		$this->assertSame(expected: 'Two', actual: $catalog->ordered(rows: $rows, preferred: 'a-2')[0]['name']);
		$this->assertSame(expected: [], actual: $catalog->ordered(rows: [], preferred: ''));

	}//end testADefaultNotOnThePageKeepsTheRows()

	/**
	 * One agent's row comes from AgentCatalog unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function testARowIsPassedThrough(): void {
		$this->assertSame(expected: ['uuid' => 'a-row'], actual: $this->catalog(rows: [])->row(agent: new ObjectEntity(), uid: 'alice'));

	}//end testARowIsPassedThrough()
}//end class
