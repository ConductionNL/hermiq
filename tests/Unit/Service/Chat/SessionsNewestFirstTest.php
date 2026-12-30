<?php
/**
 * Unit tests for SessionsNewestFirst.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use DateTime;
use OCA\Hermiq\Service\Chat\SessionsNewestFirst;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * SessionsNewestFirst orders sessions by last update, newest first, as a list.
 */
class SessionsNewestFirstTest extends TestCase {
	/**
	 * Keys are dropped and the most recently updated session comes first; one never updated comes last.
	 *
	 * @return void
	 */
	public function testSortsNewestFirstAsAList(): void {
		$never = $this->session(uuid: 'never', updated: null);
		$old   = $this->session(uuid: 'old', updated: 100);
		$new   = $this->session(uuid: 'new', updated: 200);

		$sorted = (new SessionsNewestFirst())->sort(sessions: ['never' => $never, 'old' => $old, 'new' => $new]);

		$this->assertSame(expected: [$new, $old, $never], actual: $sorted);
	}//end testSortsNewestFirstAsAList()

	/**
	 * A session with a uuid and, when given, an update time.
	 *
	 * @param string   $uuid    The uuid.
	 * @param int|null $updated The update time as a Unix timestamp, or null for none.
	 *
	 * @return ObjectEntity
	 */
	private function session(string $uuid, ?int $updated): ObjectEntity {
		$session = new ObjectEntity();
		$session->setUuid($uuid);
		if ($updated !== null) {
			$session->setUpdated((new DateTime())->setTimestamp($updated));
		}

		return $session;
	}//end session()
}//end class
