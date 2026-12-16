<?php

/**
 * ChatMessageRequest: one user message sent to a conversation.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\OpenRegister\Kernel\Contracts\Value
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://OpenRegister.app
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts\Value;

/**
 * Stub of OpenRegister's ChatMessageRequest for standalone unit runs.
 */
final class ChatMessageRequest {

	/**
	 * @param int    $conversationId The conversation id.
	 * @param string $userId         The acting user id.
	 * @param string $userMessage    The prompt/message.
	 */
	public function __construct(
		public readonly int $conversationId,
		public readonly string $userId,
		public readonly string $userMessage,
	) {
	}//end __construct()
}//end class
