<?php

/**
 * A prompt write the prompt library refuses, with the HTTP status to answer.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Assistant
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Assistant;

use RuntimeException;

/**
 * Refused prompt write: an unknown prompt (404) or a prompt without a label or text (400).
 */
class AssistantPromptRefusedException extends RuntimeException {
	/**
	 * Constructor.
	 *
	 * @param string $message    Why, in English.
	 * @param int    $httpStatus The status to answer.
	 */
	public function __construct(string $message, public readonly int $httpStatus) {
		parent::__construct(message: $message);
	}//end __construct()
}//end class
