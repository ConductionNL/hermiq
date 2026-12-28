<?php

/**
 * Hermiq SessionCopyReadBack
 *
 * Reads every copy back, compares it with its source and records what differs: in the log,
 * as a warning on the repair output and under an app-config key.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Migration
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
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Migration;

use Closure;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Repair\MigrateConversationsToSessions;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Read-back verification of a finished session migration.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
final class SessionCopyReadBack {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig            $appConfig Records the findings.
	 * @param LoggerInterface       $logger    Logs each differing copy.
	 * @param SessionCopyVerifier   $verifier  The property comparison.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly SessionCopyVerifier $verifier=new SessionCopyVerifier(),
	) {
	}//end __construct()

	/**
	 * Compare every copy with its source and record the differences.
	 *
	 * @param Closure(string): array<int, ObjectEntity>  $sourcesOf The source objects of a source schema.
	 * @param Closure(string, string): ?ObjectEntity     $copyOf    The stored copy of a target schema and uuid, or null.
	 * @param IOutput                                    $output    Repair output channel.
	 *
	 * @return int The number of copies that differ from their source or are missing.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function run(Closure $sourcesOf, Closure $copyOf, IOutput $output): int {
		$families = [
			[MigrateConversationsToSessions::CONVERSATION_SCHEMA, MigrateConversationsToSessions::SESSION_SCHEMA, false],
			[MigrateConversationsToSessions::MESSAGE_SCHEMA, MigrateConversationsToSessions::SESSION_TURN_SCHEMA, true],
		];
		$findings = [];
		foreach ($families as [$sourceSchema, $targetSchema, $isTurn]) {
			$sources = [];
			$copies = [];
			foreach ($sourcesOf($sourceSchema) as $source) {
				$uuid = trim((string) $source->getUuid());
				$sources[$uuid] = $source->getObject();
				$copy = $copyOf($targetSchema, $uuid);
				if ($copy !== null) {
					$copies[$uuid] = $copy->getObject();
				}
			}

			unset($sources[''], $copies['']);
			foreach ($this->verifier->findings(sources: $sources, copies: $copies, isTurn: $isTurn) as $uuid => $properties) {
				$findings[$targetSchema.'/'.$uuid] = $properties;
				$this->logger->error(
					'[hermiq] session-data-migration: copy '.$targetSchema.' '.$uuid
					.' differs from its source in: '.implode(', ', $properties)
				);
			}
		}

		if ($findings !== []) {
			$output->warning(sprintf('Hermiq session migration: %d copies differ from their source.', count($findings)));
		}

		$this->record(findings: $findings);

		return count($findings);
	}//end run()

	/**
	 * Store the findings as JSON under the verification key; a failure is only a warning.
	 *
	 * @param array<string, list<string>> $findings The differing property names by target and uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function record(array $findings): void {
		try {
			$this->appConfig->setValueString(
				AppIdentity::APP_ID,
				MigrateConversationsToSessions::VERIFICATION_KEY,
				json_encode($findings, JSON_THROW_ON_ERROR)
			);
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] session-data-migration: could not record verification: '.$e->getMessage());
		}
	}//end record()
}//end class
