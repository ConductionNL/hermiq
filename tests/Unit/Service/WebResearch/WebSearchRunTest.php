<?php

/**
 * Unit tests for WebSearchRun.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\WebResearch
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
 * @spec openspec/specs/web-research-tool/spec.md#scenario-an-admin-configures-a-self-hosted-searxng-instance
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\WebResearch;

use OCA\Hermiq\Service\WebResearch\WebSearchRun;
use PHPUnit\Framework\TestCase;

/**
 * What a search run takes from the admin's web-research settings.
 *
 * @spec openspec/specs/web-research-tool/spec.md#scenario-an-admin-configures-a-self-hosted-searxng-instance
 */
final class WebSearchRunTest extends TestCase {

	/**
	 * The provider and the trimmed endpoint come from the settings, the query is kept as given.
	 *
	 * @return void
	 */
	public function testTheRunReadsTheProviderAndTrimsTheEndpoint(): void {
		$config = ['searchProvider' => 'searxng', 'searchEndpoint' => "  https://search.example.org/ \n"];

		$run = new WebSearchRun(query: 'open source agents', config: $config);

		$this->assertSame(expected: 'searxng', actual: $run->provider);
		$this->assertSame(expected: 'https://search.example.org/', actual: $run->endpoint);
		$this->assertSame(expected: 'open source agents', actual: $run->query);
		$this->assertSame(expected: $config, actual: $run->config);
	}//end testTheRunReadsTheProviderAndTrimsTheEndpoint()

	/**
	 * Empty settings give empty strings, and a new run has no acting user and no request URL yet.
	 *
	 * @return void
	 */
	public function testEmptySettingsGiveEmptyValuesAndTheRunStartsUnaddressed(): void {
		$run = new WebSearchRun(query: 'q', config: ['searchProvider' => '', 'searchEndpoint' => '   ']);

		$this->assertSame(expected: '', actual: $run->provider);
		$this->assertSame(expected: '', actual: $run->endpoint);
		$this->assertNull(actual: $run->actingUserId);
		$this->assertSame(expected: '', actual: $run->requestUrl);
	}//end testEmptySettingsGiveEmptyValuesAndTheRunStartsUnaddressed()

	/**
	 * The acting user and the request URL can be set once the broker call is prepared.
	 *
	 * @return void
	 */
	public function testTheActingUserAndRequestUrlCanBeFilledIn(): void {
		$run = new WebSearchRun(query: 'q', config: ['searchProvider' => 'generic-json', 'searchEndpoint' => 'https://x.example']);
		$run->actingUserId = 'alice';
		$run->requestUrl = 'https://x.example?q=q';

		$this->assertSame(expected: 'alice', actual: $run->actingUserId);
		$this->assertSame(expected: 'https://x.example?q=q', actual: $run->requestUrl);
	}//end testTheActingUserAndRequestUrlCanBeFilledIn()
}//end class
