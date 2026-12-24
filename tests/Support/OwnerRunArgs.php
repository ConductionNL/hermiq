<?php

/**
 * Builds and spreads the OwnerRunRequest of ScheduleService::runAgentAsOwner() for tests.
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
use OCA\Hermiq\Service\Schedule\OwnerRunRequest;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\Constraint\IsEqual;

/**
 * ScheduleService::runAgentAsOwner() takes one OwnerRunRequest. Tests written against
 * the earlier ten-argument call keep their shape through these helpers: `request()`
 * takes the old arguments, `spread()` hands a mock callback the old arguments, and
 * `matches()` checks the old positional `with()` constraints against a request.
 */
final class OwnerRunArgs {

	/**
	 * The request the old named arguments describe.
	 *
	 * @param string            $owner               Owner uid.
	 * @param string            $agentId             Agent id.
	 * @param string            $prompt              Prompt.
	 * @param string            $organisation        Organisation.
	 * @param bool              $dryRun              Dry run.
	 * @param bool              $forceOwner          Forced owner.
	 * @param ObjectEntity|null $anchor              Delegation anchor.
	 * @param array|null        $skillSetOverride    Skill-set override.
	 * @param array             $startValues         Start values.
	 * @param string|null       $continueSessionUuid Standing goal session.
	 *
	 * @return OwnerRunRequest
	 */
	public static function request(
		string $owner,
		string $agentId,
		string $prompt,
		string $organisation = '',
		bool $dryRun = false,
		bool $forceOwner = false,
		?ObjectEntity $anchor = null,
		?array $skillSetOverride = null,
		array $startValues = [],
		?string $continueSessionUuid = null,
	): OwnerRunRequest {
		$request = new OwnerRunRequest(owner: $owner, agentId: $agentId, prompt: $prompt);
		$request->organisation = $organisation;
		$request->dryRun = $dryRun;
		$request->forceOwner = $forceOwner;
		$request->anchor = $anchor;
		$request->skillSetOverride = $skillSetOverride;
		$request->startValues = $startValues;
		$request->continueSessionUuid = $continueSessionUuid;

		return $request;
	}//end request()

	/**
	 * The request's inputs in the order of the old ten-argument call.
	 *
	 * @param OwnerRunRequest $request The request.
	 *
	 * @return list<mixed>
	 */
	public static function positional(OwnerRunRequest $request): array {
		return [
			$request->owner,
			$request->agentId,
			$request->prompt,
			$request->organisation,
			$request->dryRun,
			$request->forceOwner,
			$request->anchor,
			$request->skillSetOverride,
			$request->startValues,
			$request->continueSessionUuid,
		];
	}//end positional()

	/**
	 * A mock callback for runAgentAsOwner() that receives the old positional arguments.
	 *
	 * @param callable $callback The callback written against the old call.
	 *
	 * @return Closure(OwnerRunRequest): mixed
	 */
	public static function spread(callable $callback): Closure {
		return static fn (OwnerRunRequest $request): mixed => $callback(...self::positional(request: $request));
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
				if (($request instanceof OwnerRunRequest) === false) {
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
