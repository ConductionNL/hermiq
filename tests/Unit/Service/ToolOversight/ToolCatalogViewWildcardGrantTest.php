<?php

/**
 * The wildcard grant that covers a tool id is found from the id's coordinates, not by splitting it.
 *
 * @category Tests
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
 * @spec openspec/specs/structured-tool-grants/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\ToolOversight;

use OCA\Hermiq\Service\ToolOversight\ToolCatalogView;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Reads the private `wildcardGrant` the way the catalogue's "granted by" column does.
 */
class ToolCatalogViewWildcardGrantTest extends TestCase {

	/**
	 * Ask the catalogue which grant covers an id.
	 *
	 * @param string             $id     The tool id.
	 * @param array<int, string> $grants The agent's grants.
	 *
	 * @return string|null The covering grant.
	 */
	private function covering(string $id, array $grants): ?string {
		$view   = new ToolCatalogView($this->createMock(ToolRegistryFacade::class), new ToolGrantResolver(), $this->createMock(IAppConfig::class));
		$method = new ReflectionMethod($view, 'wildcardGrant');

		return $method->invoke($view, $id, $grants);
	}//end covering()

	/**
	 * A three-part id is covered by the wildcard of its app and subject, read or read-write.
	 *
	 * @return void
	 */
	public function testAThreePartIdIsCoveredByItsSubjectWildcard(): void {
		$this->assertSame('mail.message.*', $this->covering(id: 'mail.message.send', grants: ['calendar.event.*', 'mail.message.*']));
		$this->assertSame('mail.message.*:write', $this->covering(id: 'mail.message.send', grants: ['mail.message.*:write']));
		$this->assertNull($this->covering(id: 'mail.message.send', grants: ['mail.thread.*']));
	}//end testAThreePartIdIsCoveredByItsSubjectWildcard()

	/**
	 * A hand-written two-part id and an id with a dotted subject have no subject wildcard.
	 *
	 * @return void
	 */
	public function testAHandWrittenIdAndADottedSubjectHaveNoWildcard(): void {
		$this->assertNull($this->covering(id: 'mail.sendMail', grants: ['mail.sendMail.*', 'mail.*']));
		$this->assertNull($this->covering(id: 'mail.thread.message.send', grants: ['mail.thread.*', 'mail.thread.message.*']));
		$this->assertNull($this->covering(id: 'webFetch', grants: ['webFetch.*']));
	}//end testAHandWrittenIdAndADottedSubjectHaveNoWildcard()

}//end class
