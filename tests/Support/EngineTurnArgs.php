<?php

/**
 * Builds and spreads the EngineTurnRequest of Engine::processMessage() for tests.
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
use OCA\Hermiq\Service\Engine\EngineTurnRequest;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\Constraint\IsEqual;

/**
 * Engine::processMessage() takes one EngineTurnRequest. Tests written against the
 * earlier sixteen-argument call keep their shape through these helpers: `request()`
 * takes the old arguments, `spread()` hands a mock callback the old arguments, and
 * `matches()` checks the old positional `with()` constraints against a request.
 */
final class EngineTurnArgs {

	/**
	 * The request the old named arguments describe.
	 *
	 * @param string                  $conversationId    Conversation UUID.
	 * @param string                  $userId            User id.
	 * @param string                  $userMessage       The message.
	 * @param array                   $selectedViews     View filters.
	 * @param array                   $selectedTools     Tool ids.
	 * @param array                   $ragSettings       RAG overrides.
	 * @param array                   $context           CnAiContext snapshot.
	 * @param StreamYieldChannel|null $channel           Stream channel.
	 * @param RunTraceCollector|null  $trace             Run trace.
	 * @param bool                    $dryRun            Dry run.
	 * @param array|null              $skillSetOverride  Skill-set override.
	 * @param string|null             $authorId          Author uid.
	 * @param string|null             $authorDisplayName Author display name.
	 * @param array                   $attachments       Attachments.
	 * @param string|null             $turnChannel       Turn channel.
	 * @param bool                    $answerCacheBypass Answer-cache bypass.
	 *
	 * @return EngineTurnRequest
	 */
	public static function request(
		string $conversationId,
		string $userId,
		string $userMessage,
		array $selectedViews = [],
		array $selectedTools = [],
		array $ragSettings = [],
		array $context = [],
		?StreamYieldChannel $channel = null,
		?RunTraceCollector $trace = null,
		bool $dryRun = false,
		?array $skillSetOverride = null,
		?string $authorId = null,
		?string $authorDisplayName = null,
		array $attachments = [],
		?string $turnChannel = null,
		bool $answerCacheBypass = false,
	): EngineTurnRequest {
		$request = new EngineTurnRequest(conversationId: $conversationId, userId: $userId, userMessage: $userMessage);
		$request->selectedViews = $selectedViews;
		$request->selectedTools = $selectedTools;
		$request->ragSettings = $ragSettings;
		$request->context = $context;
		$request->channel = $channel;
		$request->trace = $trace;
		$request->dryRun = $dryRun;
		$request->skillSetOverride = $skillSetOverride;
		$request->authorId = $authorId;
		$request->authorDisplayName = $authorDisplayName;
		$request->attachments = $attachments;
		$request->turnChannel = $turnChannel;
		$request->answerCacheBypass = $answerCacheBypass;

		return $request;
	}//end request()

	/**
	 * The request's inputs in the order of the old sixteen-argument call.
	 *
	 * @param EngineTurnRequest $request The request.
	 *
	 * @return list<mixed>
	 */
	public static function positional(EngineTurnRequest $request): array {
		return [
			$request->conversationId,
			$request->userId,
			$request->userMessage,
			$request->selectedViews,
			$request->selectedTools,
			$request->ragSettings,
			$request->context,
			$request->channel,
			$request->trace,
			$request->dryRun,
			$request->skillSetOverride,
			$request->authorId,
			$request->authorDisplayName,
			$request->attachments,
			$request->turnChannel,
			$request->answerCacheBypass,
		];
	}//end positional()

	/**
	 * A mock callback for processMessage() that receives the old positional arguments.
	 *
	 * @param callable $callback The callback written against the old call.
	 *
	 * @return Closure(EngineTurnRequest): mixed
	 */
	public static function spread(callable $callback): Closure {
		return static fn (EngineTurnRequest $request): mixed => $callback(...self::positional(request: $request));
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
				if (($request instanceof EngineTurnRequest) === false) {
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
