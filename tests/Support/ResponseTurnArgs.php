<?php

/**
 * Builds and spreads the ResponseTurnRun of ResponseGenerationHandler::generateResponse() for tests.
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
use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\Constraint\IsEqual;

/**
 * ResponseGenerationHandler::generateResponse() takes one ResponseTurnRun. Tests written
 * against the earlier sixteen-argument call keep their shape through these helpers: `request()`
 * takes the old arguments, `spread()` hands a mock callback the old arguments, and
 * `matches()` checks the old positional `with()` constraints against a request.
 */
final class ResponseTurnArgs {

	/**
	 * The run the old arguments describe.
	 *
	 * @param string $userMessage The old userMessage argument.
	 * @param array $context The old context argument.
	 * @param array $messageHistory The old messageHistory argument.
	 * @param ObjectEntity|null $agent The old agent argument.
	 * @param array $selectedTools The old selectedTools argument.
	 * @param StreamYieldChannel|null $channel The old channel argument.
	 * @param array $cnAiContext The old cnAiContext argument.
	 * @param string $contextPreamble The old contextPreamble argument.
	 * @param RunTraceCollector|null $trace The old trace argument.
	 * @param bool $dryRun The old dryRun argument.
	 * @param string $conversationId The old conversationId argument.
	 * @param array $promptVariables The old promptVariables argument.
	 * @param array $attachments The old attachments argument.
	 * @param string $speaker The old speaker argument.
	 * @param string $projectKey The old projectKey argument.
	 * @param bool $answerCacheBypass The old answerCacheBypass argument.
	 *
	 * @return ResponseTurnRun
	 */
	public static function request(
		string $userMessage,
		array $context,
		array $messageHistory,
		?ObjectEntity $agent,
		array $selectedTools = [],
		?StreamYieldChannel $channel = null,
		array $cnAiContext = [],
		string $contextPreamble = '',
		?RunTraceCollector $trace = null,
		bool $dryRun = false,
		string $conversationId = '',
		array $promptVariables = [],
		array $attachments = [],
		string $speaker = '',
		string $projectKey = '',
		bool $answerCacheBypass = false,
	): ResponseTurnRun {
		$run = new ResponseTurnRun(userMessage: $userMessage, context: $context);
		$run->messageHistory = $messageHistory;
		$run->agent = $agent;
		$run->selectedTools = $selectedTools;
		$run->channel = $channel;
		$run->cnAiContext = $cnAiContext;
		$run->contextPreamble = $contextPreamble;
		$run->trace = $trace;
		$run->dryRun = $dryRun;
		$run->conversationId = $conversationId;
		$run->promptVariables = $promptVariables;
		$run->attachments = $attachments;
		$run->speaker = $speaker;
		$run->projectKey = $projectKey;
		$run->answerCacheBypass = $answerCacheBypass;

		return $run;
	}//end request()

	/**
	 * The run's inputs in the order of the old sixteen-argument call.
	 *
	 * @param ResponseTurnRun $request The run.
	 *
	 * @return list<mixed>
	 */
	public static function positional(ResponseTurnRun $request): array {
		return [
			$request->userMessage,
			$request->context,
			$request->messageHistory,
			$request->agent,
			$request->selectedTools,
			$request->channel,
			$request->cnAiContext,
			$request->contextPreamble,
			$request->trace,
			$request->dryRun,
			$request->conversationId,
			$request->promptVariables,
			$request->attachments,
			$request->speaker,
			$request->projectKey,
			$request->answerCacheBypass,
		];
	}//end positional()

	/**
	 * A mock callback for generateResponse() that receives the old positional arguments.
	 *
	 * @param callable $callback The callback written against the old call.
	 *
	 * @return Closure(ResponseTurnRun): mixed
	 */
	public static function spread(callable $callback): Closure {
		return static fn (ResponseTurnRun $request): mixed => $callback(...self::positional(request: $request));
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
				if (($request instanceof ResponseTurnRun) === false) {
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
