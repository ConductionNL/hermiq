<?php

/**
 * Hermiq ApprovalScreen
 *
 * The machine's screen a reviewer sees while deciding a pending computer
 * action, with the action's point. Read through the computer-use gate, shown
 * and never stored.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Approval
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Approval;

use OCA\Hermiq\Kernel\Contracts\ComputerUseServiceInterface;
use OCA\Hermiq\Mcp\ComputerToolDescriptors;

/**
 * Reads the screen of a pending computer action's machine for its reviewer.
 *
 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
 */
class ApprovalScreen {

	/**
	 * Constructor.
	 *
	 * @param ComputerUseServiceInterface|null $computerUse Takes the screenshot; null when computer use is not available.
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	public function __construct(
		private readonly ?ComputerUseServiceInterface $computerUse = null,
	) {
	}//end __construct()

	/**
	 * The screen of the approval's machine now, with the action's point.
	 *
	 * @param array<string, mixed> $approval The approval object's data.
	 * @param string               $uid      The reviewer.
	 *
	 * @return array<string, mixed>|null `{image, mimeType, width, height, x, y}`, `{error}` when the machine
	 *                                   cannot be read, or null when this approval has no screen.
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	public function read(array $approval, string $uid): ?array {
		if ($this->computerUse === null || in_array((string)($approval['toolId'] ?? ''), ComputerToolDescriptors::ACTION_IDS, true) === false) {
			return null;
		}

		$args = (array)($approval['toolArguments'] ?? []);
		$shot = $this->computerUse->invoke(
			uid: $uid,
			toolId: ComputerToolDescriptors::SCREENSHOT,
			arguments: ['target' => (string)($args['target'] ?? '')]
		);
		if (isset($shot['error']) === true) {
			return ['error' => (string)($shot['error']['message'] ?? 'The machine could not be read')];
		}

		return [
			'image'    => (string)($shot['image'] ?? ''),
			'mimeType' => (string)($shot['mimeType'] ?? 'image/png'),
			'width'    => (int)($shot['width'] ?? 0),
			'height'   => (int)($shot['height'] ?? 0),
			'x'        => self::coordinate(value: ($args['x'] ?? null)),
			'y'        => self::coordinate(value: ($args['y'] ?? null)),
		];
	}//end read()

	/**
	 * A stored coordinate as a number, or null when the action has none.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return int|null
	 */
	private static function coordinate(mixed $value): ?int {
		if (is_int($value) === true || (is_string($value) === true && ctype_digit($value) === true)) {
			return (int)$value;
		}

		return null;
	}//end coordinate()
}//end class
