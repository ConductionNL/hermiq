<?php

/**
 * Hermiq: The file, contacts, calendar-listing and outbound-mail tools.
 *
 * Split out of HermiqToolProvider along its responsibilities: the four
 * Nextcloud managers only these tools need live here instead of on the
 * provider's constructor.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Mcp
 * @package  OCA\Hermiq\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use OCA\Hermiq\Kernel\AppIdentity;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Contacts\IManager as IContactsManager;
use OCP\Files\IRootFolder;
use OCP\Mail\IMailer;

/**
 * The file, contacts, calendar-listing and outbound-mail tools.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class PimToolRouter {

	/**
	 * Constructor.
	 *
	 * @param IRootFolder $rootFolder Files root (scoped per user).
	 * @param IContactsManager $contactsManager Contacts search (acting user's books).
	 * @param ICalendarManager $calendarManager Calendar query (acting user's calendars).
	 * @param IMailer $mailer Outbound email.
	 */
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IContactsManager $contactsManager,
		private readonly ICalendarManager $calendarManager,
		private readonly IMailer $mailer,
	) {
	}//end __construct()

	/**
	 * Files, contacts, calendar listing and outbound mail tools.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The acting user and arguments.
	 *
	 * @return array<string, mixed>|null The result, or null when $toolId is not one of these.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	public function invoke(string $toolId, NativeToolCall $call): ?array {
		return match ($toolId) {
			AppIdentity::APP_ID . '.listFiles' => (new FileTools(rootFolder: $this->rootFolder))->listFiles(uid: $call->uid, path: $call->text(name: 'path')),
			AppIdentity::APP_ID . '.readFile' => (new FileTools(rootFolder: $this->rootFolder))->readFile(uid: $call->uid, path: $call->text(name: 'path')),
			AppIdentity::APP_ID . '.searchContacts' => $this->searchContacts(query: $call->text(name: 'query')),
			AppIdentity::APP_ID . '.listCalendarEvents' => (new CalendarTools(calendarManager: $this->calendarManager))->listCalendarEvents(
				uid: $call->uid,
				days: (int)($call->arguments['days'] ?? 7)
			),
			AppIdentity::APP_ID . '.sendMail' => (new MailTools(mailer: $this->mailer))->sendMail(user: $call->user, arguments: $call->arguments),
			default => null,
		};
	}//end invoke()

	/**
	 * Search the acting user's address books (IDOR: IManager uses the user context).
	 *
	 * @param string $query The search term.
	 *
	 * @return array<string, mixed> The matches, or an error envelope.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	private function searchContacts(string $query): array {
		if (trim($query) === '') {
			return ['error' => ['code' => 'invalid_argument', 'message' => 'A search query is required.']];
		}

		$matches = $this->contactsManager->search($query, ['FN', 'EMAIL'], ['limit' => 25]);

		$results = [];
		foreach ($matches as $contact) {
			$email = ($contact['EMAIL'] ?? '');
			if (is_array($email) === true) {
				$email = reset($email);
			}

			$results[] = [
				'name' => (string)($contact['FN'] ?? ''),
				'email' => (string)$email,
			];
		}

		return ['query' => $query, 'results' => $results];
	}//end searchContacts()
}//end class
