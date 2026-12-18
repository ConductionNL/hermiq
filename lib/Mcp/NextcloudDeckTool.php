<?php

/**
 * Hermiq NextcloudDeckTool.
 *
 * Lists Deck boards for the listDeckBoards tool.
 *
 * @category Mcp
 * @package  OCA\Hermiq\Mcp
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
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Lists Deck boards for the listDeckBoards tool.
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */
final class NextcloudDeckTool {

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager App availability (Deck presence).
	 * @param ContainerInterface $container  Lazy Deck resolution.
	 * @param LoggerInterface    $logger     Diagnostics.
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * List the acting user's Deck boards (lazy dependency; error when Deck is absent).
	 *
	 * @return array<string, mixed> The boards, or an error envelope.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md
	 */
	public function listDeckBoards(): array {
		if ($this->appManager->isEnabledForUser('deck') === false) {
			return $this->error(code: 'deck_unavailable', message: 'The Deck app is not installed or enabled.');
		}

		try {
			// Resolve Deck's BoardService lazily so the class is never a hard dependency.
			$boardService = $this->container->get('OCA\\Deck\\Service\\BoardService');
			$boards = $boardService->findAll();
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq Deck board listing failed: ' . $e->getMessage(), ['exception' => $e]);
			return $this->error(code: 'deck_unavailable', message: 'Could not read Deck boards.');
		}

		return ['boards' => $this->boardTitles(boards: $boards)];
	}//end listDeckBoards()

	/**
	 * The scalar titles of the readable boards, in order.
	 *
	 * @param iterable<mixed> $boards The boards Deck returned.
	 *
	 * @return array<int, array{title: string}> The titles.
	 */
	private function boardTitles(iterable $boards): array {
		$results = [];
		foreach ($boards as $board) {
			$title = $this->boardTitle(board: $board);
			if ($title !== null) {
				$results[] = ['title' => $title];
			}
		}

		return $results;

	}//end boardTitles()

	/**
	 * Whether a value is a Deck board entity carrying a title.
	 *
	 * @param mixed $board One board.
	 *
	 * @return bool True for a board with a title.
	 */
	private function isDeckBoard(mixed $board): bool {
		return is_object($board) === true && property_exists($board, 'title') === true;

	}//end isDeckBoard()

	/**
	 * One board's title; a board that is not a Deck entity, cannot be read, or has a
	 * non-scalar title yields none.
	 *
	 * @param mixed $board One board.
	 *
	 * @return string|null The title, or null.
	 */
	private function boardTitle(mixed $board): ?string {
		// 🔴 Was `method_exists($board, 'getTitle')`, which is false for every getter
		// reached through `Entity::__call()`, so this listed NOTHING for its whole
		// life. `property_exists()` is what `Entity::getter()` itself consults;
		// `is_callable()` would only invert the silence. See DeckBoardMagicAccessorTest.
		if ($this->isDeckBoard(board: $board) === false) {
			return null;
		}

		try {
			// Dynamic because it IS dynamic — `__call()` materialises the method.
			$title = call_user_func([$board, 'getTitle']);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq skipped an unreadable Deck board: ' . $e->getMessage());
			return null;
		}

		if (is_scalar($title) === true) {
			return (string)$title;
		}

		return null;

	}//end boardTitle()

	/**
	 * Build a structured tool error.
	 *
	 * @param string $code    The machine error code.
	 * @param string $message The human-readable message.
	 *
	 * @return array<string, mixed> The error envelope.
	 */
	private function error(string $code, string $message): array {
		return ['error' => ['code' => $code, 'message' => $message]];
	}//end error()
}//end class
