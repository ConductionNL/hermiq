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

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Repair\MigrateConversationsToSessions;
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
	 * @param IAppConfig      $appConfig Records the findings.
	 * @param LoggerInterface $logger    Logs each differing copy.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Compare every copy with its source and record the differences.
	 *
	 * @param SessionCopyReads $reads  How the sources and copies are read.
	 * @param IOutput          $output Repair output channel.
	 *
	 * @return int The number of copies that differ from their source or are missing.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function run(SessionCopyReads $reads, IOutput $output): int {
		$findings = [];
		$families = [
			[MigrateConversationsToSessions::CONVERSATION_SCHEMA, MigrateConversationsToSessions::SESSION_SCHEMA, false],
			[MigrateConversationsToSessions::MESSAGE_SCHEMA, MigrateConversationsToSessions::SESSION_TURN_SCHEMA, true],
		];
		foreach ($families as $family) {
			$findings += $this->familyFindings(family: $family, reads: $reads);
		}

		if ($findings !== []) {
			$output->warning(sprintf('Hermiq session migration: %d copies differ from their source.', count($findings)));
		}

		$this->record(findings: $findings);

		return count($findings);
	}//end run()

	/**
	 * The differing copies of one schema family, logged, keyed by target schema and uuid.
	 *
	 * @param array{0: string, 1: string, 2: bool} $family Source schema, target schema, whether the copies are turns.
	 * @param SessionCopyReads                     $reads  How the sources and copies are read.
	 *
	 * @return array<string, list<string>> The differing property names.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function familyFindings(array $family, SessionCopyReads $reads): array {
		[$sources, $copies] = $this->readFamily(family: $family, reads: $reads);
		$targetSchema = $family[1];
		$found = [];
		foreach ((new SessionCopyVerifier(isTurn: $family[2]))->findings(sources: $sources, copies: $copies) as $uuid => $properties) {
			$found[$targetSchema.'/'.$uuid] = $properties;
			$this->logger->error(
				'[hermiq] session-data-migration: copy '.$targetSchema.' '.$uuid.' differs from its source in: '.implode(', ', $properties)
			);
		}

		return $found;
	}//end familyFindings()

	/**
	 * The source data and the stored copies of one schema family, both by uuid.
	 *
	 * @param array{0: string, 1: string, 2: bool} $family Source schema, target schema, whether the copies are turns.
	 * @param SessionCopyReads                     $reads  How the sources and copies are read.
	 *
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>} Sources and copies.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function readFamily(array $family, SessionCopyReads $reads): array {
		$sources = [];
		$copies = [];
		foreach (($reads->sourcesOf)($family[0]) as $source) {
			$uuid = trim((string) $source->getUuid());
			$sources[$uuid] = $source->getObject();
			$copy = ($reads->copyOf)($family[1], $uuid);
			if ($copy !== null) {
				$copies[$uuid] = $copy->getObject();
			}
		}

		unset($sources[''], $copies['']);

		return [$sources, $copies];
	}//end readFamily()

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
