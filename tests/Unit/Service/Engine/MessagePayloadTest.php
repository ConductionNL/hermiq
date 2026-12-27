<?php

/**
 * Unit tests for the stored Message payload's optional parts.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\MessagePayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Empty parts are left out, records are kept whenever given, attachments re-indexed.
 *
 *
 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
 */
#[CoversClass(\OCA\Hermiq\Service\Engine\MessagePayload::class)]
final class MessagePayloadTest extends TestCase {

	private const MESSAGE = ['sessionId' => 's-1', 'role' => 'assistant', 'content' => 'Hello'];

	private MessagePayload $payload;

	protected function setUp(): void {
		$this->payload = new MessagePayload();
	}

	public function testOnlyTheMessageIsStoredWhenNoPartCarriesAnything(): void {
		$built = $this->payload->build(
			self::MESSAGE,
			$this->payload->defaultExtras(['sources' => [], 'context' => [], 'translation' => []])
		);

		$this->assertSame(self::MESSAGE, $built);
	}

	public function testEveryGivenPartIsStored(): void {
		$built = $this->payload->build(
			self::MESSAGE,
			$this->payload->defaultExtras([
				'sources' => [['title' => 'Doc']],
				'context' => ['page' => 'agents'],
				'attachments' => [3 => ['name' => 'a.pdf']],
				'provenance' => ['model' => 'm-1'],
				'retrievalScope' => ['layers' => ['user']],
				'translation' => ['from' => 'nl', 'to' => 'en'],
			])
		);

		$this->assertSame([['title' => 'Doc']], $built['sources']);
		$this->assertSame(['page' => 'agents'], $built['context']);
		$this->assertSame([['name' => 'a.pdf']], $built['attachments']);
		$this->assertSame(['model' => 'm-1'], $built['provenance']);
		$this->assertSame(['layers' => ['user']], $built['retrievalScope']);
		$this->assertSame(['from' => 'nl', 'to' => 'en'], $built['translation']);
	}
}
