<?php

/**
 * Golden tests for FederatedStorePublisher's three publish flows.
 *
 * Pins, for push(), pushUpdate() and publishBundle(), the complete sequence of
 * broker calls (credential, app, method, path, headers, raw body, acting user),
 * every log line, the result, and every refusal with its message — before the
 * flows are split into named steps over one run object. A scripted fake broker
 * answers each call; individual answers are overridden per case.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BrokerCredential;
use OCA\Hermiq\Service\FederatedStorePublisher;
use OCA\Hermiq\Service\GitHubRepoTarget;
use OCA\Hermiq\Tests\Unit\Support\GitHubBackedEngine;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Golden publish flows of FederatedStorePublisher.
 */
final class FederatedStorePublisherGoldenTest extends TestCase {

	/**
	 * Every broker call, in order.
	 *
	 * @var array<int, string>
	 */
	public array $calls = [];

	/**
	 * Every log line, in order.
	 *
	 * @var array<int, string>
	 */
	public array $logged = [];

	/**
	 * Answers by "METHOD path"; a Throwable is thrown, an array is the response.
	 *
	 * @var array<string, mixed>
	 */
	public array $answers = [];

	/**
	 * Whether the engine fails every publish.
	 *
	 * @var bool
	 */
	public bool $failEngine = false;

	/**
	 * The engine the last built service commits through.
	 *
	 * @var GitHubBackedEngine
	 */
	public GitHubBackedEngine $engine;

	/**
	 * Reset the fake GitHub: `acme/demo` does not exist.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->calls = [];
		$this->logged = [];
		$this->failEngine = false;
		$this->answers = [
			'GET /repos/acme/demo' => ['status' => 404, 'body' => '{"message":"Not Found"}'],
			'POST /orgs/acme/repos' => ['status' => 201, 'body' => '{"default_branch":"trunk","html_url":"https://github.com/acme/demo-html"}'],
			'GET /repos/acme/demo/topics' => ['status' => 200, 'body' => '{"names":["openbuild-app","","hermiq-skill"]}'],
			'PUT /repos/acme/demo/topics' => ['status' => 200, 'body' => '{}'],
		];
	}//end setUp()

	/**
	 * Answer one broker call from the fake GitHub, recording it.
	 *
	 * @param array<int, mixed> $args The request arguments.
	 *
	 * @return mixed The response.
	 */
	public function answer(array $args): mixed {
		[$credentialId, $appId, $method, $path, $headers, $body, $actingUserId] = $args;
		$this->calls[] = implode(
			' | ',
			[$credentialId, $appId, $method, $path, json_encode($headers), var_export($body, true), var_export($actingUserId, true)]
		);
		$answer = $this->answers[$method . ' ' . $path] ?? ['status' => 500, 'body' => ''];
		if ($answer instanceof \Throwable) {
			throw $answer;
		}

		return $answer;
	}//end answer()

	/**
	 * The service over the fake broker.
	 *
	 * @return FederatedStorePublisher
	 */
	private function service(): FederatedStorePublisher {
		$test = $this;
		$broker = new class($test) extends CredentialBrokerService {
			/**
			 * @param FederatedStorePublisherGoldenTest $test The fake GitHub.
			 */
			public function __construct(private readonly FederatedStorePublisherGoldenTest $test) {
			}

			/**
			 * Record and answer.
			 *
			 * @param string $credentialId The credential.
			 * @param string $appId The app.
			 * @param string $method The method.
			 * @param string $path The path.
			 * @param array $headers The headers.
			 * @param string|null $body The body.
			 * @param string|null $actingUserId The acting user.
			 *
			 * @return array The response.
			 */
			public function request(
				string $credentialId,
				string $appId,
				string $method,
				string $path,
				array $headers = [],
				?string $body = null,
				?string $actingUserId = null,
			): array {
				return $this->test->answer([$credentialId, $appId, $method, $path, $headers, $body, $actingUserId]);
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		$logger = $this->createMock(LoggerInterface::class);
		foreach (['info', 'warning', 'error', 'debug'] as $level) {
			$logger->method($level)->willReturnCallback(
				function (string $message, array $context = []) use ($level): void {
					$this->logged[] = $level . ': ' . $message . ($context === [] ? '' : ' ' . json_encode($context));
				}
			);
		}

		// The commit is the engine's; the broker serves hermiq's own repository calls.
		$this->engine = new GitHubBackedEngine();
		if ($this->failEngine === true) {
			$this->engine->commitSha = null;
		}

		return new FederatedStorePublisher(logger: $logger, container: $this->engine->container(inner: $container));
	}//end service()

	/**
	 * One recorded call line.
	 *
	 * @param string $method The method.
	 * @param string $path The path.
	 * @param array<string, mixed>|null $body The decoded body.
	 *
	 * @return string The line.
	 */
	private function call(string $method, string $path, ?array $body = null): string {
		$encoded = $body === null ? null : (string)json_encode($body);
		return implode(
			' | ',
			[
				'cred-1',
				'hermiq',
				$method,
				$path,
				'{"Accept":"application\/vnd.github+json","Content-Type":"application\/json"}',
				var_export($encoded, true),
				"'alice'"
			]
		);
	}//end call()




	/**
	 * Every engine publish as `[repo, branch, private, message, files, credential, app, acting user]`.
	 *
	 * @return array<int, array<int, mixed>>
	 */
	private function publishes(): array {
		return array_map(
			static fn ($request): array => [
				$request->target->repo,
				$request->target->branch,
				$request->target->private,
				$request->message,
				$request->files,
				$request->credentialId,
				$request->identity?->appId,
				$request->identity?->actingUserId,
			],
			$this->engine->publishes
		);
	}//end publishes()

	/**
	 * The refusal message of $publish, or null.
	 *
	 * @param callable $publish The call.
	 *
	 * @return string|null
	 */
	private function refusal(callable $publish): ?string {
		try {
			$publish();
		} catch (RuntimeException $e) {
			return $e->getMessage();
		}

		return null;
	}//end refusal()

	/**
	 * A skill push: create, topics, then one engine commit with the package and the valid auxiliary files.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function testPushOfASkill(): void {
		$result = $this->service()->push(
			package: 'PKG',
			target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'),
			visibility: 'public',
			credential: new BrokerCredential(credentialId: 'cred-1', actingUserId: 'alice'),
			kind: FederatedStorePublisher::KIND_SKILL,
			auxFiles: [
				'x',
				['name' => ''],
				['name' => '../up', 'content' => 'no'],
				['name' => 'learnings.md', 'content' => 'L'],
				['name' => 'docs/a.md']
			]
		);

		$this->assertSame(expected: ['repoUrl' => 'https://github.com/acme/demo-html', 'commitSha' => 'engine-commit-sha'], actual: $result);
		$this->assertSame(
			expected: [
				$this->call(method: 'GET', path: '/repos/acme/demo'),
				$this->call(
					method: 'POST',
					path: '/orgs/acme/repos',
					body: [
						'name' => 'demo',
						'private' => false,
						'auto_init' => true,
						'description' => 'Published from Hermiq — a portable Hermiq agent skill.'
					]
				),
				$this->call(method: 'GET', path: '/repos/acme/demo/topics'),
				$this->call(method: 'PUT', path: '/repos/acme/demo/topics', body: ['names' => ['hermiq-skill', 'openbuild-app']]),
			],
			actual: $this->calls
		);
		$this->assertSame(
			expected: [[
				'acme/demo',
				'trunk',
				false,
				'chore: publish agent skill from Hermiq',
				['hermiq-skill.md' => 'PKG', 'learnings.md' => 'L', 'docs/a.md' => ''],
				'cred-1',
				'hermiq',
				'alice',
			]],
			actual: $this->publishes()
		);
		$this->assertSame(
			expected: ['info: Hermiq GitHub publish: creating repository {"owner":"acme","repo":"demo","kind":"skill"}'],
			actual: $this->logged
		);
	}//end testPushOfASkill()

	/**
	 * An agent-template push with defaults: private, the template's package file and messages, default URL and branch.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function testPushOfATemplateWithDefaults(): void {
		$this->answers['POST /orgs/acme/repos'] = ['status' => 201, 'body' => '{}'];
		$this->answers['GET /repos/acme/demo/topics'] = ['status' => 404, 'body' => ''];
		$this->answers['PUT /repos/acme/demo/topics'] = ['status' => 422, 'body' => ''];
		$result = $this->service()->push(
			package: '{}',
			target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'),
			visibility: 'private',
			credential: new BrokerCredential(credentialId: 'cred-1', actingUserId: 'alice')
		);

		$this->assertSame(expected: ['repoUrl' => 'https://github.com/acme/demo', 'commitSha' => 'engine-commit-sha'], actual: $result);
		$this->assertSame(
			expected: $this->call(
				method: 'POST',
				path: '/orgs/acme/repos',
				body: [
					'name' => 'demo',
					'private' => true,
					'auto_init' => true,
					'description' => 'Published from Hermiq — a portable Hermiq agent template.'
				]
			),
			actual: $this->calls[1]
		);
		$this->assertSame(
			expected: $this->call(method: 'PUT', path: '/repos/acme/demo/topics', body: ['names' => ['hermiq-agent-template']]),
			actual: $this->calls[3]
		);
		$this->assertCount(expectedCount: 4, haystack: $this->calls);
		$this->assertSame(
			expected: [
				[
					'acme/demo',
					'main',
					true,
					'chore: publish agent template from Hermiq',
					['hermiq-agent-template.json' => '{}'],
					'cred-1',
					'hermiq',
					'alice'
				]
			],
			actual: $this->publishes()
		);
		$this->assertSame(
			expected: ['info: Hermiq GitHub publish: creating repository {"owner":"acme","repo":"demo","kind":"agent-template"}'],
			actual: $this->logged
		);
	}//end testPushOfATemplateWithDefaults()

	/**
	 * Every way a push is refused, with its message, its log lines and the calls it made.
	 *
	 * @return void
	 */
	public function testPushRefusals(): void {
		$push = fn (string $credential = 'cred-1', string $owner = 'acme') => fn () => $this->service()->push(
			package: '{}', target: new GitHubRepoTarget(owner: $owner, repo: 'demo'), visibility: 'private', credential: new BrokerCredential(credentialId: $credential, actingUserId: 'alice')
		);

		$this->assertSame(expected: 'GitHub publish requires a broker credential.', actual: $this->refusal(publish: $push(credential: '')));
		$this->assertSame(expected: [], actual: $this->calls);
		$this->assertSame(
			expected: 'GitHub publish requires a valid owner and repository name.',
			actual: $this->refusal(publish: $push(owner: 'ac me'))
		);
		$this->assertSame(expected: [], actual: $this->calls);

		$cases = [
			'exists' => [['GET /repos/acme/demo' => ['status' => 200, 'body' => '{}']], 'Repository acme/demo already exists', 1, []],
			'create fails' => [
				['POST /orgs/acme/repos' => ['status' => 403, 'body' => '']],
				'GitHub create-repo failed.',
				2,
				['warning: Hermiq GitHub template publish: POST /orgs/acme/repos returned HTTP 403']
			],
			'engine fails' => [[
				'__engine' => true
			], 'GitHub publish: OpenRegister\'s federated config engine did not commit; nothing was published.', 4, [
				'warning: [FederatedPackagePublish] engine commit failed, nothing was published: engine publish failed'
			]],
		];
		foreach ($cases as $name => [$answers, $message, $callCount, $warnings]) {
			$this->setUp();
			if (isset($answers['__engine']) === true) {
				$this->failEngine = true;
				$answers = [];
			}

			$this->answers = array_merge($this->answers, $answers);
			$this->assertSame(expected: $message, actual: $this->refusal(publish: $push()), message: $name);
			$this->assertCount(expectedCount: $callCount, haystack: $this->calls, message: $name);
			$this->assertSame(
				expected: array_merge(
					['info: Hermiq GitHub publish: creating repository {"owner":"acme","repo":"demo","kind":"agent-template"}'],
					$warnings
				),
				actual: $this->logged,
				message: $name
			);
		}
	}//end testPushRefusals()

	/**
	 * A republish reads the existing repository, then commits onto its default branch through the engine; a vanished one is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function testRepublish(): void {
		$this->answers['GET /repos/acme/demo'] = ['status' => 200, 'body' => '{"default_branch":"trunk"}'];
		$result = $this->service()->pushUpdate(
			package: 'PKG',
			target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'),
			credential: new BrokerCredential(credentialId: 'cred-1', actingUserId: 'alice'),
			auxFiles: [['name' => 'learnings.md', 'content' => 'L']]
		);
		$this->assertSame(expected: ['repoUrl' => 'https://github.com/acme/demo', 'commitSha' => 'engine-commit-sha'], actual: $result);
		$this->assertSame(expected: [$this->call(method: 'GET', path: '/repos/acme/demo')], actual: $this->calls);
		$this->assertSame(
			expected: [
				[
					'acme/demo',
					'trunk',
					true,
					'chore: publish agent skill from Hermiq',
					['hermiq-skill.md' => 'PKG', 'learnings.md' => 'L'],
					'cred-1',
					'hermiq',
					'alice'
				]
			],
			actual: $this->publishes()
		);
		$this->assertSame(
			expected: ['info: Hermiq GitHub republish: updating repository {"owner":"acme","repo":"demo","kind":"skill"}'],
			actual: $this->logged
		);

		$this->setUp();
		$this->assertSame(
			expected: 'Repository acme/demo does not exist — cannot republish.',
			actual: $this->refusal(
				publish: fn () => $this->service()->pushUpdate(
					package: 'P',
					target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'),
					credential: new BrokerCredential(credentialId: 'cred-1', actingUserId: 'alice')
				)
			)
		);
		$this->assertSame(
			expected: [
				'info: Hermiq GitHub republish: updating repository {"owner":"acme","repo":"demo","kind":"skill"}',
				'warning: Hermiq GitHub template publish: GET /repos/acme/demo returned HTTP 404'
			],
			actual: $this->logged
		);

		$this->setUp();
		$this->assertSame(
			expected: 'GitHub republish requires a broker credential.',
			actual: $this->refusal(publish: fn () => $this->service()->pushUpdate(package: 'P', target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'), credential: new BrokerCredential(credentialId: '', actingUserId: null)))
		);
		$this->assertSame(
			expected: 'GitHub republish requires a valid owner and repository name.',
			actual: $this->refusal(publish: fn () => $this->service()->pushUpdate(package: 'P', target: new GitHubRepoTarget(owner: 'acme', repo: ''), credential: new BrokerCredential(credentialId: 'c', actingUserId: null)))
		);
		$failed = $this->refusal(publish: function () {
			$this->answers['GET /repos/acme/demo'] = ['status' => 200, 'body' => '{}'];
			$this->failEngine = true;
			$this->service()->pushUpdate(package: 'P', target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'), credential: new BrokerCredential(credentialId: 'cred-1', actingUserId: 'alice'));
		});
		$this->assertSame(expected: 'GitHub publish: OpenRegister\'s federated config engine did not commit; nothing was published.', actual: $failed);
	}//end testRepublish()

	/**
	 * A bundle into an absent repository creates it; into a present one updates it; both merge topics.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function testBundlePublish(): void {
		$files = ['hermiq-skills.json' => '{}', '' => 'empty', '../x' => 'up', 'skills/a/SKILL.md' => 7];
		$result = $this->service()->publishBundle(
			files: $files,
			owner: 'acme',
			repo: 'demo',
			visibility: 'private',
			credentialId: 'cred-1',
			actingUserId: 'alice'
		);
		$this->assertSame(
			expected: ['repoUrl' => 'https://github.com/acme/demo-html', 'commitSha' => 'engine-commit-sha', 'created' => true],
			actual: $result
		);
		$this->assertSame(
			expected: [
				$this->call(method: 'GET', path: '/repos/acme/demo'),
				$this->call(
					method: 'POST',
					path: '/orgs/acme/repos',
					body: [
						'name' => 'demo',
						'private' => true,
						'auto_init' => true,
						'description' => 'Published from Hermiq — a portable Hermiq agent template.'
					]
				),
				$this->call(method: 'GET', path: '/repos/acme/demo/topics'),
				$this->call(
					method: 'PUT',
					path: '/repos/acme/demo/topics',
					body: ['names' => ['hermiq-skill', 'hermiq-skill-bundle', 'openbuild-app']]
				),
			],
			actual: $this->calls
		);
		$this->assertSame(
			expected: [
				[
					'acme/demo',
					'trunk',
					true,
					'chore: publish agent skill bundle from Hermiq',
					['hermiq-skills.json' => '{}', 'skills/a/SKILL.md' => '7'],
					'cred-1',
					'hermiq',
					'alice'
				]
			],
			actual: $this->publishes()
		);
		$this->assertSame(
			expected: [
				'warning: Hermiq bundle publish: skipped unsafe path. {"path":""}',
				'warning: Hermiq bundle publish: skipped unsafe path. {"path":"..\/x"}',
				'info: Hermiq GitHub bundle publish complete {"owner":"acme","repo":"demo","created":true,"entries":4}',
			],
			actual: array_values(array_filter($this->logged, static fn (string $l): bool => str_contains($l, 'bundle')))
		);

		$this->setUp();
		$this->answers['GET /repos/acme/demo'] = ['status' => 200, 'body' => '{"html_url":"https://github.com/acme/x"}'];
		$result = $this->service()->publishBundle(
			files: ['a.md' => 'a'],
			owner: 'acme',
			repo: 'demo',
			visibility: 'public',
			credentialId: 'cred-1',
			actingUserId: 'alice'
		);
		$this->assertSame(
			expected: ['repoUrl' => 'https://github.com/acme/x', 'commitSha' => 'engine-commit-sha', 'created' => false],
			actual: $result
		);
		$this->assertSame(expected: $this->call(method: 'GET', path: '/repos/acme/demo/topics'), actual: $this->calls[1]);
		$this->assertSame(expected: 'main', actual: $this->publishes()[0][1]);
		$this->assertSame(
			expected: ['info: Hermiq GitHub bundle publish complete {"owner":"acme","repo":"demo","created":false,"entries":1}'],
			actual: $this->logged
		);
	}//end testBundlePublish()

	/**
	 * Every way a bundle publish is refused.
	 *
	 * @return void
	 */
	public function testBundleRefusals(): void {
		$bundle = fn (array $files, string $credential = 'cred-1', string $repo = 'demo') => fn () => $this->service()->publishBundle(
			files: $files, owner: 'acme', repo: $repo, visibility: 'private', credentialId: $credential, actingUserId: 'alice'
		);
		$this->assertSame(
			expected: 'GitHub bundle publish requires a broker credential.',
			actual: $this->refusal(publish: $bundle(['a' => 'a'], credential: ''))
		);
		$this->assertSame(
			expected: 'GitHub bundle publish requires a valid owner and repository name.',
			actual: $this->refusal(publish: $bundle(['a' => 'a'], repo: 'x/y'))
		);
		$this->assertSame(expected: 'GitHub bundle publish requires a non-empty tree.', actual: $this->refusal(publish: $bundle([])));
		$this->assertSame(expected: [], actual: $this->calls);

		$this->assertSame(
			expected: 'GitHub bundle publish: no publishable entries after path validation.',
			actual: $this->refusal(publish: $bundle(['/abs' => 'a']))
		);
		$this->assertCount(expectedCount: 4, haystack: $this->calls);
		$this->assertSame(expected: [], actual: $this->engine->publishes);

		$this->setUp();
		$this->failEngine = true;
		$this->assertSame(
			expected: 'GitHub publish: OpenRegister\'s federated config engine did not commit; nothing was published.',
			actual: $this->refusal(publish: $bundle(['a.md' => 'a']))
		);

		$this->setUp();
		$this->answers['GET /repos/acme/demo'] = new RuntimeException('down');
		$this->answers['POST /orgs/acme/repos'] = ['status' => 422, 'body' => ''];
		$this->assertSame(expected: 'GitHub create-repo failed.', actual: $this->refusal(publish: $bundle(['a.md' => 'a'])));
		$this->assertSame(expected: ['warning: Hermiq GitHub template publish: POST /orgs/acme/repos returned HTTP 422'], actual: $this->logged);
	}//end testBundleRefusals()
}//end class
