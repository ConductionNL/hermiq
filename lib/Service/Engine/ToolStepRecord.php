<?php
/**
 * Hermiq: what one tool call's trace step is built from.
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
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

/**
 * The call, its decoded result and the approval it ran under, handed to ToolTraceExtra as one value.
 *
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 */
final class ToolStepRecord {

	/**
	 * Build the record.
	 *
	 * @param ToolCall    $call       The resolved tool id and the decoded arguments.
	 * @param mixed       $result     The facade's decoded tool result.
	 * @param string|null $approvalId The approval the call ran under, if any.
	 *
	 * @spec exclude Parameter object, no functional requirement of its own.
	 */
	public function __construct(
		public readonly ToolCall $call,
		public readonly mixed $result = null,
		public readonly string|null $approvalId = null,
	) {
	}//end __construct()
}//end class
