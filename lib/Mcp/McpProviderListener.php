<?php

/**
 * Hermiq McpProviderListener
 *
 * Announces Hermiq's agent tool provider to OpenRegister's MCP catalogue.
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

use OCA\OpenRegister\Mcp\RegisterMcpToolProvidersEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Contributes HermiqToolProvider when OpenRegister collects MCP tool providers.
 *
 * OpenRegister dispatches `RegisterMcpToolProvidersEvent` once, when the tool
 * catalogue is first read (openregister or-mcp-registration-event). A listener
 * registered through the registration context is built only on that dispatch,
 * so a request that never reads the catalogue never builds the provider.
 *
 * @implements IEventListener<Event>
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */
final class McpProviderListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param HermiqToolProvider $provider Hermiq's agent tool provider.
	 */
	public function __construct(
		private readonly HermiqToolProvider $provider,
	) {
	}//end __construct()

	/**
	 * Register Hermiq's tool provider on the collector.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
	 */
	public function handle(Event $event): void {
		if ($event instanceof RegisterMcpToolProvidersEvent === false) {
			return;
		}

		$event->registerProvider($this->provider);
	}//end handle()
}//end class
