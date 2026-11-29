<?php

/**
 * Guard: an Approval's decision fields are written only by the decision appliers.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Approval
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/approval-task-convergence/tasks.md#phase-2-one-inbox-staged-next-change
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Approval;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The mirror task is the record of a decision; the Approval's `status`,
 * `decidedBy` and `decidedAt` are a projection of it. This test scans lib/
 * for every place that writes a decided status or a decider/decision time
 * and fails when a write appears outside the known appliers, so no new path
 * can decide an Approval behind the task's back.
 *
 * @spec openspec/changes/approval-task-convergence/specs/approval-task-convergence/spec.md#requirement-the-mirror-task-is-the-record-of-the-decision
 */
final class ApprovalDecisionFieldWritersTest extends TestCase
{

	/**
	 * The methods allowed to write a decision, as `relative/path.php::method`.
	 *
	 * - recordApproval / applyDenial: the appliers TaskTerminalListener calls when the
	 *   mirror task completes (and approve()/deny() call only without a mirror).
	 * - recordAnswer / releaseDraft: a question is answered and a held draft released
	 *   on hermiq's own path (they never reach the task), after which their mirror is released.
	 * - writeDecisionAudit: the audit-trail entry of a decision, not the Approval.
	 * - ComputerRunGrant::recordFor: the run pre-authorisation, born decided from an
	 *   approval that was itself applied above.
	 */
	private const ALLOWED = [
		'Service/ApprovalService.php::recordApproval',
		'Service/ApprovalService.php::applyDenial',
		'Service/ApprovalService.php::recordAnswer',
		'Service/ApprovalService.php::releaseDraft',
		'Service/ApprovalService.php::writeDecisionAudit',
		'Service/ComputerUse/ComputerRunGrant.php::recordFor',
	];

	/**
	 * A line that writes a decision: an assignment to `['decidedBy']` or
	 * `['decidedAt']`, a decided status, or a non-null `'decidedAt' =>` literal.
	 */
	private const WRITE = '/\[\'decided(By|At)\'\]\s*=[^=]|\[\'status\'\]\s*=\s*\'(approved|denied)\'|\'decidedAt\'\s*=>\s*(?!null\b)\S/';

	/**
	 * Every decision write in lib/ sits in an allowed applier.
	 *
	 * @return void
	 */
	public function testOnlyTheAppliersWriteDecisionFields(): void
	{
		$writers = $this->decisionWriters(root: dirname(__DIR__, 4) . '/lib');

		$unexpected = array_diff(array_keys($writers), self::ALLOWED);
		$this->assertSame(
			[],
			array_values($unexpected),
			'A new path writes an Approval decision outside the appliers: ' . json_encode(array_intersect_key($writers, array_flip($unexpected)))
		);
	}//end testOnlyTheAppliersWriteDecisionFields()

	/**
	 * Every allowed applier still writes a decision, so the allow-list stays exact.
	 *
	 * @return void
	 */
	public function testEveryAllowedApplierStillWrites(): void
	{
		$writers = $this->decisionWriters(root: dirname(__DIR__, 4) . '/lib');

		$this->assertSame([], array_values(array_diff(self::ALLOWED, array_keys($writers))));
	}//end testEveryAllowedApplierStillWrites()

	/**
	 * The scanner sees a write in a method it has not been told about.
	 *
	 * @return void
	 */
	public function testTheScannerFlagsAWriteInAnotherMethod(): void
	{
		$dir = sys_get_temp_dir() . '/hermiq-writers-' . bin2hex(random_bytes(4));
		mkdir($dir . '/Service', 0777, true);
		file_put_contents(
			$dir . '/Service/Sneaky.php',
			"<?php\nclass Sneaky {\n\tpublic function decide(array \$data): array {\n\t\t\$data['status'] = 'approved';\n\t\t\$data['decidedBy'] = 'x';\n\t\treturn \$data;\n\t}\n\tpublic function read(array \$d): bool {\n\t\treturn \$d['decidedBy'] === 'x';\n\t}\n}\n"
		);

		$writers = $this->decisionWriters(root: $dir);
		unlink($dir . '/Service/Sneaky.php');
		rmdir($dir . '/Service');
		rmdir($dir);

		$this->assertSame(['Service/Sneaky.php::decide' => [4, 5]], $writers);
	}//end testTheScannerFlagsAWriteInAnotherMethod()

	/**
	 * Map `relative/path.php::method` to the line numbers that write a decision.
	 *
	 * @param string $root The directory to scan.
	 *
	 * @return array<string, list<int>>
	 */
	private function decisionWriters(string $root): array
	{
		$writers = [];
		$files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$relative = substr($file->getPathname(), strlen($root) + 1);
			$method   = '';
			foreach (file($file->getPathname()) as $index => $line) {
				if (preg_match('/function\s+(\w+)\s*\(/', $line, $match) === 1) {
					$method = $match[1];
				}

				$trimmed = ltrim($line);
				if (str_starts_with($trimmed, '*') === true || str_starts_with($trimmed, '//') === true) {
					continue;
				}

				if (preg_match(self::WRITE, $line) === 1) {
					$writers[$relative . '::' . $method][] = ($index + 1);
				}
			}
		}

		ksort($writers);
		return $writers;
	}//end decisionWriters()
}//end class
