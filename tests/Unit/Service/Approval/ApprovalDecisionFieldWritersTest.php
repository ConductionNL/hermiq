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
 * @spec openspec/changes/archive/2026-11-29-approval-task-convergence/tasks.md#phase-2-one-inbox-staged-next-change
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Approval;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The mirror task is the record of a decision; the Approval's `status`,
 * `decidedBy` and `decidedAt` are a projection of it. This test scans the
 * code that touches the approval schema (every file declaring
 * `APPROVAL_SCHEMA = 'approval'`, plus the run grant ApprovalService
 * persists) for every write of a decided status or a decider/decision time,
 * and fails when one appears outside the known appliers, so no new path can
 * decide an Approval behind the task's back. Other schemas with their own
 * decision fields (skill drafts, tool-access requests) are not Approvals.
 *
 * @spec openspec/specs/approval-task-convergence/spec.md#requirement-the-mirror-task-is-the-record-of-the-decision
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
	 * - ComputerRunGrant::grantRecord: the run pre-authorisation that recordFor builds,
	 *   born decided from an approval that was itself applied above.
	 */
	private const ALLOWED = [
		'Service/ApprovalService.php::recordApproval',
		'Service/ApprovalService.php::applyDenial',
		'Service/ApprovalService.php::recordAnswer',
		'Service/ApprovalService.php::releaseDraft',
		'Service/ComputerUse/ComputerRunGrant.php::grantRecord',
	];

	/**
	 * The files that read or write the approval schema. A new one must be added
	 * here on purpose, so the scan below always covers it.
	 */
	private const APPROVAL_FILES = [
		'Command/RollbackApprovalTaskMirror.php',
		'Repair/MirrorPendingApprovalsToTasks.php',
		'Repair/SeedSkillDraftExample.php',
		'Service/AiOversightService.php',
		'Service/Approval/ApprovalInbox.php',
		'Service/ApprovalService.php',
		'Service/OrganisationOpsService.php',
		'Service/Talk/TalkApprovalBinding.php',
	];

	/**
	 * Built here and persisted as an Approval by ApprovalService.
	 */
	private const EXTRA_FILES = ['Service/ComputerUse/ComputerRunGrant.php'];

	/**
	 * A line that writes a decision: an assignment to `['decidedBy']` or
	 * `['decidedAt']`, a decided status, or a `'decidedBy' => $variable` literal.
	 */
	private const WRITE = '/\[\'decided(By|At)\'\]\s*=[^=]|\[\'status\'\]\s*=\s*\'(approved|denied)\'|\'decidedBy\'\s*=>\s*\$/';

	/**
	 * Every decision write in lib/ sits in an allowed applier.
	 *
	 * @return void
	 */
	public function testOnlyTheAppliersWriteDecisionFields(): void
	{
		$writers = $this->decisionWriters(root: self::lib(), files: array_merge(self::APPROVAL_FILES, self::EXTRA_FILES));

		$unexpected = array_diff(array_keys($writers), self::ALLOWED);
		$this->assertSame(
			expected: [],
			actual: array_values($unexpected),
			message: 'A new path writes an Approval decision outside the appliers: ' . json_encode(array_intersect_key($writers, array_flip($unexpected)))
		);
	}//end testOnlyTheAppliersWriteDecisionFields()

	/**
	 * Every allowed applier still writes a decision, so the allow-list stays exact.
	 *
	 * @return void
	 */
	public function testEveryAllowedApplierStillWrites(): void
	{
		$writers = $this->decisionWriters(root: self::lib(), files: array_merge(self::APPROVAL_FILES, self::EXTRA_FILES));

		$this->assertSame(expected: [], actual: array_values(array_diff(self::ALLOWED, array_keys($writers))));
	}//end testEveryAllowedApplierStillWrites()

	/**
	 * Every file that names the approval schema is in the scanned set.
	 *
	 * @return void
	 */
	public function testEveryApprovalSchemaFileIsScanned(): void
	{
		$found = [];
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::lib(), RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() === 'php'
				&& preg_match("/APPROVAL_SCHEMA\\s*=\\s*'approval'/", (string)file_get_contents($file->getPathname())) === 1
			) {
				$found[] = substr($file->getPathname(), strlen(self::lib()) + 1);
			}
		}

		sort($found);
		$this->assertSame(expected: self::APPROVAL_FILES, actual: $found);
	}//end testEveryApprovalSchemaFileIsScanned()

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
			"<?php\nclass Sneaky {\n"
			. "\tpublic function decide(array \$data): array {\n\t\t\$data['status'] = 'approved';\n\t\t\$data['decidedBy'] = 'x';\n\t\treturn \$data;\n\t}\n"
			. "\tpublic function read(array \$d): bool {\n\t\treturn \$d['decidedBy'] === 'x';\n\t}\n}\n"
		);

		$writers = $this->decisionWriters(root: $dir, files: ['Service/Sneaky.php']);
		unlink($dir . '/Service/Sneaky.php');
		rmdir($dir . '/Service');
		rmdir($dir);

		$this->assertSame(expected: ['Service/Sneaky.php::decide' => [4, 5]], actual: $writers);
	}//end testTheScannerFlagsAWriteInAnotherMethod()

	/**
	 * The app's lib/ directory.
	 *
	 * @return string
	 */
	private static function lib(): string
	{
		return dirname(__DIR__, 4) . '/lib';
	}//end lib()

	/**
	 * Map `relative/path.php::method` to the line numbers that write a decision.
	 *
	 * @param string       $root  The directory the files are relative to.
	 * @param list<string> $files The files to scan.
	 *
	 * @return array<string, list<int>>
	 */
	private function decisionWriters(string $root, array $files): array
	{
		$writers = [];
		foreach ($files as $relative) {
			$method = '';
			foreach (file($root . '/' . $relative) as $index => $line) {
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
