<?php

/**
 * Hermiq KeyVaultUsage.
 *
 * The "Used by" column of the General tab's Key vault card (board HmAdmin,
 * admin-settings-tabs 1.9): for each broker credential, the instance providers
 * whose configuration names it and the number of agents that pin it. Only uuids
 * and counts leave this class; the secrets stay in OpenRegister's vault, and the
 * credential names and providers are read by the card from OpenRegister itself.
 *
 * @category  Service
 * @package   OCA\Hermiq\Service\Credential
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/hermiq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Credential;

use OCA\Hermiq\Kernel\Contracts\LlmSettingsHandlerInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Counts where Hermiq uses each broker credential.
 *
 * @spec openspec/specs/admin-settings-page/spec.md#requirement-general-draws-the-key-vault-req-ast-002
 */
class KeyVaultUsage {

	/**
	 * The instance provider blocks that can name a broker credential, by provider.
	 *
	 * @var array<string, string>
	 */
	public const PROVIDER_BLOCKS = [
		'openai' => 'openaiConfig',
		'anthropic' => 'anthropicConfig',
		'fireworks' => 'fireworksConfig',
		'openaiCompatible' => 'openaiCompatibleConfig',
	];

	/**
	 * The most agents read for the count; an instance with more shows a lower bound.
	 *
	 * @var int
	 */
	private const AGENT_LIMIT = 1000;

	/**
	 * Constructor.
	 *
	 * @param LlmSettingsHandlerInterface $settings      Reads `hermiq.llm`.
	 * @param ObjectService               $objectService Reads the agents.
	 * @param LoggerInterface             $logger        PSR-3 logger.
	 */
	public function __construct(
		private readonly LlmSettingsHandlerInterface $settings,
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Which broker credentials Hermiq uses, and where.
	 *
	 * An agent read that fails leaves the agent counts at zero rather than failing
	 * the card; the instance half still answers.
	 *
	 * @return array{usage: array<string, array{instance: list<string>, agents: int}>} The usage per credential uuid.
	 *
	 * @spec openspec/specs/admin-settings-page/spec.md#requirement-general-draws-the-key-vault-req-ast-002
	 */
	public function describe(): array {
		return ['usage' => self::tally(llm: $this->settings->getLLMSettingsOnly(), agents: $this->agentData())];
	}//end describe()

	/**
	 * Count, per credential uuid, the instance providers naming it and the agents pinning it.
	 *
	 * @param array<string, mixed>       $llm    The `hermiq.llm` configuration.
	 * @param iterable<array<mixed>>     $agents The agents' data (each may carry `credentialIds`).
	 *
	 * @return array<string, array{instance: list<string>, agents: int}> The usage per credential uuid.
	 *
	 * @spec openspec/specs/admin-settings-page/spec.md#requirement-general-draws-the-key-vault-req-ast-002
	 */
	public static function tally(array $llm, iterable $agents): array {
		$usage = [];
		foreach (self::PROVIDER_BLOCKS as $provider => $block) {
			$uuid = self::uuid(value: ($llm[$block]['credentialId'] ?? null));
			if ($uuid === null) {
				continue;
			}

			$usage[$uuid] ??= ['instance' => [], 'agents' => 0];
			$usage[$uuid]['instance'][] = $provider;
		}

		foreach ($agents as $agent) {
			foreach (self::pinnedBy(agent: $agent) as $uuid) {
				$usage[$uuid] ??= ['instance' => [], 'agents' => 0];
				$usage[$uuid]['agents']++;
			}
		}

		return $usage;
	}//end tally()

	/**
	 * The credential uuids one agent pins, each once however many providers it pins it for.
	 *
	 * @param mixed $agent A stored agent.
	 *
	 * @return array<int|string, string>
	 */
	private static function pinnedBy(mixed $agent): array {
		$pins = ($agent['credentialIds'] ?? null);
		if (is_array($pins) === false) {
			return [];
		}

		return array_unique(array_filter(array_map(static fn (mixed $pin): string|null => self::uuid(value: $pin), array_values($pins))));
	}//end pinnedBy()

	/**
	 * A credential reference as a trimmed uuid, or null when it names none.
	 *
	 * @param mixed $value The stored reference.
	 *
	 * @return string|null The uuid.
	 *
	 * @spec exclude private normaliser with no behaviour of its own
	 */
	private static function uuid(mixed $value): ?string {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		return trim($value);
	}//end uuid()

	/**
	 * Every agent's data, read across organisations (the card is admin-only).
	 *
	 * @return list<array<mixed>> The agents' data.
	 *
	 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
	 */
	private function agentData(): array {
		try {
			$objects = $this->objectService
				->setRegister('hermiq')
				->setSchema('agent')
				->findAll(config: ['limit' => self::AGENT_LIMIT], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[KeyVaultUsage] Could not read the agents for the key vault card',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return [];
		}

		$data = [];
		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity) {
				$data[] = (array)$object->getObject();
				continue;
			}

			if (is_array($object) === true) {
				$data[] = $object;
			}
		}

		return $data;
	}//end agentData()
}//end class
