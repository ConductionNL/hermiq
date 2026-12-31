<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\GitHubCall;
use PHPUnit\Framework\TestCase;

/**
 * A GitHub call is an immutable description: adding a body or quietness returns a copy.
 *
 * @covers \OCA\Hermiq\Service\GitHubCall
 */
final class GitHubCallTest extends TestCase {
	public function testANewCallHasNoBodyAndLogsItsFailure(): void {
		$call = new GitHubCall('GET', '/repos/acme/skills');

		$this->assertSame('GET', $call->method);
		$this->assertSame('/repos/acme/skills', $call->path);
		$this->assertNull($call->encodedBody());
		$this->assertFalse($call->isQuiet());
	}

	public function testABodyIsEncodedAsJson(): void {
		$call = (new GitHubCall('POST', '/repos/acme/skills/issues'))->withBody(['title' => 'Hello', 'labels' => ['a', 'b']]);

		$this->assertSame('{"title":"Hello","labels":["a","b"]}', $call->encodedBody());
	}

	public function testWithBodyLeavesTheOriginalCallUntouched(): void {
		$original = new GitHubCall('POST', '/x');
		$copy = $original->withBody(['k' => 'v']);

		$this->assertNotSame($original, $copy);
		$this->assertNull($original->encodedBody());
		$this->assertSame('{"k":"v"}', $copy->encodedBody());
	}

	public function testQuietlyMarksACopyAndKeepsTheBody(): void {
		$original = (new GitHubCall('PUT', '/x'))->withBody(['k' => 'v']);
		$quiet = $original->quietly();

		$this->assertNotSame($original, $quiet);
		$this->assertFalse($original->isQuiet());
		$this->assertTrue($quiet->isQuiet());
		$this->assertSame('{"k":"v"}', $quiet->encodedBody());
		$this->assertSame('PUT', $quiet->method);
	}
}
