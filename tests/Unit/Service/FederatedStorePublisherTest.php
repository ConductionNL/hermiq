<?php

/**
 * Unit tests for FederatedStorePublisher (agent-template-github-store).
 *
 * Mirrors OpenBuild's `GitHubPushServiceTest` (verified at HEAD in
 * `openbuild/tests/Unit/Service/GitHubPushServiceTest.php`): this service takes
 * no GitHub token — only a broker `credentialId` — so these tests lock the
 * no-token surface and the fail-closed guards. There is deliberately no
 * happy-path test here: `push()` resolves the broker through the container it
 * is constructed with, and these tests construct it without one, so every path
 * that reaches the broker fails closed — which is exactly the behaviour asserted
 * below. The wire surface (create-repo → set-topics →
 * blob/tree/commit → update-ref) is covered where it is actually exercisable:
 * against the live broker on the dev instance.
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
 * @spec openspec/changes/agent-template-github-store/specs/agent-template-github-store/spec.md#requirement-the-system-must-never-hold-or-log-the-github-token
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BrokerCredential;
use OCA\Hermiq\Service\FederatedStorePublisher;
use OCA\Hermiq\Service\GitHubRepoTarget;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Tests for {@see FederatedStorePublisher} — the no-token contract + fail-closed guards.
 */
final class FederatedStorePublisherTest extends TestCase {
	/**
	 * The core regression: NO method on this service may take a raw token.
	 *
	 * @return void
	 */
	public function testNoMethodAcceptsAToken(): void {
		$reflection = new ReflectionClass(FederatedStorePublisher::class);

		foreach ($reflection->getMethods() as $method) {
			foreach ($method->getParameters() as $parameter) {
				$name = strtolower($parameter->getName());
				self::assertNotSame(
					'pat',
					$name,
					$method->getName() . '() must NOT take a PAT — GitHub auth belongs to the broker'
				);
				self::assertStringNotContainsString(
					'token',
					$name,
					$method->getName() . '() must NOT take a token — GitHub auth belongs to the broker'
				);
			}
		}
	}//end testNoMethodAcceptsAToken()

	/**
	 * push() names a credential, not a secret — plus the credential owner for the
	 * broker's ownership guard.
	 *
	 * @return void
	 */
	public function testPushTakesACredentialIdAndAnActingUser(): void {
		$reflection = new ReflectionMethod(FederatedStorePublisher::class, 'push');
		$types = array_map(static fn ($p) => (string)$p->getType(), $reflection->getParameters());

		self::assertContains(BrokerCredential::class, $types, 'push() must take a broker credential reference');

		$credential = new ReflectionClass(BrokerCredential::class);
		self::assertTrue($credential->hasProperty('credentialId'), 'the credential reference holds the broker credential UUID');
		self::assertTrue(
			$credential->hasProperty('actingUserId'),
			'the credential reference holds the credential owner for the broker\'s ownership guard'
		);
	}//end testPushTakesACredentialIdAndAnActingUser()

	/**
	 * The service holds no HTTP client: every GitHub call goes through the broker.
	 *
	 * @return void
	 */
	public function testServiceHoldsNoHttpClient(): void {
		$reflection = new ReflectionClass(FederatedStorePublisher::class);

		foreach ($reflection->getConstructor()->getParameters() as $parameter) {
			$type = (string)$parameter->getType();
			self::assertStringNotContainsString(
				'IClientService',
				$type,
				'FederatedStorePublisher must not hold an HTTP client — every call goes through the broker'
			);
		}
	}//end testServiceHoldsNoHttpClient()

	/**
	 * Fail closed when the broker cannot serve the call: no fallback, no publish.
	 *
	 * OpenRegister IS on the unit-test autoloader, so `isBrokerAvailable()` is true
	 * here and `push()` gets as far as the first broker call — which has no container
	 * to resolve the broker from, this service having been built without one. It must
	 * throw rather than degrade to any token-bearing path.
	 *
	 * @return void
	 */
	public function testPushFailsClosedWhenTheBrokerCannotServeTheCall(): void {
		$service = new FederatedStorePublisher(logger: new NullLogger());

		$this->expectException(RuntimeException::class);

		$service->push(
			package: '{"name":"Demo"}',
			target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'),
			visibility: 'private',
			credential: new BrokerCredential(credentialId: 'cred-uuid', actingUserId: null)
		);
	}//end testPushFailsClosedWhenTheBrokerCannotServeTheCall()

	/**
	 * The broker-availability check is a real `class_exists` on OpenRegister's broker,
	 * so an instance without OpenRegister cannot reach the push path at all.
	 *
	 * @return void
	 */
	public function testBrokerAvailabilityIsCheckedAgainstOpenRegister(): void {
		$service = new FederatedStorePublisher(logger: new NullLogger());

		self::assertTrue(
			$service->isBrokerAvailable(),
			'OpenRegister is on the test autoloader, so the broker must resolve'
		);
	}//end testBrokerAvailabilityIsCheckedAgainstOpenRegister()

	/**
	 * An empty credential is refused before any broker call is attempted.
	 *
	 * @return void
	 */
	public function testPushRefusesAnEmptyCredential(): void {
		$service = new FederatedStorePublisher(logger: new NullLogger());

		$this->expectException(RuntimeException::class);

		$service->push(
			package: '{"name":"Demo"}',
			target: new GitHubRepoTarget(owner: 'acme', repo: 'demo'),
			visibility: 'private',
			credential: new BrokerCredential(credentialId: '', actingUserId: null)
		);
	}//end testPushRefusesAnEmptyCredential()

	/**
	 * An invalid owner/repo is refused before any broker call is attempted.
	 *
	 * @return void
	 */
	public function testPushRefusesInvalidRepo(): void {
		$service = new FederatedStorePublisher(logger: new NullLogger());

		$this->expectException(RuntimeException::class);

		$service->push(
			package: '{"name":"Demo"}',
			target: new GitHubRepoTarget(owner: '../evil', repo: 'demo'),
			visibility: 'private',
			credential: new BrokerCredential(credentialId: 'cred-uuid', actingUserId: null)
		);
	}//end testPushRefusesInvalidRepo()

	/**
	 * push() carries a `$kind` seam defaulting to `KIND_AGENT_TEMPLATE`
	 * (hermiq-github-store) — every existing caller that omits `$kind` gets
	 * EXACTLY the prior agent-template-only behaviour.
	 *
	 * @return void
	 */
	public function testPushKindParameterDefaultsToAgentTemplate(): void {
		$reflection = new ReflectionMethod(FederatedStorePublisher::class, 'push');
		$kind = null;
		foreach ($reflection->getParameters() as $parameter) {
			if ($parameter->getName() === 'kind') {
				$kind = $parameter;
			}
		}

		self::assertNotNull($kind, 'push() must carry a kind parameter (hermiq-github-store)');
		self::assertTrue($kind->isDefaultValueAvailable(), 'kind must default (regression-safe for every existing caller)');
		self::assertSame(expected: FederatedStorePublisher::KIND_AGENT_TEMPLATE, actual: $kind->getDefaultValue());
	}//end testPushKindParameterDefaultsToAgentTemplate()

	/**
	 * The two publish kinds are distinct, stable string constants
	 * (hermiq-github-store) — `FederatedStoreCatalog`'s matching
	 * constants must agree with these on the wire (kind-tagged cards / install
	 * dispatch).
	 *
	 * @return void
	 */
	public function testKindConstantsAreDistinctStrings(): void {
		self::assertSame(expected: 'agent-template', actual: FederatedStorePublisher::KIND_AGENT_TEMPLATE);
		self::assertSame(expected: 'skill', actual: FederatedStorePublisher::KIND_SKILL);
		self::assertNotSame(expected: FederatedStorePublisher::KIND_AGENT_TEMPLATE, actual: FederatedStorePublisher::KIND_SKILL);
	}//end testKindConstantsAreDistinctStrings()

	/**
	 * Passing `kind: KIND_SKILL` does not bypass the pre-broker guards — an
	 * invalid repo is still refused before any broker call, exactly as for the
	 * default agent-template kind (hermiq-github-store regression: the kind
	 * seam only changes topic/package-file selection, never the guard order).
	 *
	 * @return void
	 */
	public function testPushRefusesInvalidRepoForSkillKindToo(): void {
		$service = new FederatedStorePublisher(logger: new NullLogger());

		$this->expectException(RuntimeException::class);

		$service->push(
			package: "---\nname: Demo\n---\nBody.",
			target: new GitHubRepoTarget(owner: '../evil', repo: 'demo-skill'),
			visibility: 'private',
			credential: new BrokerCredential(credentialId: 'cred-uuid', actingUserId: null),
			kind: FederatedStorePublisher::KIND_SKILL
		);
	}//end testPushRefusesInvalidRepoForSkillKindToo()
}//end class
