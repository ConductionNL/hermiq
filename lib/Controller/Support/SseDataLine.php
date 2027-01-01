<?php

/**
 * SSE data line encoder.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller\Support;

/**
 * Encodes one server-sent-events data line from a payload.
 *
 * The stream is served as text/event-stream with nosniff, so a browser never
 * renders it as HTML; the client reads each line as JSON.
 */
final class SseDataLine {

	/**
	 * Encode one SSE data line for a payload, ending the event with a blank line.
	 *
	 * @param array<string, mixed> $payload JSON-encodable payload.
	 *
	 * @return string The `data:` line followed by the event's closing blank line.
	 *
	 * @psalm-taint-escape html
	 * @psalm-taint-escape has_quotes
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-2
	 */
	public static function encode(array $payload): string {
		return 'data: ' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
	}//end encode()

}//end class
