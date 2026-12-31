<?php

/**
 * Builds and spreads the AnthropicChatRun of ProviderFactory::callAnthropicChat() for tests.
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
use OCA\Hermiq\Service\Llm\AnthropicChatRun;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\Constraint\IsEqual;

/**
 * ProviderFactory::callAnthropicChat() takes one AnthropicChatRun. Tests written against
 * the earlier fourteen-argument call keep their shape through these helpers: `request()`
 * takes the old arguments, `spread()` hands a mock callback the old arguments, and
 * `matches()` checks the old positional `with()` constraints against a request.
 */
final class AnthropicChatArgs {

	/**
	 * The run the old arguments describe.
	 *
	 * @param string $credentialId The old credentialId argument.
	 * @param string $model The old model argument.
	 * @param string $baseUrl The old baseUrl argument.
	 * @param array $messageHistory The old messageHistory argument.
	 * @param string $authMode The old authMode argument.
	 * @param int|null $maxTokens The old maxTokens argument.
	 * @param array $functions The old functions argument.
	 * @param callable|null $toolExecutor The old toolExecutor argument.
	 * @param string $executionMode The old executionMode argument.
	 * @param string|null $agentId The old agentId argument.
	 * @param string $conversationId The old conversationId argument.
	 * @param int|null $maxToolCalls The old maxToolCalls argument.
	 * @param string $projectKey The old projectKey argument.
	 * @param bool $showReasoning The old showReasoning argument.
	 *
	 * @return AnthropicChatRun
	 */
	public static function request(
		string $credentialId,
		string $model,
		string $baseUrl,
		array $messageHistory,
		string $authMode = 'api_key',
		?int $maxTokens = null,
		array $functions = [],
		?callable $toolExecutor = null,
		string $executionMode = 'http',
		?string $agentId = null,
		string $conversationId = '',
		?int $maxToolCalls = null,
		string $projectKey = '',
		bool $showReasoning = false,
	): AnthropicChatRun {
		$run = new AnthropicChatRun(credentialId: $credentialId, model: $model);
		$run->baseUrl = $baseUrl;
		$run->messageHistory = $messageHistory;
		$run->authMode = $authMode;
		$run->maxTokens = $maxTokens;
		$run->functions = $functions;
		$run->toolExecutor = $toolExecutor;
		$run->executionMode = $executionMode;
		$run->agentId = $agentId;
		$run->conversationId = $conversationId;
		$run->maxToolCalls = $maxToolCalls;
		$run->projectKey = $projectKey;
		$run->showReasoning = $showReasoning;

		return $run;
	}//end request()

	/**
	 * The run's inputs in the order of the old fourteen-argument call.
	 *
	 * @param AnthropicChatRun $request The run.
	 *
	 * @return list<mixed>
	 */
	public static function positional(AnthropicChatRun $request): array {
		return [
			$request->credentialId,
			$request->model,
			$request->baseUrl,
			$request->messageHistory,
			$request->authMode,
			$request->maxTokens,
			$request->functions,
			$request->toolExecutor,
			$request->executionMode,
			$request->agentId,
			$request->conversationId,
			$request->maxToolCalls,
			$request->projectKey,
			$request->showReasoning,
		];
	}//end positional()

	/**
	 * A mock callback for callAnthropicChat() that receives the old positional arguments.
	 *
	 * @param callable $callback The callback written against the old call.
	 *
	 * @return Closure(AnthropicChatRun): mixed
	 */
	public static function spread(callable $callback): Closure {
		return static fn (AnthropicChatRun $request): mixed => $callback(...self::positional(request: $request));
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
				if (($request instanceof AnthropicChatRun) === false) {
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
