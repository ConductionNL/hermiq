<?php

/**
 * A skill's published GitHub copy is only ever pushed by a person (skills-marketplace).
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Architecture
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
 * @spec openspec/specs/skills-marketplace/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Scans the code (not the comments) of lib/ for what can push an update to GitHub.
 */
class RepublishIsNeverAutomaticTest extends TestCase {

	/**
	 * The code paths that run without a person asking: jobs, listeners, repair steps, commands.
	 *
	 * @var list<string>
	 */
	private const UNATTENDED = ['BackgroundJob/', 'Listener/', 'Repair/', 'Command/', 'Event/', 'Lifecycle/'];


	/**
	 * Whether the code (comments and docblocks skipped) of a PHP source contains a needle.
	 *
	 * @param string $source PHP source.
	 * @param string $needle The identifier to look for.
	 *
	 * @return bool
	 */
	public static function codeMentions(string $source, string $needle): bool {
		foreach (token_get_all($source) as $token) {
			if (is_array($token) === false || in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) === true) {
				continue;
			}

			if (str_contains($token[1], $needle) === true) {
				return true;
			}
		}

		return false;

	}//end codeMentions()


	/**
	 * The scan sees code and ignores comments.
	 *
	 * @return void
	 */
	public function testTheScanSeesCodeButNotComments(): void {
		$this->assertTrue(self::codeMentions(source: "<?php\n\$this->push->pushUpdate(package: \$p);\n", needle: 'pushUpdate'));
		$this->assertFalse(self::codeMentions(source: "<?php\n// pushUpdate is never called here\n/** pushUpdate */\n", needle: 'pushUpdate'));

	}//end testTheScanSeesCodeButNotComments()


	/**
	 * Only the person-triggered republish endpoint and the agent git push call pushUpdate(),
	 * and nothing that runs unattended reaches the republish endpoint.
	 *
	 * @spec openspec/specs/skills-marketplace/spec.md#scenario-republish-never-happens-automatically
	 *
	 * @return void
	 */
	public function testNoUnattendedCodePathRepublishesASkill(): void {
		$lib       = dirname(__DIR__, 3) . '/lib';
		$callers   = [];
		$unattended = [];
		$scanned   = 0;
		$files     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lib, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$scanned++;
			$path   = substr($file->getPathname(), strlen($lib) + 1);
			$source = (string)file_get_contents($file->getPathname());
			if (self::codeMentions(source: $source, needle: 'pushUpdate') === true
				&& str_starts_with($path, 'Kernel/Contracts/') === false
				&& $path !== 'Service/FederatedStorePublisher.php'
			) {
				$callers[] = $path;
			}

			foreach (self::UNATTENDED as $prefix) {
				if (str_starts_with($path, $prefix) === true
					&& (self::codeMentions(source: $source, needle: 'SkillVersionController') === true
					|| self::codeMentions(source: $source, needle: 'SkillRepublishRun') === true
					|| self::codeMentions(source: $source, needle: 'pushUpdate') === true)
				) {
					$unattended[] = $path;
				}
			}
		}//end foreach

		sort($callers);
		$this->assertGreaterThan(500, $scanned, 'the scan must actually walk lib/');
		$this->assertSame(['Controller/SkillVersionController.php', 'Service/Agent/AgentGitService.php'], $callers);
		$this->assertSame([], $unattended);

	}//end testNoUnattendedCodePathRepublishesASkill()
}//end class
