<?php

/**
 * Hermiq ScopedNoMatch.
 *
 * The fixed reply of a turn scoped to files that matched nothing.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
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
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

/**
 * Scoped no-match reply.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
final class ScopedNoMatch {

	/**
	 * The reply of a scoped turn with nothing in scope, or null for any other turn.
	 *
	 * @param array<string, mixed> $context The turn's context.
	 *
	 * @return string|null The no-match sentence.
	 *
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-every-scoped-answer-cites-its-sources-req-dchat-003
	 */
	public function replyFor(array $context): ?string {
		$reply = (string)($context['noMatch'] ?? '');
		if (($context['scoped'] ?? false) === true && ($context['sources'] ?? []) === [] && $reply !== '') {
			return $reply;
		}

		return null;
	}//end replyFor()
}//end class
