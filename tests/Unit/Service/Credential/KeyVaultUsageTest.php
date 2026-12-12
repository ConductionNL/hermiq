<?php

/**
 * Unit tests for KeyVaultUsage.
 *
 * The Key vault card's "Used by" column (admin-settings-tabs 1.9): per credential uuid, the instance providers
 * that name it and the agents that pin it; a failed agent read keeps the instance half.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Credential
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Credential;

use OCA\Hermiq\Kernel\Contracts\LlmSettingsHandlerInterface;
use OCA\Hermiq\Service\Credential\KeyVaultUsage;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Counts where each broker credential is used.
 */
#[CoversClass(KeyVaultUsage::class)]
final class KeyVaultUsageTest extends TestCase {

	/**
	 * Instance providers and agent pins are counted per uuid; an agent pinning one key for two providers counts once.
	 *
	 * @return void
	 */
	public function testTallyCountsInstanceProvidersAndAgents(): void {
		$llm = [
			'openaiConfig' => ['credentialId' => ' key-a '],
			'anthropicConfig' => ['credentialId' => 'key-b'],
			'fireworksConfig' => ['credentialId' => ''],
			'openaiCompatibleConfig' => ['credentialId' => 'key-a'],
			'ollamaConfig' => ['url' => 'http://ollama:11434'],
		];
		$agents = [
			['credentialIds' => ['openai' => 'key-a']],
			['credentialIds' => ['openai' => 'key-c', 'openaiCompatible' => 'key-c']],
			['credentialIds' => ['anthropic' => 'key-a', 'openai' => '']],
			['credentialIds' => 'not-a-map'],
			['name' => 'no pins'],
		];

		self::assertSame(
			expected: [
				'key-a' => ['instance' => ['openai', 'openaiCompatible'], 'agents' => 2],
				'key-b' => ['instance' => ['anthropic'], 'agents' => 0],
				'key-c' => ['instance' => [], 'agents' => 1],
			],
			actual: KeyVaultUsage::tally(llm: $llm, agents: $agents)
		);
	}//end testTallyCountsInstanceProvidersAndAgents()

	/**
	 * Nothing configured and no agents is an empty map.
	 *
	 * @return void
	 */
	public function testTallyOfNothingIsEmpty(): void {
		self::assertSame(expected: [], actual: KeyVaultUsage::tally(llm: [], agents: []));
	}//end testTallyOfNothingIsEmpty()

	/**
	 * describe() reads the settings and every agent across organisations, entities and arrays alike.
	 *
	 * @return void
	 */
	public function testDescribeReadsSettingsAndAgents(): void {
		$settings = $this->createMock(originalClassName: LlmSettingsHandlerInterface::class);
		$settings->method('getLLMSettingsOnly')->willReturn(['openaiConfig' => ['credentialId' => 'key-a']]);

		$entity = $this->createMock(originalClassName: ObjectEntity::class);
		$entity->method('getObject')->willReturn(['credentialIds' => ['openai' => 'key-a']]);

		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('setRegister')->with('hermiq')->willReturnSelf();
		$objects->method('setSchema')->with('agent')->willReturnSelf();
		$objects->expects(self::once())->method('findAll')
			->with(['limit' => 1000], false, false)
			->willReturn([$entity, ['credentialIds' => ['anthropic' => 'key-b']], 'junk']);

		$usage = new KeyVaultUsage(settings: $settings, objectService: $objects, logger: $this->createMock(originalClassName: LoggerInterface::class));

		self::assertSame(
			expected: ['usage' => [
				'key-a' => ['instance' => ['openai'], 'agents' => 1],
				'key-b' => ['instance' => [], 'agents' => 1],
			]],
			actual: $usage->describe()
		);
	}//end testDescribeReadsSettingsAndAgents()

	/**
	 * A failed agent read is logged and leaves the instance half standing.
	 *
	 * @return void
	 */
	public function testAFailedAgentReadKeepsTheInstanceHalf(): void {
		$settings = $this->createMock(originalClassName: LlmSettingsHandlerInterface::class);
		$settings->method('getLLMSettingsOnly')->willReturn(['anthropicConfig' => ['credentialId' => 'key-b']]);

		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willThrowException(new RuntimeException('register missing'));

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects(self::once())->method('warning');

		$usage = new KeyVaultUsage(settings: $settings, objectService: $objects, logger: $logger);

		self::assertSame(expected: ['usage' => ['key-b' => ['instance' => ['anthropic'], 'agents' => 0]]], actual: $usage->describe());
	}//end testAFailedAgentReadKeepsTheInstanceHalf()
}//end class
