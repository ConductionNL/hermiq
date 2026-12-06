<?php

/**
 * Wire-level tests for FederatedStoreCatalog.
 *
 * These pin what the store's read path does on the wire today, and in particular
 * the behaviours OpenRegister's FederatedConfigService does not carry yet: the
 * free-text term sent to GitHub's search, the broker app id and acting user with
 * the anonymous fallback when the broker refuses, auxiliary files fetched beside
 * a skill package, and agent definitions kept from a bundle archive (#341).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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
 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/specs/agent-template-github-store/spec.md#requirement-the-store-must-keep-its-github-wire-behaviour-until-the-shared-engine-carries-it
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\FederatedStoreCatalog;
use OCA\Hermiq\Tests\Unit\Support\GitHubBackedEngine;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Tests for {@see FederatedStoreCatalog} against a fake GitHub.
 */
final class FederatedStoreCatalogWireTest extends TestCase {
	/**
	 * The engine the last built service searches through.
	 *
	 * @var GitHubBackedEngine
	 */
	private GitHubBackedEngine $engine;

	/**
	 * Every anonymous URL requested in the current test, in order.
	 *
	 * @var array<int, string>
	 */
	private array $urls = [];

	/**
	 * Reset the request log between tests.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->urls = [];
	}//end setUp()

	/**
	 * The free-text term goes to the federated config engine's search next to the
	 * kind's bare topic, as hermiq: the store makes no search request of its own.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function testSearchSendsTheFreeTextTermToTheEngine(): void {
		$service = $this->service(routes: ['/search/repositories' => ['status' => 200, 'body' => '{"items":[]}']]);

		$service->search(query: 'meeting notes', actingUserId: 'alice', kind: FederatedStoreCatalog::KIND_SKILL);

		self::assertCount(expectedCount: 1, haystack: $this->engine->calls);
		[$topic, $term, , $identity] = $this->engine->calls[0];
		self::assertSame(expected: 'hermiq-skill', actual: $topic);
		self::assertSame(expected: 'meeting notes', actual: $term);
		self::assertSame(expected: 'hermiq', actual: $identity?->appId);
		self::assertSame(expected: 'alice', actual: $identity?->actingUserId);
	}//end testSearchSendsTheFreeTextTermToTheEngine()

	/**
	 * A package read hands the engine hermiq's app id, the acting user and the
	 * credential, and makes no GitHub call of its own: brokering, and the anonymous
	 * fallback when the broker refuses, are the engine's.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function testAPackageReadNamesHermiqTheActingUserAndTheCredentialToTheEngine(): void {
		$service = $this->service(routes: ['/contents/hermiq-agent-template.json' => $this->contents(text: '{"name":"Demo"}')]);

		$package = $service->fetchTemplateFile(owner: 'acme', repo: 'demo', ref: 'v1', actingUserId: 'alice', credentialId: 'cred-uuid');

		self::assertSame(expected: '{"name":"Demo"}', actual: $package);
		self::assertSame(expected: [['acme/demo', 'v1', ['hermiq-agent-template.json'], 'cred-uuid']], actual: $this->engine->reads);
		self::assertSame(expected: 'hermiq', actual: $this->engine->identities[0]?->appId);
		self::assertSame(expected: 'alice', actual: $this->engine->identities[0]?->actingUserId);
		self::assertSame(
			expected: ['https://api.github.com/repos/acme/demo/contents/hermiq-agent-template.json?ref=v1'],
			actual: $this->urls,
			message: 'Only the engine read GitHub.'
		);
	}//end testAPackageReadNamesHermiqTheActingUserAndTheCredentialToTheEngine()

	/**
	 * A skill install fetches every blob beside the package file, and never the package twice.
	 *
	 * @return void
	 */
	public function testAuxiliaryFilesAreEveryBlobExceptThePackage(): void {
		$tree = [
			'tree' => [
				['type' => 'blob', 'path' => 'hermiq-skill.md'],
				['type' => 'tree', 'path' => 'references'],
				['type' => 'blob', 'path' => 'references/steps.md'],
			],
		];
		$service = $this->service(
			routes: [
				'/git/trees/HEAD' => ['status' => 200, 'body' => (string)json_encode($tree)],
				'/contents/references/steps.md' => $this->contents(text: 'steps'),
				'/contents/hermiq-skill.md' => $this->contents(text: 'the package itself'),
			]
		);

		$files = $service->fetchAuxFiles(
			kind: FederatedStoreCatalog::KIND_SKILL,
			owner: 'acme',
			repo: 'demo',
			ref: null,
			actingUserId: 'alice'
		);

		self::assertSame(expected: [['name' => 'references/steps.md', 'content' => 'steps']], actual: $files);
	}//end testAuxiliaryFilesAreEveryBlobExceptThePackage()

	/**
	 * A bundle read through the engine keeps its manifest, skills and agent
	 * definitions (#341), asks only for those paths, and names hermiq's caller.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function testABundleKeepsItsAgentDefinitions(): void {
		$tree = ['tree' => array_map(
			static fn (string $path): array => ['type' => 'blob', 'path' => $path],
			['hermiq-skills.json', 'skills/a/SKILL.md', 'agents/triage.json', 'README.md']
		)];
		$service = $this->service(
			routes: [
				'/git/trees/' => ['status' => 200, 'body' => (string)json_encode($tree)],
				'/contents/hermiq-skills.json' => $this->contents(text: '{"format":"1.1"}'),
				'/contents/skills/a/SKILL.md' => $this->contents(text: 'a'),
				'/contents/agents/triage.json' => $this->contents(text: '{"name":"Triage"}'),
			]
		);

		$bundle = $service->fetchBundle(owner: 'acme', repo: 'demo', ref: null, actingUserId: 'alice');

		self::assertNotNull(actual: $bundle);
		self::assertSame(expected: ['hermiq-skills.json', 'skills/a/SKILL.md', 'agents/triage.json'], actual: array_keys($bundle['files']));
		self::assertCount(expectedCount: 1, haystack: $this->engine->reads);
		self::assertSame(expected: ['acme/demo', null, ['hermiq-skills.json', 'skills/', 'agents/'], null], actual: $this->engine->reads[0]);
	}//end testABundleKeepsItsAgentDefinitions()

	/**
	 * Build the service over a fake anonymous GitHub.
	 *
	 * @param array<string, array{status: int, body: string}> $routes URL substring to response.
	 * @param ContainerInterface|null $container The container the broker comes from.
	 *
	 * @return FederatedStoreCatalog The service under test.
	 */
	private function service(
		array $routes,
		?ContainerInterface $container = null,
	): FederatedStoreCatalog {
		$client = $this->createMock(originalClassName: IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $url) use ($routes): IResponse {
				$this->urls[] = $url;
				$answer = ['status' => 404, 'body' => '{"message":"Not Found"}'];
				foreach ($routes as $needle => $response) {
					if (str_contains($url, $needle) === true) {
						$answer = $response;
						break;
					}
				}

				$response = $this->createMock(originalClassName: IResponse::class);
				$response->method('getStatusCode')->willReturn($answer['status']);
				$response->method('getBody')->willReturn($answer['body']);
				return $response;
			}
		);

		$clientService = $this->createMock(originalClassName: IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$cacheFactory = $this->createMock(originalClassName: ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(false);

		// A search runs only through the engine, which reads this fake GitHub's search.
		$this->engine = new GitHubBackedEngine(clientService: $clientService);

		return new FederatedStoreCatalog(
			cacheFactory: $cacheFactory,
			logger: new NullLogger(),
			container: $this->engine->container(inner: $container),
		);
	}//end service()

	/**
	 * A contents-API response carrying base64 text.
	 *
	 * @param string $text The file text.
	 *
	 * @return array{status: int, body: string} The response.
	 */
	private function contents(string $text): array {
		return ['status' => 200, 'body' => (string)json_encode(['content' => base64_encode($text), 'encoding' => 'base64'])];
	}//end contents()
}//end class
