<?php

/**
 * Maps a hermiq schedule's timing shape onto the engine's cron vocabulary.
 *
 * The shape half of schedules-onto-engine-triggers, split out of the bridge
 * so the mapping decisions (which shapes migrate, which stay local, and why)
 * live in one small class: a 5-field timezone-safe `kind=cron` passes
 * through, an expressible `kind=interval` derives a pure cadence, and
 * everything else answers null with a reason naming its staged phase.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\Nodes\TriggerScheduleNode;
use OCP\IConfig;

/**
 * The shape map, as one small decision surface.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */
class ScheduleCadenceMapper {

	/**
	 * Constructor.
	 *
	 * @param IConfig $config Reads owner/instance timezone for the safety check.
	 */
	public function __construct(
		private readonly IConfig $config,
	) {

	}//end __construct()

	/**
	 * The cron expression the engine should fire this schedule on, or null.
	 *
	 * `kind=cron` passes through when it has 5 fields AND either the timezone
	 * difference between the owner and the server cannot change its meaning,
	 * or the engine reads the cron in the owner's zone (see mirrorTimezone()).
	 * `kind=interval` derives a pure-cadence expression when the minutes
	 * divide an hour, or whole hours divide a day; a cadence survives any
	 * fixed offset, so it needs no timezone check. `kind=once` never maps to a
	 * cron: a deadline is FlowTimerService's primitive (ScheduleOnceTimerSync).
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string|null The 5-field cron, or null when no safe form exists.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function mappedCron(ObjectEntity $schedule): ?string {
		$data = $schedule->getObject();
		$kind = (string)($data['kind'] ?? '');

		if ($kind === 'cron') {
			return $this->passthroughCron(
				cron: trim((string)($data['cronExpr'] ?? '')),
				owner: (string)($schedule->getOwner() ?? '')
			);
		}

		if ($kind === 'interval') {
			return $this->cronForInterval(minutes: (int)($data['intervalMinutes'] ?? 0));
		}

		return null;
	}//end mappedCron()

	/**
	 * Name the staged phase that covers this schedule's timing shape.
	 *
	 * An interval no cron expresses waits on the one-shot timer chain of
	 * task 2.3 instead of a mirror flow, like a once schedule.
	 *
	 * @param array<string,mixed> $data The schedule payload.
	 *
	 * @return string The reason the shape stays local.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	public function gapReason(array $data): string {
		$kind = (string)($data['kind'] ?? '');

		if ($kind === 'once') {
			return 'once schedules get no mirror flow: they wait on OpenRegister\'s one-shot timer (ScheduleOnceTimerSync)';
		}

		if ($kind === 'interval') {
			return 'this interval has no 5-field cron form: it gets no mirror flow, it rides a re-armed one-shot timer (ScheduleOnceTimerSync)';
		}

		return 'this cron is not a 5-field expression the engine can evaluate in its owner\'s timezone; it stays local (staged phase 2)';
	}//end gapReason()

	/**
	 * A `kind=cron` expression, when it is safe to hand to the engine.
	 *
	 * @param string $cron The stored expression.
	 * @param string $owner The schedule owner uid.
	 *
	 * @return string|null The expression, or null when it must stay local.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function passthroughCron(string $cron, string $owner): ?string {
		$fields = preg_split('/\s+/', $cron);
		if (is_array($fields) === false || count($fields) !== 5) {
			return null;
		}

		if ($this->timezoneSafe(fields: $fields, owner: $owner) === true) {
			return $cron;
		}

		if ($this->engineTimezoneFor(owner: $owner) !== '') {
			// The engine reads the cron in the owner's timezone itself, so the
			// expression travels unchanged with the zone on the trigger node.
			return $cron;
		}

		return null;
	}//end passthroughCron()

	/**
	 * The timezone the mirror's trigger node must carry, or '' when none is needed.
	 *
	 * Only a timezone-SENSITIVE 5-field `kind=cron` needs one: a safe cron
	 * (same zone, or a pure minute cadence) and every interval mirror without
	 * it, so mirrors made before the engine read timezones stay untouched.
	 * A sensitive cron gets the owner's zone when the engine reads the key;
	 * otherwise '' (and mappedCron() keeps it local).
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string The timezone identifier, or ''.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	public function mirrorTimezone(ObjectEntity $schedule): string {
		$data = $schedule->getObject();
		if ((string)($data['kind'] ?? '') !== 'cron') {
			return '';
		}

		$fields = preg_split('/\s+/', trim((string)($data['cronExpr'] ?? '')));
		if (is_array($fields) === false || count($fields) !== 5) {
			return '';
		}

		$owner = (string)($schedule->getOwner() ?? '');
		if ($this->timezoneSafe(fields: $fields, owner: $owner) === true) {
			return '';
		}

		return $this->engineTimezoneFor(owner: $owner);
	}//end mirrorTimezone()

	/**
	 * The owner's zone when the engine can read a cron in it, else ''.
	 *
	 * '' when the installed OpenRegister does not read the trigger's
	 * `timezone` key, and '' for a zone PHP does not know: the engine would
	 * silently read such a cron in the server's zone, which is exactly the
	 * shift this check exists to prevent.
	 *
	 * @param string $owner The owner uid.
	 *
	 * @return string The timezone identifier, or ''.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	private function engineTimezoneFor(string $owner): string {
		if ($this->engineReadsTimezone() === false) {
			return '';
		}

		$zone = $this->ownerTimezoneName(owner: $owner);
		if (in_array(needle: $zone, haystack: timezone_identifiers_list(), strict: true) === false) {
			return '';
		}

		return $zone;
	}//end engineTimezoneFor()

	/**
	 * Whether the installed OpenRegister reads a schedule trigger's `timezone` key.
	 *
	 * The probe OpenRegister documents on `TriggerScheduleNode::CONFIG_TIMEZONE`.
	 * Protected so a test can pin either engine.
	 *
	 * @return boolean True when the engine reads the cron in a named timezone.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	protected function engineReadsTimezone(): bool {
		return defined(TriggerScheduleNode::class . '::CONFIG_TIMEZONE');
	}//end engineReadsTimezone()

	/**
	 * Whether owner-vs-server timezone difference can change this cron's meaning.
	 *
	 * The dispatcher evaluated cron in the OWNER's timezone; the engine
	 * evaluates in the server default. Safe when the two are the same zone,
	 * or when the expression is a pure minute cadence (minute `*` or a step,
	 * every other field `*`). An hour-anchored cron for an owner in another
	 * zone would silently shift, so it stays local. Shifting the hour field
	 * by the offset was rejected in design.md: DST makes that rewrite wrong
	 * twice a year.
	 *
	 * @param array<int,string> $fields The 5 cron fields.
	 * @param string $owner The schedule owner uid.
	 *
	 * @return boolean Whether the expression is timezone-safe to mirror.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function timezoneSafe(array $fields, string $owner): bool {
		if ($this->ownerTimezoneName(owner: $owner) === date_default_timezone_get()) {
			return true;
		}

		$minuteIsCadence = $this->isMinuteCadence(minute: $fields[0]);

		return $minuteIsCadence && $this->hourAndDateAreUnset(fields: $fields);
	}//end timezoneSafe()

	/**
	 * Whether a cron minute field is every minute or a pure every-N-minutes cadence.
	 *
	 * @param string $minute The minute field.
	 *
	 * @return boolean True for every minute or every N minutes.
	 */
	private function isMinuteCadence(string $minute): bool {
		return $minute === '*' || preg_match('/^\*\/\d+$/', $minute) === 1;
	}//end isMinuteCadence()

	/**
	 * Whether the hour, day, month and weekday fields are all `*`.
	 *
	 * @param array<int,string> $fields The 5 cron fields.
	 *
	 * @return boolean True when none of them is set.
	 */
	private function hourAndDateAreUnset(array $fields): bool {
		return $fields[1] === '*'
			&& $fields[2] === '*'
			&& $fields[3] === '*'
			&& $fields[4] === '*';
	}//end hourAndDateAreUnset()

	/**
	 * The owner's resolved timezone name, mirroring the dispatcher's rule.
	 *
	 * Owner's Nextcloud timezone, else the instance default, else UTC. The
	 * SAME fallback chain `ScheduleService::resolveTimezone()` applies, so
	 * the safety check compares the zones the two clocks would actually use.
	 *
	 * @param string $owner The owner uid.
	 *
	 * @return string The timezone name.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function ownerTimezoneName(string $owner): string {
		$tz = '';
		if ($owner !== '') {
			$tz = (string)$this->config->getUserValue($owner, 'core', 'timezone', '');
		}

		if ($tz === '') {
			$tz = (string)$this->config->getSystemValueString('default_timezone', 'UTC');
		}

		return $tz;
	}//end ownerTimezoneName()

	/**
	 * The 5-field cadence for an interval, or null when none expresses it.
	 *
	 * The mirror fires ALIGNED (every N minutes on the wall clock) where the
	 * poller fired ROLLING (N minutes after the last run). The cadence is
	 * preserved; the phase may shift once at migration. Accepted in
	 * design.md: rolling was an artefact of the poller, not a promise.
	 *
	 * @param int $minutes The interval in minutes.
	 *
	 * @return string|null The cron, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function cronForInterval(int $minutes): ?string {
		if ($this->isUnderAnHour(minutes: $minutes) === true) {
			return $this->minuteCadence(minutes: $minutes);
		}

		if ($this->isWholeHours(minutes: $minutes) === true) {
			return $this->hourCadence(hours: intdiv($minutes, 60));
		}

		return null;
	}//end cronForInterval()

	/**
	 * Whether an interval is 1 to 59 minutes.
	 *
	 * @param int $minutes The interval in minutes.
	 *
	 * @return boolean True when it is shorter than an hour.
	 */
	private function isUnderAnHour(int $minutes): bool {
		return $minutes >= 1 && $minutes < 60;
	}//end isUnderAnHour()

	/**
	 * Whether an interval is one or more whole hours.
	 *
	 * @param int $minutes The interval in minutes.
	 *
	 * @return boolean True when it is a multiple of 60, at least 60.
	 */
	private function isWholeHours(int $minutes): bool {
		return $minutes >= 60 && ($minutes % 60) === 0;
	}//end isWholeHours()

	/**
	 * A sub-hour cadence, when the minutes divide an hour evenly.
	 *
	 * @param int $minutes The interval in minutes (1..59).
	 *
	 * @return string|null The cron, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function minuteCadence(int $minutes): ?string {
		if ((60 % $minutes) !== 0) {
			return null;
		}

		if ($minutes === 1) {
			return '* * * * *';
		}

		return '*/' . $minutes . ' * * * *';
	}//end minuteCadence()

	/**
	 * A whole-hour cadence, when the hours divide a day evenly.
	 *
	 * @param int $hours The interval in whole hours.
	 *
	 * @return string|null The cron, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function hourCadence(int $hours): ?string {
		if ($hours === 1) {
			return '0 * * * *';
		}

		if ($hours <= 23 && (24 % $hours) === 0) {
			return '0 */' . $hours . ' * * *';
		}

		return null;
	}//end hourCadence()
}//end class
