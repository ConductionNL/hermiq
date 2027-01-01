<?php

/**
 * Unit tests for RunTokenRequest.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec exclude Value object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use Error;
use OCA\Hermiq\Service\Llm\RunTokenRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RunTokenRequest::class)]
class RunTokenRequestTest extends TestCase {

	/**
	 * The run and agent are required and kept; the rest starts empty.
	 *
	 * @return void
	 */
	public function testOnlyTheRunAndAgentAreRequired(): void {
		$request = new RunTokenRequest(runId: 'run-1', agentId: 'agent-1');

		self::assertSame(expected: 'run-1', actual: $request->runId);
		self::assertSame(expected: 'agent-1', actual: $request->agentId);
		self::assertSame(expected: '', actual: $request->userId);
		self::assertSame(expected: '', actual: $request->conversationId);
		self::assertSame(expected: '', actual: $request->projectKey);
		self::assertNull(actual: $request->ttlSeconds);
		self::assertSame(expected: [], actual: $request->egressHosts);
	}//end testOnlyTheRunAndAgentAreRequired()

	/**
	 * The optional fields can be filled in after construction.
	 *
	 * @return void
	 */
	public function testTheOptionalFieldsAreWritable(): void {
		$request = new RunTokenRequest(runId: 'run-2', agentId: 'agent-2');
		$request->userId = 'alice';
		$request->ttlSeconds = 600;
		$request->egressHosts = ['api.example.com'];

		self::assertSame(expected: 'alice', actual: $request->userId);
		self::assertSame(expected: 600, actual: $request->ttlSeconds);
		self::assertSame(expected: ['api.example.com'], actual: $request->egressHosts);
	}//end testTheOptionalFieldsAreWritable()

	/**
	 * The run and agent cannot be changed once set.
	 *
	 * @return void
	 */
	public function testTheRunIsReadOnly(): void {
		$request = new RunTokenRequest(runId: 'run-3', agentId: 'agent-3');

		$this->expectException(exception: Error::class);
		$request->runId = 'other';
	}//end testTheRunIsReadOnly()
}//end class
