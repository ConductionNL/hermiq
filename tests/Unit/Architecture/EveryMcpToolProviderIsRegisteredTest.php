<?php

/**
 * Every IMcpToolProvider class in lib/Mcp is reachable through the DI alias (app-manifest).
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Architecture
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-manifest/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Enumerates the provider classes by their source and checks the registrar names each.
 */
final class EveryMcpToolProviderIsRegisteredTest extends TestCase {

	/**
	 * A class under lib/Mcp that implements IMcpToolProvider is bound by McpRegistrar; at least one exists.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-manifest/spec.md
	 */
	public function testEveryProviderClassIsReachableThroughTheDiAlias(): void {
		$root = dirname(__DIR__, 3);
		$registrar = (string)file_get_contents($root . '/lib/Mcp/McpRegistrar.php');
		$providers = [];
		foreach ((array)glob($root . '/lib/Mcp/*.php') as $file) {
			$source = (string)file_get_contents($file);
			if (preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)[^{]*\bimplements\b[^{]*\bIMcpToolProvider\b/m', $source, $match) === 1) {
				$providers[] = $match[1];
			}
		}

		$this->assertNotSame([], $providers, 'the scan must find the provider, or it proves nothing');
		foreach ($providers as $provider) {
			$this->assertStringContainsString($provider . '::class', $registrar, $provider . ' implements IMcpToolProvider but McpRegistrar never binds it');
		}
	}//end testEveryProviderClassIsReachableThroughTheDiAlias()
}//end class
