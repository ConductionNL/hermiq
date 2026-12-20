<?php

/**
 * Hermiq Chat Message Payload.
 *
 * Builds the `SessionTurn` payload a stored message is saved as: the session,
 * role and content, plus each optional part that carries something.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

/**
 * Pure payload shaping for stored messages; it reads and writes nothing.
 *
 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
 */
final class MessagePayload {

	/**
	 * The optional turn parts with every absent one defaulted.
	 *
	 * @param array<string, mixed> $extras The parts the caller gave.
	 *
	 * @return array<string, mixed> The parts, defaulted.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
	 */
	public function defaultExtras(array $extras): array {
		return array_merge(
			[
				'sources'        => null,
				'context'        => null,
				'attachments'    => [],
				'provenance'     => null,
				'retrievalScope' => null,
				'translation'    => null,
				'answerCache'    => null,
			],
			$extras
		);

	}//end defaultExtras()

	/**
	 * The Message payload: the session, role and content, plus each optional
	 * part that carries something. Empty sources or context are left out,
	 * attachments are re-indexed, provenance and the retrieval scope are kept
	 * whenever they are given, a translation record when it is not empty, and the
	 * answer-cache entry that served an answer is kept as `{layer, entryId}`.
	 *
	 * @param array{sessionId: string, role: string, content: string} $message The session id, role and content.
	 * @param array<string, mixed> $extras The optional parts, defaulted by defaultExtras().
	 *
	 * @return array<string, mixed> The payload.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
	 */
	public function build(array $message, array $extras): array {
		$payload = $this->withRecords(
			payload: $this->withContent(payload: $message, extras: $extras),
			extras: $extras
		);

		return array_merge($payload, $this->answerCacheOf(answerCache: ($extras['answerCache'] ?? null)));

	}//end build()

	/**
	 * The message with its non-empty sources, context and attachments.
	 *
	 * @param array<string, mixed> $payload The message so far.
	 * @param array<string, mixed> $extras  The extras given to build().
	 *
	 * @return array<string, mixed> The message with its content extras.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
	 */
	private function withContent(array $payload, array $extras): array {
		foreach (['sources', 'context'] as $key) {
			if ($extras[$key] !== null && empty($extras[$key]) === false) {
				$payload[$key] = $extras[$key];
			}
		}

		if ($extras['attachments'] !== []) {
			$payload['attachments'] = array_values($extras['attachments']);
		}

		return $payload;
	}//end withContent()

	/**
	 * The message with its provenance, retrieval scope and translation records.
	 *
	 * Provenance and the retrieval scope (memory-retrieval-scope D5) are kept whenever given;
	 * a translation record (chat-translate-a-recording) only when it is not empty.
	 *
	 * @param array<string, mixed> $payload The message so far.
	 * @param array<string, mixed> $extras  The extras given to build().
	 *
	 * @return array<string, mixed> The message with its records.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
	 */
	private function withRecords(array $payload, array $extras): array {
		foreach (['provenance', 'retrievalScope'] as $key) {
			if (($extras[$key] ?? null) !== null) {
				$payload[$key] = $extras[$key];
			}
		}

		if ($extras['translation'] !== null && $extras['translation'] !== []) {
			$payload['translation'] = $extras['translation'];
		}

		return $payload;
	}//end withRecords()

	/**
	 * The answer-cache part of a payload: the serving entry as `{layer, entryId}`, or nothing.
	 *
	 * @param array<string, mixed>|null $answerCache The answer-cache entry that served the answer.
	 *
	 * @return array<string, array<string, string>> The part, empty when no entry served the answer.
	 */
	private function answerCacheOf(?array $answerCache): array {
		if ($answerCache === null || (string)($answerCache['entryId'] ?? '') === '') {
			return [];
		}

		return [
			'answerCache' => [
				'layer'   => (string)($answerCache['layer'] ?? ''),
				'entryId' => (string)$answerCache['entryId'],
			],
		];

	}//end answerCacheOf()

	/**
	 * Attach authorship to a message payload, for human turns only.
	 *
	 * Authorship is a property of HUMAN turns. The schema cannot bind these
	 * fields to `role` (the OpenRegister importer rejects conditional blocks),
	 * so the constraint is upheld here, at the single writer.
	 *
	 * @param array $payload The message payload being built, with its role.
	 * @param array{authorId: ?string, authorDisplayName: ?string} $author The human author's uid and
	 *                                                                    display name at send time, if any.
	 *
	 * @return array The payload, with authorship attached where applicable.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
	 */
	public function withAuthorship(array $payload, array $author): array {
		if ($payload['role'] !== 'user') {
			return $payload;
		}

		foreach (['authorId', 'authorDisplayName'] as $key) {
			if ($author[$key] !== null && $author[$key] !== '') {
				$payload[$key] = $author[$key];
			}
		}

		return $payload;

	}//end withAuthorship()
}//end class
