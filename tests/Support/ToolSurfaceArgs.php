<?php

/**
 * Builds and spreads the ToolSurfaceRun of ToolLoop::buildFunctionInfos() for tests.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Support;

use Closure;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\Hermiq\Service\Engine\ToolSurfaceRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\Constraint\IsEqual;

/**
 * ToolLoop::buildFunctionInfos() takes one ToolSurfaceRun. Tests written against
 * the earlier nine-argument call keep their shape through these helpers: `request()`
 * takes the old arguments, `spread()` hands a mock callback the old arguments, and
 * `matches()` checks the old positional `with()` constraints against a request.
 */
final class ToolSurfaceArgs {

	/**
	 * The run the old named arguments describe.
	 *
	 * @param array                   $functions      Function descriptors.
	 * @param StreamYieldChannel|null $channel        Stream channel.
	 * @param RunTraceCollector|null  $trace          Run trace.
	 * @param ObjectEntity|null       $agent          The agent.
	 * @param string|null             $organisation   Organisation.
	 * @param bool                    $dryRun         Dry run.
	 * @param string                  $conversationId Conversation.
	 * @param string                  $runId          Run id.
	 * @param string|null             $projectKey     Project key.
	 *
	 * @return ToolSurfaceRun
	 */
	public static function request(
		array $functions,
		?StreamYieldChannel $channel = null,
		?RunTraceCollector $trace = null,
		?ObjectEntity $agent = null,
		?string $organisation = null,
		bool $dryRun = false,
		string $conversationId = '',
		string $runId = '',
		?string $projectKey = null,
	): ToolSurfaceRun {
		$run = new ToolSurfaceRun();
		$run->functions = $functions;
		$run->channel = $channel;
		$run->trace = $trace;
		$run->agent = $agent;
		$run->organisation = $organisation;
		$run->dryRun = $dryRun;
		$run->conversationId = $conversationId;
		$run->runId = $runId;
		$run->projectKey = $projectKey;

		return $run;
	}//end request()

	/**
	 * The run's inputs in the order of the old nine-argument call.
	 *
	 * @param ToolSurfaceRun $request The run.
	 *
	 * @return list<mixed>
	 */
	public static function positional(ToolSurfaceRun $request): array {
		return [
			$request->functions,
			$request->channel,
			$request->trace,
			$request->agent,
			$request->organisation,
			$request->dryRun,
			$request->conversationId,
			$request->runId,
			$request->projectKey,
		];
	}//end positional()

	/**
	 * A mock callback for buildFunctionInfos() that receives the old positional arguments.
	 *
	 * @param callable $callback The callback written against the old call.
	 *
	 * @return Closure(ToolSurfaceRun): mixed
	 */
	public static function spread(callable $callback): Closure {
		return static fn (ToolSurfaceRun $request): mixed => $callback(...self::positional(request: $request));
	}//end spread()

	/**
	 * One `with()` constraint that checks the old positional constraints against the request.
	 *
	 * @param mixed ...$expected Constraints or values, in the order of the old call.
	 *
	 * @return Callback
	 */
	public static function matches(mixed ...$expected): Callback {
		return new Callback(
			static function (mixed $request) use ($expected): bool {
				if (($request instanceof ToolSurfaceRun) === false) {
					return false;
				}

				$actual = self::positional(request: $request);
				foreach (array_values($expected) as $index => $constraint) {
					if (($constraint instanceof Constraint) === false) {
						$constraint = new IsEqual($constraint);
					}

					$constraint->evaluate($actual[$index]);
				}

				return true;
			}
		);
	}//end matches()
}//end class
