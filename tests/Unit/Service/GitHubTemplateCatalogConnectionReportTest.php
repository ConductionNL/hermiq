<?php

/**
 * The store search and the throttled report it sends to integriq.
 *
 * A store search is the one moment hermiq meets GitHub. The report must say
 * what GitHub answered: a rate limit is Limited, no answer is Error. A cached
 * search met nothing, so it must report nothing, and the search itself must
 * answer exactly as it would without the report.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-connections/spec.md#requirement-hermiq-reports-what-only-it-can-observe-req-hermiq-conn-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\Connection\ConnectionReporter;
use OCA\Hermiq\Service\FederatedStoreCatalog;
use OCA\Hermiq\Tests\Unit\Support\GitHubBackedEngine;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Unit tests for the store search connection report.
 */
#[CoversClass(\OCA\Hermiq\Service\FederatedStoreCatalog::class)]
#[UsesClass(\OCA\Hermiq\Service\GitHubCatalogPayload::class)]
#[UsesClass(\OCA\Hermiq\Service\SkillSerializer::class)]
#[UsesClass(\OCA\Hermiq\Service\CatalogCaller::class)]
#[UsesClass(\OCA\Hermiq\Service\CatalogSearch::class)]
#[UsesClass(\OCA\Hermiq\Service\FederatedCatalogRead::class)]
#[UsesClass(\OCA\Hermiq\Service\FederatedCatalogSearch::class)]
#[UsesClass(\OCA\Hermiq\Service\FederatedEngineLocator::class)]
class GitHubTemplateCatalogConnectionReportTest extends TestCase {

	/**
	 * Every throttled report sent, as [key, status, message].
	 *
	 * @var array<int, array{0: string, 1: string, 2: string}>
	 */
	private array $reports = [];

	/**
	 * The service over a client whose search GET answers as given.
	 *
	 * @param IResponse|RuntimeException $answer The response, or an exception the GET throws.
	 * @param ICacheFactory|null         $cache  A cache factory, or null for none.
	 *
	 * @return FederatedStoreCatalog
	 */
	private function service(IResponse|RuntimeException $answer, ?ICacheFactory $cache = null): FederatedStoreCatalog {
		$client = $this->createMock(originalClassName: IClient::class);
		if ($answer instanceof RuntimeException) {
			$client->method('get')->willThrowException($answer);
		} else {
			$client->method('get')->willReturn($answer);
		}

		$clientService = $this->createMock(originalClassName: IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		if ($cache === null) {
			$cache = $this->createMock(originalClassName: ICacheFactory::class);
			$cache->method('isAvailable')->willReturn(false);
		}

		$reporter = $this->getMockBuilder(className: ConnectionReporter::class)
			->disableOriginalConstructor()
			->onlyMethods(['reportThrottled'])
			->getMock();
		$reporter->method('reportThrottled')->willReturnCallback(
			function (string $key, string $status, string $message = ''): bool {
				$this->reports[] = [$key, $status, $message];
				return true;
			}
		);

		return new FederatedStoreCatalog(
			cacheFactory: $cache,
			logger: new NullLogger(),
			container: (new GitHubBackedEngine(clientService: $clientService))->container(),
			connectionReporter: $reporter,
		);
	}//end service()

	/**
	 * A response with the given status and body.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $body   The body.
	 *
	 * @return IResponse
	 */
	private function response(int $status, string $body = '{"items":[]}'): IResponse {
		$response = $this->createMock(originalClassName: IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}//end response()

	/**
	 * An anonymous answer reports configured and says no credential was used.
	 *
	 * @return void
	 */
	public function testAnAnsweredSearchReportsConfigured(): void {
		$result = $this->service(answer: $this->response(status: 200))->search(query: 'briefing', actingUserId: 'alice');

		$this->assertSame(expected: FederatedStoreCatalog::OUTCOME_OK, actual: $result['outcome']);
		$this->assertCount(expectedCount: 1, haystack: $this->reports);
		$this->assertSame(expected: ['github-templates', 'configured'], actual: array_slice($this->reports[0], 0, 2));
		$this->assertStringContainsString(needle: 'without a credential', haystack: $this->reports[0][2]);
	}//end testAnAnsweredSearchReportsConfigured()

	/**
	 * A rate limit reads Limited and points at the credentials section.
	 *
	 * @return void
	 */
	public function testARateLimitReportsLimited(): void {
		$result = $this->service(answer: $this->response(status: 403))->search(query: null, actingUserId: 'alice');

		$this->assertSame(expected: FederatedStoreCatalog::OUTCOME_RATE_LIMITED, actual: $result['outcome']);
		$this->assertSame(expected: ['github-templates', 'limited'], actual: array_slice($this->reports[0], 0, 2));
		$this->assertStringContainsString(needle: 'Organisation credentials', haystack: $this->reports[0][2]);
	}//end testARateLimitReportsLimited()

	/**
	 * A server error reads Error and names the status.
	 *
	 * @return void
	 */
	public function testAServerErrorReportsAnError(): void {
		$result = $this->service(answer: $this->response(status: 502, body: ''))->search(query: null, actingUserId: 'alice');

		$this->assertSame(expected: FederatedStoreCatalog::OUTCOME_UNREACHABLE, actual: $result['outcome']);
		$this->assertSame(expected: ['github-templates', 'error'], actual: array_slice($this->reports[0], 0, 2));
		$this->assertStringContainsString(needle: 'HTTP 502', haystack: $this->reports[0][2]);
	}//end testAServerErrorReportsAnError()

	/**
	 * No answer at all reads Error.
	 *
	 * @return void
	 */
	public function testNoAnswerReportsAnError(): void {
		$this->service(answer: new RuntimeException('cURL error 6: could not resolve host'))->search(query: null, actingUserId: 'alice');

		$this->assertSame(expected: ['github-templates', 'error'], actual: array_slice($this->reports[0], 0, 2));
		$this->assertStringContainsString(needle: 'could not be reached', haystack: $this->reports[0][2]);
	}//end testNoAnswerReportsAnError()

	/**
	 * A cached search met nothing, so it reports nothing.
	 *
	 * @return void
	 */
	public function testACachedSearchReportsNothing(): void {
		$cached = [
			'outcome' => FederatedStoreCatalog::OUTCOME_OK,
			'cards' => [],
			'brokerUsed' => false,
			'rateLimited' => false,
		];
		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('get')->willReturn($cached);
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($cache);

		$result = $this->service(answer: new RuntimeException('must not be called'), cache: $factory)->search(query: null, actingUserId: 'alice');

		$this->assertSame(expected: $cached, actual: $result);
		$this->assertSame(expected: [], actual: $this->reports);
	}//end testACachedSearchReportsNothing()

	/**
	 * An answer met with a credential says so; a bundle fetch for an invalid
	 * repository name asks GitHub nothing.
	 *
	 * @return void
	 */
	public function testACredentialedAnswerSaysSoAndAnInvalidBundleIsNotFetched(): void {
		$service = $this->service(answer: $this->response(status: 200));

		$result = $service->search(query: 'briefing', actingUserId: 'alice', credentialId: 'cred-1');

		$this->assertSame(expected: FederatedStoreCatalog::OUTCOME_OK, actual: $result['outcome']);
		$this->assertSame(expected: ['github-templates', 'configured', 'GitHub answered the last store search with a credential.'], actual: $this->reports[0]);
		$this->assertNull($service->fetchBundle(owner: 'not a valid owner!', repo: 'repo', ref: null, actingUserId: 'alice'));
		$this->assertNull($service->fetchBundle(owner: 'owner', repo: 'repo', ref: 'main; rm -rf', actingUserId: 'alice'));
	}//end testACredentialedAnswerSaysSoAndAnInvalidBundleIsNotFetched()
}//end class
