<?php

/**
 * Hermiq CliPoolInvalidator.
 *
 * Tells the runner ExApp to reap every pooled CLI process of an agent whose grants
 * changed, at once rather than at idle reap (persistent-llm-process design D2).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reaps an agent's pooled CLI processes in the runner when its grants change.
 *
 * A pooled process holds the tool set it started with (the CLI never re-reads its
 * MCP config), so a revoked tool would otherwise stay callable for as long as the
 * process lives. Best-effort and never throwing: without AppAPI or the runner there
 * is no pool to reap, and an agent save must never fail because the runner is down.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */
final class CliPoolInvalidator {

	/**
	 * The runner ExApp id.
	 *
	 * @var string
	 */
	private const RUNNER_EXAPP_ID = 'hermiq-llm-runner';

	/**
	 * The runner's invalidation route.
	 *
	 * @var string
	 */
	private const INVALIDATE_ROUTE = '/pool/invalidate';

	/**
	 * AppAPI's public seam, named by class-string so hermiq boots without AppAPI.
	 *
	 * @var string
	 */
	private const APP_API_PUBLIC_FUNCTIONS = 'OCA\\AppAPI\\PublicFunctions';

	/**
	 * How long the invalidation call may take, in seconds.
	 *
	 * @var int
	 */
	private const TIMEOUT_SECONDS = 5;

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager Sees whether AppAPI is installed.
	 * @param ContainerInterface $container  Resolves AppAPI's public functions.
	 * @param LoggerInterface    $logger     Logger.
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The hashed tag the runner groups an agent's pooled processes under.
	 *
	 * Hashed, like the pool key, so no identifier reaches the runner's logs. Sent
	 * with every pooled turn and warm-up, and here to reap them.
	 *
	 * @param string $agentId The agent UUID.
	 *
	 * @return string The tag, or '' without an agent.
	 *
	 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
	 */
	public static function agentTag(string $agentId): string {
		if ($agentId === '') {
			return '';
		}

		return hash('sha256', 'agent|' . $agentId);
	}//end agentTag()

	/**
	 * Ask the runner to reap every pooled process of an agent now.
	 *
	 * @param string $agentId The agent whose grants changed.
	 *
	 * @return bool True when the runner was asked.
	 *
	 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
	 */
	public function invalidateAgent(string $agentId): bool {
		$tag = self::agentTag(agentId: $agentId);
		if ($tag === '' || $this->appApiAvailable() === false) {
			return false;
		}

		try {
			return $this->askRunner(tag: $tag);
		} catch (Throwable $e) {
			$this->logger->warning(
				'[CliPoolInvalidator] the runner could not be asked to reap an agent\'s pooled processes',
				['reason' => $e->getMessage()]
			);
			return false;
		}
	}//end invalidateAgent()

	/**
	 * Post the reap request to the runner ExApp, when it is installed.
	 *
	 * @param string $tag The agent's pool tag.
	 *
	 * @return bool True when the runner was asked.
	 */
	private function askRunner(string $tag): bool {
		$appApi = $this->container->get(self::APP_API_PUBLIC_FUNCTIONS);
		if ($appApi->getExApp(self::RUNNER_EXAPP_ID) === null) {
			return false;
		}

		$result = $appApi->exAppRequest(
			self::RUNNER_EXAPP_ID,
			self::INVALIDATE_ROUTE,
			null,
			'POST',
			['poolAgent' => $tag],
			['timeout' => self::TIMEOUT_SECONDS]
		);
		if (is_array($result) === true) {
			$this->logger->warning(
				'[CliPoolInvalidator] the runner could not be asked to reap an agent\'s pooled processes',
				['reason' => (string)($result['error'] ?? 'unknown')]
			);
			return false;
		}

		return true;
	}//end askRunner()

	/**
	 * Whether AppAPI is installed and its public functions can be resolved.
	 *
	 * @return bool True when the runner can be reached at all.
	 */
	private function appApiAvailable(): bool {
		return $this->appManager->isEnabledForAnyone('app_api') === true
			&& class_exists(self::APP_API_PUBLIC_FUNCTIONS) === true;
	}//end appApiAvailable()
}//end class
