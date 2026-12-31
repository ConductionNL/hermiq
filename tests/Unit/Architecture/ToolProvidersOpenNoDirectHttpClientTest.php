<?php

/**
 * Hermiq's tool providers reach remote systems through OpenConnector, never through
 * a direct HTTP client, except for the tools the nc-native-tools spec names.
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
 * @spec openspec/specs/nc-native-tools/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Scans the code (not the comments) of the tool-provider layer for direct HTTP clients.
 */
class ToolProvidersOpenNoDirectHttpClientTest extends TestCase {

	/**
	 * The directories under lib/ that implement agent tools: the MCP providers and
	 * the services a tool call is dispatched to.
	 *
	 * @var list<string>
	 */
	private const TOOL_LAYER = [
		'Mcp',
		'Service/Engine',
		'Service/NcNative',
		'Service/CustomTool',
		'Service/Browser',
		'Service/ComputerUse',
		'Service/CodeSandbox',
		'Service/Handoff',
		'Service/Graph',
		'Service/Memory',
		'Service/Talk',
		'Service/Files',
		'Service/Workspace',
		'Service/Research',
		'Service/ToolAccess',
		'Service/Mcp',
	];

	/**
	 * The one directory the spec's exception list covers: hermiq.webSearch and
	 * hermiq.webFetch, behind the web-research egress guard.
	 *
	 * @var string
	 */
	private const EXCEPTION = 'Service/WebResearch';

	/**
	 * Names that open an outbound HTTP connection.
	 *
	 * @var list<string>
	 */
	private const HTTP_CLIENTS = [
		'OCP\\Http\\Client\\IClientService',
		'OCP\\Http\\Client\\IClient',
		'GuzzleHttp\\',
		'curl_init',
		'curl_exec',
		'fsockopen',
		'stream_socket_client',
	];


	/**
	 * Every direct HTTP client the given PHP source names in code or strings.
	 *
	 * Comments and docblocks are skipped: explaining why a tool does not open a
	 * client is not opening one.
	 *
	 * @param string $source PHP source.
	 *
	 * @return list<string>
	 */
	public static function httpClientReferences(string $source): array {
		$found = [];
		foreach (token_get_all($source) as $token) {
			if (is_array($token) === false || in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) === true) {
				continue;
			}

			$text = ltrim(str_replace('\\\\', '\\', trim($token[1], '\'"')), '\\');
			foreach (self::HTTP_CLIENTS as $client) {
				if ($text === $client || (str_ends_with($client, '\\') === true && str_starts_with($text, $client) === true)) {
					$found[] = $text;
					break;
				}
			}
		}

		return $found;

	}//end httpClientReferences()


	/**
	 * The scan sees a client in code and in a string, and none in a comment.
	 *
	 * @return void
	 */
	public function testTheScanSeesCodeAndStringsButNotComments(): void {
		$source = "<?php\n// tools call out via OCP\\Http\\Client\\IClientService only in web research\n"
			. "use OCP\\Http\\Client\\IClientService;\n"
			. "\$h = curl_init('https://example.org');\n"
			. "class_exists('GuzzleHttp\\\\Client');\n"
			. "\$x = new \\OCA\\OpenConnector\\Service\\CallService();\n";

		$this->assertSame(
			['OCP\\Http\\Client\\IClientService', 'curl_init', 'GuzzleHttp\\Client'],
			self::httpClientReferences(source: $source)
		);

	}//end testTheScanSeesCodeAndStringsButNotComments()


	/**
	 * No tool provider outside the spec's exception list opens a direct HTTP
	 * client, so a new tool that needs a remote system has to go through
	 * OpenConnector (or through an explicit spec change that names it).
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#scenario-no-other-tool-gains-this-exception-implicitly
	 * @spec openspec/specs/nc-native-tools/spec.md#scenario-an-agent-tool-needs-to-reach-an-external-non-nextcloud-system-unchanged-for-existing-tools
	 *
	 * @return void
	 */
	public function testNoToolProviderOutsideTheExceptionOpensAnHttpClient(): void {
		$lib      = dirname(__DIR__, 3) . '/lib';
		$offences = [];
		$scanned  = 0;
		foreach (self::TOOL_LAYER as $dir) {
			if (is_dir($lib . '/' . $dir) === false) {
				continue;
			}

			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lib . '/' . $dir, RecursiveDirectoryIterator::SKIP_DOTS));
			foreach ($files as $file) {
				if ($file->getExtension() !== 'php') {
					continue;
				}

				$scanned++;
				foreach (self::httpClientReferences(source: (string)file_get_contents($file->getPathname())) as $reference) {
					$offences[] = substr($file->getPathname(), strlen($lib) + 1) . ': ' . $reference;
				}
			}
		}

		$this->assertGreaterThan(100, $scanned, 'the scan must actually walk the tool layer');
		$this->assertSame([], $offences);

	}//end testNoToolProviderOutsideTheExceptionOpensAnHttpClient()


	/**
	 * The exception is real and narrow: only the two web-research tools hold the
	 * direct client, and each of them is constructed with the egress guard.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#scenario-no-other-tool-gains-this-exception-implicitly
	 *
	 * @return void
	 */
	public function testTheExceptionIsTheGuardedWebResearchToolsOnly(): void {
		$dir    = dirname(__DIR__, 3) . '/lib/' . self::EXCEPTION;
		$users  = [];
		$guards = [];
		foreach ((array)glob($dir . '/*.php') as $path) {
			$source = (string)file_get_contents((string)$path);
			if (self::httpClientReferences(source: $source) !== []) {
				$users[] = basename((string)$path);
				$guards[basename((string)$path)] = str_contains($source, 'private readonly WebResearchEgressGuard $guard');
			}
		}

		sort($users);
		$this->assertSame(['WebFetchService.php', 'WebSearchClient.php'], $users);
		$this->assertNotContains(false, $guards, 'every web-research client must pass the egress guard');

	}//end testTheExceptionIsTheGuardedWebResearchToolsOnly()
}//end class
