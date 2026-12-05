<?php

/**
 * Hermiq McpRegistrar
 *
 * Publish the agent tool provider to OpenRegister.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#task-1-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\OpenRegister\Mcp\RegisterMcpToolProvidersEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * The Mcp component publishes its own tool provider, so the bootstrap does not name it.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#task-1-2
 */
final class McpRegistrar {

	/**
	 * Publish the agent tool provider to OpenRegister.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#task-1-2
	 */
	public function register(IRegistrationContext $context): void {
		// NC-native agent tools (nc-native-tools): expose Files/Contacts/Calendar/Deck/email
		// to the agent runtime as an IMcpToolProvider. An OpenRegister that dispatches
		// RegisterMcpToolProvidersEvent collects providers from listeners
		// (or-mcp-registration-event); an older one only scans the container alias.
		if (class_exists(RegisterMcpToolProvidersEvent::class) === true) {
			$context->registerEventListener(RegisterMcpToolProvidersEvent::class, McpProviderListener::class);
			return;
		}

		$context->registerServiceAlias(
			'OCA\\OpenRegister\\Mcp\\IMcpToolProvider::' . AppIdentity::APP_ID,
			HermiqToolProvider::class
		);
	}//end register()
}//end class
