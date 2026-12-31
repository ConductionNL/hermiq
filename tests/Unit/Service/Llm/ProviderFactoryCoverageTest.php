<?php

/**
 * Coverage tests for ProviderFactory: the injected Nextcloud client, a fallback hop's
 * provider override, an unconfigured provider, the policy-backed defaults, and the
 * Responses API transport failures.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use LLPhant\Chat\Message as LLPhantMessage;
use OCA\Hermiq\Service\AiFeature\FeatureProviderResolver;
use OCA\Hermiq\Service\Llm\BrokerHttpClient;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\InstanceModelDefaults;
use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use OCA\Hermiq\Service\Llm\NextcloudTaskClient;
use OCA\Hermiq\Service\Llm\ProviderCallFailedException;
use OCA\Hermiq\Service\Llm\ChatDriverRequest;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\Llm\ProviderUnavailableException;
use OCA\Hermiq\Service\OrganisationModelPolicyService;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IUserSession;
use OCP\TaskProcessing\IManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Coverage tests for ProviderFactory.
 */
#[CoversClass(\OCA\Hermiq\Service\Llm\ProviderFactory::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\BrokerHttpClient::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriver::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriverGates::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriverRequest::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\OpenAiResponsesLoop::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ProviderCallFailedException::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ProviderUnavailableException::class)]
class ProviderFactoryCoverageTest extends TestCase {

	/**
	 * A factory over the given container, task manager, policy service and Nextcloud client.
	 *
	 * @param ContainerInterface|null              $container The container.
	 * @param IManager|null                        $manager   The task manager.
	 * @param OrganisationModelPolicyService|null $policy    The policy service.
	 * @param NextcloudTaskClient|null             $client    The Nextcloud client.
	 *
	 * @return ProviderFactory
	 */
	private function factory(
		?ContainerInterface $container = null,
		?IManager $manager = null,
		?OrganisationModelPolicyService $policy = null,
		?NextcloudTaskClient $client = null,
	): ProviderFactory {
		return new ProviderFactory(
			settingsHandler: $this->createMock(LlmSettingsHandler::class),
			taskManager: ($manager ?? $this->createMock(IManager::class)),
			userSession: $this->createMock(IUserSession::class),
			logger: new NullLogger(),
			modelPolicyService: $policy,
			container: $container,
			nextcloudClient: $client
		);
	}//end factory()

	/**
	 * A container answering the given services by id, null for anything else.
	 *
	 * @param array<string, mixed> $services Services by id; a Throwable is thrown.
	 *
	 * @return ContainerInterface
	 */
	private function container(array $services): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services): mixed {
				$service = ($services[$id] ?? null);
				if ($service instanceof \Throwable) {
					throw $service;
				}

				return $service;
			}
		);
		return $container;
	}//end container()

	/**
	 * A keyless Responses API driver.
	 *
	 * @return ChatDriver
	 */
	private function keylessDriver(): ChatDriver {
		return new ChatDriver(provider: 'openai-compatible', chat: null, model: 'm', baseUrl: 'https://llm.example.nl/v1', apiMode: 'responses');
	}//end keylessDriver()

	/**
	 * An injected Nextcloud client is the one background generation runs through.
	 *
	 * @return void
	 */
	public function testInjectedNextcloudClientIsUsed(): void {
		$client = $this->createMock(NextcloudTaskClient::class);
		$client->expects($this->once())->method('generate')
			->with('Prompt', 'bob', NextcloudTaskClient::TIMEOUT_BACKGROUND, 'corr')
			->willReturn('Answer');

		$this->assertSame('Answer', $this->factory(client: $client)->generateViaNextcloud(prompt: 'Prompt', userId: 'bob', customId: 'corr'));
	}//end testInjectedNextcloudClientIsUsed()

	/**
	 * A fallback hop's provider override replaces an unconfigured provider.
	 *
	 * @return void
	 */
	public function testHopOverrideReplacesTheProvider(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('hasProviders')->willReturn(true);

		$request = new ChatDriverRequest(llmConfig: ['chatProvider' => 'openai'], organisation: null);
		$request->providerOverride = 'nextcloud';
		$request->modelOverride = 'x';
		$driver = $this->factory(manager: $manager)->createChatDriverForRequest(request: $request);

		$this->assertSame('nextcloud', $driver->provider);
	}//end testHopOverrideReplacesTheProvider()

	/**
	 * A feature binding that names an empty provider leaves no provider, refused with a 503.
	 *
	 * @return void
	 */
	public function testEmptyBoundProviderIsRefused(): void {
		$resolver = $this->createMock(FeatureProviderResolver::class);
		$resolver->method('bindingFor')->willReturn(['provider' => '', 'model' => 'm']);
		$factory = new ProviderFactory(
			settingsHandler: $this->createMock(LlmSettingsHandler::class),
			taskManager: $this->createMock(IManager::class),
			userSession: $this->createMock(IUserSession::class),
			logger: new NullLogger(),
			featureResolver: $resolver
		);

		$this->expectException(ProviderUnavailableException::class);
		$this->expectExceptionCode(503);
		$this->expectExceptionMessage('Chat provider is not configured.');
		$factory->createChatDriver(llmConfig: [], organisation: 'org-a', aiFeature: 'summarise');
	}//end testEmptyBoundProviderIsRefused()

	/**
	 * Without a policy service the chain is empty and the defaults are the instance's built-ins.
	 *
	 * @return void
	 */
	public function testDefaultsWithoutAPolicyService(): void {
		$factory = $this->factory();

		$this->assertSame([], $factory->fallbackChainFor('org-a'));
		$this->assertSame(InstanceModelDefaults::DEFAULTS, $factory->instanceModelDefaults());
	}//end testDefaultsWithoutAPolicyService()

	/**
	 * With a policy service the chain and defaults come from it.
	 *
	 * @return void
	 */
	public function testDefaultsFromThePolicyService(): void {
		$policy = $this->createMock(OrganisationModelPolicyService::class);
		$policy->expects($this->once())->method('fallbackChainFor')->with('')->willReturn([['provider' => 'ollama', 'model' => 'llama']]);
		$policy->expects($this->once())->method('instanceModelDefaults')->willReturn(['attempts' => 3]);
		$factory = $this->factory(policy: $policy);

		$this->assertSame([['provider' => 'ollama', 'model' => 'llama']], $factory->fallbackChainFor(null));
		$this->assertSame(['attempts' => 3], $factory->instanceModelDefaults());
	}//end testDefaultsFromThePolicyService()

	/**
	 * A brokered Responses call that cannot be sent is a provider call failure naming the cause.
	 *
	 * @return void
	 */
	public function testBrokeredResponsesTransportFailure(): void {
		$broker = $this->createMock(CredentialBrokerService::class);
		$broker->method('request')->willThrowException(new RuntimeException('broker down'));
		$factory = $this->factory(container: $this->container([BrokerHttpClient::BROKER_CLASS => $broker]));
		$driver = new ChatDriver(provider: 'openai', chat: null, model: 'gpt', credentialId: 'cred-1', baseUrl: 'https://api.openai.com/v1', apiMode: 'responses');

		$this->expectException(ProviderCallFailedException::class);
		$this->expectExceptionMessage('Responses API request failed: ');
		$factory->callOpenAiResponses(driver: $driver, messageHistory: [LLPhantMessage::user('Hoi')]);
	}//end testBrokeredResponsesTransportFailure()

	/**
	 * A keyless Responses call that cannot be sent is a provider call failure naming the cause.
	 *
	 * @return void
	 */
	public function testKeylessResponsesTransportFailure(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new RuntimeException('connection refused'));
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$this->expectException(ProviderCallFailedException::class);
		$this->expectExceptionMessage('Responses API request failed: connection refused');
		$this->factory(container: $this->container([IClientService::class => $clientService]))
			->callOpenAiResponses(driver: $this->keylessDriver(), messageHistory: [LLPhantMessage::user('Hoi')]);
	}//end testKeylessResponsesTransportFailure()

	/**
	 * A 200 answer that is not a JSON object is a 502.
	 *
	 * @return void
	 */
	public function testNonJsonResponsesAnswerIsRefused(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('<html>proxy</html>');
		$response->method('getHeader')->willReturn('');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$this->expectException(ProviderUnavailableException::class);
		$this->expectExceptionCode(502);
		$this->expectExceptionMessage('The Responses API answered with no JSON object.');
		$this->factory(container: $this->container([IClientService::class => $clientService]))
			->callOpenAiResponses(driver: $this->keylessDriver(), messageHistory: [LLPhantMessage::user('Hoi')]);
	}//end testNonJsonResponsesAnswerIsRefused()

	/**
	 * A container that throws for the HTTP client service means no HTTP client.
	 *
	 * @return void
	 */
	public function testThrowingContainerMeansNoHttpClient(): void {
		$this->expectException(ProviderCallFailedException::class);
		$this->expectExceptionMessage('No HTTP client is available on this instance.');
		$this->factory(container: $this->container([IClientService::class => new RuntimeException('not registered')]))
			->callOpenAiResponses(driver: $this->keylessDriver(), messageHistory: [LLPhantMessage::user('Hoi')]);
	}//end testThrowingContainerMeansNoHttpClient()

	/**
	 * A keyless base URL cannot be used when the container gives no egress guard, only some other object.
	 *
	 * @return void
	 */
	public function testKeylessBaseUrlWithoutAnEgressGuardIsRefused(): void {
		$this->expectException(ProviderUnavailableException::class);
		$this->expectExceptionMessage('its base URL cannot be checked on this instance.');
		$this->factory(container: $this->container([\OCA\Hermiq\Kernel\Contracts\WebResearchEgressGuardInterface::class => new \stdClass()]))->createChatDriver(
			llmConfig: [
				'chatProvider' => 'openai-compatible',
				'openaiCompatibleConfig' => ['baseUrl' => 'https://llm.example.nl/v1', 'chatModel' => 'm'],
			]
		);
	}//end testKeylessBaseUrlWithoutAnEgressGuardIsRefused()
}//end class
