<?php

/**
 * Hermiq AiLabelStatsService.
 *
 * The numbers behind the "AI label" section of the AI oversight page: how many
 * agent-authored files (notes included, a note is a file) the viewer can read,
 * the share of those a person has marked as reviewed, and how many contacts and
 * calendar items the viewer can see carry the agent-authored property. Files come
 * from the system tags themselves (design D2, D3), limited to what the viewer can
 * open; contacts and calendar items from the viewer's own address books and
 * calendars, because nothing logs those writes per call to count them from.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-a-person-can-mark-a-labelled-file-as-reviewed-and-the-oversight-page-counts-the-labels-req-ailbl-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\Contracts\AiLabelStatsServiceInterface;
use OCA\Hermiq\Service\NcNative\AgentArtefactMarker;
use OCA\Hermiq\Service\NcNative\MarkedObjectCounter;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use Throwable;

/**
 * Counts the agent-authored files a viewer can read, how many are reviewed, and the
 * agent-authored contacts and calendar items the viewer can see.
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-a-person-can-mark-a-labelled-file-as-reviewed-and-the-oversight-page-counts-the-labels-req-ailbl-002
 *
 * @psalm-api Reached through AiLabelStatsServiceInterface, so psalm sees no caller of its public methods.
 */
class AiLabelStatsService implements AiLabelStatsServiceInterface {

	/**
	 * The most tagged file ids checked against the viewer's Files in one read.
	 *
	 * @var int
	 */
	public const MAX_FILES = 5000;

	/**
	 * Constructor.
	 *
	 * @param AgentArtefactMarker $marker     Reads which files carry the two tags.
	 * @param IRootFolder         $rootFolder Opens the viewer's own Files.
	 * @param MarkedObjectCounter $objects    Counts the marked contacts and calendar items.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-a-person-can-mark-a-labelled-file-as-reviewed-and-the-oversight-page-counts-the-labels-req-ailbl-002
	 */
	public function __construct(
		private readonly AgentArtefactMarker $marker,
		private readonly IRootFolder $rootFolder,
		private readonly MarkedObjectCounter $objects,
	) {
	}//end __construct()

	/**
	 * The label counts for one viewer.
	 *
	 * @param string $uid The viewer.
	 *
	 * @return array{files: int, reviewed: int, reviewedShare: int, tagId: string|null, truncated: bool,
	 *     contacts: int, calendarItems: int, objectsTruncated: bool}
	 *         `reviewedShare` is a whole percentage of `files`; `tagId` is the agent-authored
	 *         tag, for the link that opens Files filtered on it; `truncated` says more tagged
	 *         files exist than were checked; `objectsTruncated` says more contacts or calendar
	 *         items exist than were read.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-a-person-can-mark-a-labelled-file-as-reviewed-and-the-oversight-page-counts-the-labels-req-ailbl-002
	 */
	public function stats(string $uid): array {
		$authored = $this->marker->taggedFiles(name: AgentArtefactMarker::TAG_NAME);
		$reviewed = array_flip($this->marker->taggedFiles(name: AgentArtefactMarker::REVIEWED_TAG_NAME)['fileIds']);

		$checked = array_slice($authored['fileIds'], 0, self::MAX_FILES);
		$readable = $this->readable(uid: $uid, fileIds: $checked);
		$reviewedCount = count(array_filter($readable, static fn (string $fileId): bool => isset($reviewed[$fileId])));

		$contacts = $this->objects->contacts(property: AgentArtefactMarker::OBJECT_PROPERTY);
		$calendarItems = $this->objects->calendarItems(uid: $uid, property: AgentArtefactMarker::OBJECT_PROPERTY);

		$share = 0;
		if ($readable !== []) {
			$share = (int)round(($reviewedCount * 100) / count($readable));
		}

		return [
			'files' => count($readable),
			'reviewed' => $reviewedCount,
			'reviewedShare' => $share,
			'tagId' => $authored['tagId'],
			'truncated' => count($authored['fileIds']) > self::MAX_FILES,
			'contacts' => $contacts['count'],
			'calendarItems' => $calendarItems['count'],
			'objectsTruncated' => ($contacts['truncated'] === true || $calendarItems['truncated'] === true),
		];
	}//end stats()

	/**
	 * The file ids the viewer can open and read.
	 *
	 * @param string       $uid     The viewer.
	 * @param list<string> $fileIds The candidate ids.
	 *
	 * @return list<string> The readable ids.
	 */
	private function readable(string $uid, array $fileIds): array {
		if ($uid === '' || $fileIds === []) {
			return [];
		}

		$folder = $this->homeOf(uid: $uid);
		if ($folder === null) {
			return [];
		}

		return array_values(
			array_filter(
				$fileIds,
				fn (mixed $fileId): bool => $this->isReadableId(folder: $folder, fileId: (int)$fileId) === true
			)
		);
	}//end readable()

	/**
	 * The user's home folder, or null when it cannot be opened.
	 *
	 * @param string $uid The user id.
	 *
	 * @return Folder|null
	 */
	private function homeOf(string $uid): Folder|null {
		try {
			return $this->rootFolder->getUserFolder($uid);
		} catch (Throwable) {
			return null;
		}
	}//end homeOf()

	/**
	 * Whether the user's folder holds a readable node with the file id.
	 *
	 * @param Folder $folder The user's home folder.
	 * @param int    $fileId The file id.
	 *
	 * @return bool
	 */
	private function isReadableId(Folder $folder, int $fileId): bool {
		$node = ($folder->getById($fileId)[0] ?? null);
		return $node !== null && $node->isReadable() === true;
	}//end isReadableId()
}//end class
