<?php

/**
 * Hermiq TalkTurnExecutor.
 *
 * Claim, run, record: the one way any executor runs a handed-off Talk turn.
 * The queued `TalkTurnJob` and the instant post-flush path both come through
 * here, so neither can run a turn the other already holds or finished, and
 * `TalkTurnService::runTurn()` stays the single execution route.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Talk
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
 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#1-claims-and-dedup
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Talk;

use OCA\Hermiq\Kernel\Contracts\TalkTurnServiceInterface;

/**
 * Runs a handed-off turn under its claim.
 *
 * @psalm-api
 *
 * @spec openspec/specs/instant-talk/spec.md#requirement-turns-execute-immediately-with-claim-based-exactly-once-semantics
 */
class TalkTurnExecutor {

	/**
	 * The fields every handed-off turn carries, all required.
	 *
	 * @var list<string>
	 */
	private const REQUIRED = ['conversationUuid', 'speakerUid', 'message', 'roomToken'];

	/**
	 * The fields a turn handed off since instant-talk also carries; optional,
	 * so a job enqueued before the upgrade still runs.
	 *
	 * @var list<string>
	 */
	private const OPTIONAL = ['turnId', 'agentId', 'messageId'];

	/**
	 * Constructor.
	 *
	 * @param TalkTurnClaims           $claims  The claim store.
	 * @param TalkTurnServiceInterface $service The service that runs the turn.
	 */
	public function __construct(
		private readonly TalkTurnClaims $claims,
		private readonly TalkTurnServiceInterface $service,
	) {
	}//end __construct()

	/**
	 * Run the handed-off turn unless another executor holds or finished it.
	 *
	 * The done marker is written only once `runTurn()` returned: a process that
	 * dies mid-turn leaves just the claim, which expires, and the still-enqueued
	 * job then runs the turn — at least once through the queue, exactly once
	 * visibly through the claim.
	 *
	 * @param mixed $argument The hand-off argument (the queued job's argument).
	 *
	 * @return string `ran`, `skipped` (claimed or done elsewhere), `busy` (its
	 *                session is not free yet; the queued job runs it later) or `invalid`.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-turns-execute-immediately-with-claim-based-exactly-once-semantics
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	public function execute(mixed $argument): string {
		$turn = $this->turnOf(argument: $argument);
		if ($turn === null) {
			return 'invalid';
		}

		$admission = $this->admit(turn: $turn, argument: (array)$argument);
		if ($admission !== 'ran') {
			return $admission;
		}

		$this->runAdmitted(turn: $turn);

		return 'ran';
	}//end execute()

	/**
	 * Run a turn that holds its session and claim, free the session whatever
	 * happens, and mark the turn done once it ran.
	 *
	 * @param array<string, mixed> $turn The validated turn fields.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	private function runAdmitted(array $turn): void {
		try {
			$this->service->runTurn(turn: $this->talkTurn(fields: $turn));
		} finally {
			$this->freeSession(turn: $turn);
		}

		$this->claims->markDone(turnId: $turn['turnId']);
	}//end runAdmitted()

	/**
	 * Take the turn's session and its claim, in that order.
	 *
	 * The session comes first: a turn that must wait takes nothing, so the
	 * queued job can run it once the session is free. A turn someone else
	 * claimed or finished frees the session it took.
	 *
	 * @param array<string, mixed> $turn     The validated turn fields.
	 * @param array<string, mixed> $argument The hand-off argument.
	 *
	 * @return string `ran` when the caller may run the turn, else `busy` or `skipped`.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	private function admit(array $turn, array $argument): string {
		if ($this->waitsForItsSession(turn: $turn, argument: $argument) === true) {
			return 'busy';
		}

		if ($this->claims->claim(turnId: $turn['turnId']) === false) {
			$this->freeSession(turn: $turn);
			return 'skipped';
		}

		return 'ran';
	}//end admit()

	/**
	 * Whether the turn must wait, so the turns of one (room, agent) session run
	 * one at a time and in the order their messages arrived.
	 *
	 * A turn waits while the turn handed off before it in its session (`after`)
	 * is not done, until `afterUntil` passes: a predecessor that never finishes
	 * then stops holding the session up. When it may go, it takes the session;
	 * a session another turn holds makes it wait too. A turn without a turn id
	 * (a job from before instant-talk) is not ordered.
	 *
	 * @param array<string, mixed> $turn     The validated turn fields.
	 * @param array<string, mixed> $argument The hand-off argument.
	 *
	 * @return bool True when the turn must not run now; false when it holds the session.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	private function waitsForItsSession(array $turn, array $argument): bool {
		if ($turn['turnId'] === '') {
			return false;
		}

		$after = (string)($argument['after'] ?? '');
		$until = (int)($argument['afterUntil'] ?? 0);
		if ($after !== '' && time() < $until && $this->claims->isDone(turnId: $after) === false) {
			return true;
		}

		return $this->claims->claimSession(roomToken: $turn['roomToken'], agentId: $turn['agentId']) === false;
	}//end waitsForItsSession()

	/**
	 * Free the session the turn took; a turn without a turn id took none.
	 *
	 * @param array<string, mixed> $turn The validated turn fields.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	private function freeSession(array $turn): void {
		if ($turn['turnId'] !== '') {
			$this->claims->releaseSession(roomToken: $turn['roomToken'], agentId: $turn['agentId']);
		}
	}//end freeSession()

	/**
	 * The turn to run, from the hand-off's validated fields.
	 *
	 * @param array<string, mixed> $fields The fields `turnOf()` answered.
	 *
	 * @return TalkTurn The turn.
	 *
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	private function talkTurn(array $fields): TalkTurn {
		$turn = new TalkTurn(conversationUuid: (string)$fields['conversationUuid'], speakerUid: (string)$fields['speakerUid']);
		$turn->message = (string)$fields['message'];
		$turn->roomToken = (string)$fields['roomToken'];
		$turn->turnId = (string)$fields['turnId'];
		$turn->agentId = (string)$fields['agentId'];
		$turn->messageId = (string)$fields['messageId'];
		$turn->chain = (array)$fields['chain'];

		return $turn;
	}//end talkTurn()

	/**
	 * The turn's fields, or null when a required one is missing or empty.
	 *
	 * @param mixed $argument The hand-off argument.
	 *
	 * @return array<string, mixed>|null The four required fields, `turnId`,
	 *                                   `agentId` and `messageId` as strings, and `chain` as an array.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-turns-execute-immediately-with-claim-based-exactly-once-semantics
	 */
	public function turnOf(mixed $argument): ?array {
		if (is_array($argument) === false) {
			return null;
		}

		$turn = [];
		foreach (self::REQUIRED as $field) {
			$turn[$field] = (string)($argument[$field] ?? '');
			if ($turn[$field] === '') {
				return null;
			}
		}

		foreach (self::OPTIONAL as $field) {
			$turn[$field] = (string)($argument[$field] ?? '');
		}

		$chain = ($argument['chain'] ?? []);
		$turn['chain'] = [];
		if (is_array($chain) === true) {
			$turn['chain'] = $chain;
		}

		return $turn;
	}//end turnOf()
}//end class
