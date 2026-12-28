<?php

/**
 * Every tool catalogue entry carries a reach from the closed vocabulary.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\ToolOversight
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-tool-governance/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\ToolOversight;

use OCA\Hermiq\Service\ToolOversight\ToolCatalogView;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\ToolOversight\ToolCatalogView
 */
class ToolCatalogViewReachTest extends TestCase {

	/**
	 * The catalogue of an agent that holds no grants, over the given descriptors.
	 *
	 * @param array<int, array<string, mixed>> $descriptors The registry's tool descriptors.
	 *
	 * @return array<int, array<string, mixed>> The catalogue entries.
	 */
	private function entries(array $descriptors): array {
		$registry = $this->createMock(originalClassName: ToolRegistryFacade::class);
		$registry->method('listTools')->willReturn($descriptors);
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(30);

		$agent = new ObjectEntity();
		$agent->setUuid('agent-x');
		$agent->setObject(['tools' => []]);

		$view = new ToolCatalogView(toolRegistry: $registry, grantResolver: new ToolGrantResolver(), appConfig: $appConfig);
		return $view->forAgent(agent: $agent)['tools'];

	}//end entries()

	/**
	 * Native and derived tools alike come back with a reach from the closed vocabulary.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-every-catalogue-entry-carries-a-reach
	 *
	 * @return void
	 */
	public function testEveryEntryCarriesAReachFromTheClosedVocabulary(): void {
		$entries = $this->entries(
			[
				['name' => 'listFiles'],
				['name' => 'pipelinq.lead.search'],
				['name' => 'openregister.objects.list'],
				['name' => 'mailer.send', 'reach' => 'instance'],
				['name' => 'calendar.event.get', 'reach' => 'self'],
			]
		);

		$this->assertCount(5, $entries);
		foreach ($entries as $entry) {
			$this->assertArrayHasKey('reach', $entry, $entry['id'] . ' has a reach key');
			$this->assertContains($entry['reach'], ToolReachResolver::ORDER, $entry['id'] . ' reach is in the closed vocabulary');
		}

		$byId = array_column($entries, 'reach', 'id');
		$this->assertSame('instance', $byId['mailer.send'], 'a declared reach is kept');
		$this->assertSame('self', $byId['calendar.event.get'], 'a declared reach is kept');

	}//end testEveryEntryCarriesAReachFromTheClosedVocabulary()

	/**
	 * A descriptor with no declared reach, and one declaring a value outside the vocabulary, come back as external.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-a-tool-whose-descriptor-declares-no-reach-is-returned-as-external
	 *
	 * @return void
	 */
	public function testADescriptorWithoutAValidReachIsReturnedAsExternal(): void {
		$entries = $this->entries(
			[
				['name' => 'unknownshape'],
				['name' => 'opaque.tool', 'reach' => null],
				['name' => 'odd.tool', 'reach' => 'galaxy'],
			]
		);

		$byId = array_column($entries, 'reach', 'id');
		$this->assertSame(['unknownshape', 'opaque.tool', 'odd.tool'], array_keys($byId));
		foreach ($byId as $id => $reach) {
			$this->assertSame('external', $reach, $id . ' fails closed to external');
		}

	}//end testADescriptorWithoutAValidReachIsReturnedAsExternal()

}//end class
