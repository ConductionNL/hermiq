<?php

/**
 * Hermiq: the register and schema slugs of the session endpoints.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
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

namespace OCA\Hermiq\Service\Chat;

/**
 * Where a session's conversations, turns and feedback are stored.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
final class SessionSchemas {

	/**
	 * The register slug.
	 *
	 * @var string
	 */
	public const REGISTER_SLUG = 'hermiq';

	/**
	 * The conversation schema.
	 *
	 * @var string
	 */
	public const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * The message schema.
	 *
	 * @var string
	 */
	public const MESSAGE_SCHEMA = 'agentsessionturn';

	/**
	 * The feedback schema.
	 *
	 * @var string
	 */
	public const FEEDBACK_SCHEMA = 'feedback';

	/**
	 * The max conversation scan.
	 *
	 * @var int
	 */
	public const MAX_CONVERSATION_SCAN = 1000;
}//end class
