<?php

/**
 * Hermiq: the text of a Responses API answer.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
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
 * @spec openspec/changes/models-provider-connections/specs/llm-provider-connections/spec.md#requirement-a-provider-can-run-in-responses-api-mode-with-governed-tools-req-pconn-004
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

/**
 * Joins the output text of an answer's message items.
 *
 * @spec openspec/changes/models-provider-connections/specs/llm-provider-connections/spec.md#requirement-a-provider-can-run-in-responses-api-mode-with-governed-tools-req-pconn-004
 */
final class ResponsesAnswerText {

	/**
	 * The text of an answer's message items.
	 *
	 * @param array<int,mixed> $output The answer's output items.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/models-provider-connections/specs/llm-provider-connections/spec.md#requirement-a-provider-can-run-in-responses-api-mode-with-governed-tools-req-pconn-004
	 */
	public function joined(array $output): string {
		$text = '';
		foreach ($output as $item) {
			if (is_array($item) === true && ($item['type'] ?? '') === 'message') {
				$text .= $this->messageText(item: $item);
			}
		}

		return $text;
	}//end joined()

	/**
	 * The output text parts of one message item, joined.
	 *
	 * @param array<mixed> $item The message item.
	 *
	 * @return string
	 */
	private function messageText(array $item): string {
		$text = '';
		foreach ((array)($item['content'] ?? []) as $part) {
			if (is_array($part) === true && ($part['type'] ?? '') === 'output_text') {
				$text .= (string)($part['text'] ?? '');
			}
		}

		return $text;
	}//end messageText()
}//end class
