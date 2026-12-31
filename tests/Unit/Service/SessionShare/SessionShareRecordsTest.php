<?php

/**
 * Session share records read a session under OpenRegister's own rules or without
 * RBAC, list sessions by share key and store a session's shares with their keys.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\SessionShare;

use OCA\Hermiq\Service\SessionShare\SessionShareRecords;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\SessionShare\SessionShareRecords::class)]
final class SessionShareRecordsTest extends TestCase {

	public function testAReadableSessionIsFoundUnderOpenRegistersOwnRules(): void {
		$session = new ObjectEntity();
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::once())->method('find')
			->with(
				self::identicalTo('s-1'),
				self::callback(static fn (ObjectFindOptions $options): bool => $options->register === 'hermiq' && $options->schema === 'agentsession')
			)
			->willReturn($session);

		self::assertSame($session, (new SessionShareRecords($objects))->readable('s-1'));
	}

	public function testAnUnknownOrUnreadableSessionIsNull(): void {
		$objects = $this->createStub(ObjectService::class);
		$objects->method('find')->willThrowException(new DoesNotExistException('nope'));

		self::assertNull((new SessionShareRecords($objects))->readable('s-1'));
	}

	public function testAnySessionIsReadWithoutRbacAndAFailureIsNull(): void {
		$session = new ObjectEntity();
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::once())->method('find')
			->with(self::identicalTo('s-1'), self::anything(), false)
			->willReturn($session);

		self::assertSame($session, (new SessionShareRecords($objects))->any('s-1'));

		$broken = $this->createStub(ObjectService::class);
		$broken->method('find')->willThrowException(new RuntimeException('down'));

		self::assertNull((new SessionShareRecords($broken))->any('s-1'));
	}

	public function testSessionsWithAShareKeyAreListedNewestFirstWithoutRbac(): void {
		$found = [new ObjectEntity()];
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::once())->method('setRegister')->with('hermiq')->willReturnSelf();
		$objects->expects(self::once())->method('setSchema')->with('agentsession')->willReturnSelf();
		$objects->expects(self::once())->method('findAll')
			->with(
				[
					'filters' => ['shareKeys' => 'user:ada'],
					'sort' => ['_updated' => 'DESC'],
					'limit' => 200,
				],
				false
			)
			->willReturn($found);

		self::assertSame($found, (new SessionShareRecords($objects))->withShareKey('user:ada'));
	}

	public function testSharesAreSavedWithTheirKeysAndWithoutTheLoadedIdentity(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::once())->method('saveObject')
			->with(
				[
					'title' => 'Plan',
					'sharedWith' => [['type' => 'user', 'id' => 'ada'], ['type' => 'group', 'id' => 'ops']],
					'shareKeys' => ['user:ada', 'group:ops'],
				],
				self::callback(static fn (ObjectSaveOptions $options): bool => $options->uuid === 's-1'
					&& $options->target->register === 'hermiq'
					&& $options->target->schema === 'agentsession')
			)
			->willReturn(new ObjectEntity());

		(new SessionShareRecords($objects))->saveShares(
			's-1',
			['title' => 'Plan', '@self' => ['id' => 'x'], 'id' => 9, 'sharedWith' => [['type' => 'user', 'id' => 'old']]],
			[2 => ['type' => 'user', 'id' => 'ada'], 5 => ['type' => 'group', 'id' => 'ops']]
		);
	}
}
