<?php

/**
 * Unit tests for InstallPolicy.
 *
 * The request check refuses an unknown tool, a disabled feature, a malformed manager,
 * package or version and a registry the admin switched off; the allowlist match
 * normalises names the way each package manager does.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\CodeSandbox
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CodeSandbox;

use OCA\Hermiq\Mcp\CodeSandboxToolDescriptors;
use OCA\Hermiq\Service\CodeSandbox\CodeSandboxSettings;
use OCA\Hermiq\Service\CodeSandbox\InstallPolicy;
use OCA\Hermiq\Service\CodeSandbox\RunCodeTool;
use OCA\Hermiq\Service\GuardrailPolicyService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\CodeSandbox\InstallPolicy
 */
#[CoversClass(InstallPolicy::class)]
#[UsesClass(CodeSandboxSettings::class)]
class InstallPolicyTest extends TestCase {

	/**
	 * The policy over a feature switch and the stored settings JSON.
	 *
	 * @param boolean $featureOn Whether running code is enabled.
	 * @param string  $stored    The stored settings JSON.
	 *
	 * @return InstallPolicy
	 */
	private function policy(bool $featureOn = true, string $stored = ''): InstallPolicy {
		$runCode = $this->createMock(type: RunCodeTool::class);
		$runCode->method('featureEnabled')->willReturn($featureOn);

		$config = $this->createMock(type: IAppConfig::class);
		$config->method('getValueString')->willReturn($stored);

		return new InstallPolicy(
			runCode: $runCode,
			settings: new CodeSandboxSettings(appConfig: $config),
			guardrails: $this->createMock(type: GuardrailPolicyService::class),
			objectService: $this->createMock(type: ObjectService::class)
		);

	}//end policy()

	/**
	 * The error code of a refusal.
	 *
	 * @param array<string, mixed> $result The result.
	 *
	 * @return string
	 */
	private function code(array $result): string {
		return (string)($result['error']['code'] ?? '');

	}//end code()

	/**
	 * Another tool id is refused before anything else is read.
	 *
	 * @return void
	 */
	public function testUnknownToolIsRefused(): void {
		$result = $this->policy()->request('other.tool', ['manager' => 'pip', 'package' => 'requests']);

		$this->assertSame('unknown_tool', $this->code($result));

	}//end testUnknownToolIsRefused()

	/**
	 * With the feature off the request is refused with the settings message.
	 *
	 * @return void
	 */
	public function testDisabledFeatureIsRefused(): void {
		$result = $this->policy(featureOn: false)->request(
			CodeSandboxToolDescriptors::INSTALL_TOOL,
			['manager' => 'pip', 'package' => 'requests']
		);

		$this->assertSame('code_execution_not_enabled', $this->code($result));
		$this->assertSame(RunCodeTool::NOT_ENABLED, $result['error']['message']);

	}//end testDisabledFeatureIsRefused()

	/**
	 * A valid request comes back normalised, an empty version as null.
	 *
	 * @return void
	 */
	public function testValidRequestIsNormalised(): void {
		$policy = $this->policy();

		$this->assertSame(
			['manager' => 'pip', 'package' => 'requests', 'version' => '2.1.0'],
			$policy->request(CodeSandboxToolDescriptors::INSTALL_TOOL, ['manager' => 'pip', 'package' => 'requests', 'version' => '2.1.0'])
		);
		$this->assertSame(
			['manager' => 'npm', 'package' => '@scope/tool', 'version' => null],
			$policy->request(CodeSandboxToolDescriptors::INSTALL_TOOL, ['manager' => 'npm', 'package' => '@scope/tool', 'version' => ''])
		);

	}//end testValidRequestIsNormalised()

	/**
	 * Malformed arguments are invalid.
	 *
	 * @param array<string, mixed> $arguments The arguments.
	 *
	 * @return void
	 */
	#[DataProvider('invalidArguments')]
	public function testMalformedArgumentsAreInvalid(array $arguments): void {
		$result = $this->policy()->request(CodeSandboxToolDescriptors::INSTALL_TOOL, $arguments);

		$this->assertSame('invalid_argument', $this->code($result));

	}//end testMalformedArgumentsAreInvalid()

	/**
	 * Arguments the policy must refuse.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public static function invalidArguments(): array {
		return [
			'no manager' => [['package' => 'requests']],
			'unknown manager' => [['manager' => 'gem', 'package' => 'rails']],
			'package with a shell metacharacter' => [['manager' => 'pip', 'package' => 'requests; rm -rf /']],
			'npm package in upper case' => [['manager' => 'npm', 'package' => 'React']],
			'package is not a string' => [['manager' => 'pip', 'package' => ['requests']]],
			'version is a range' => [['manager' => 'pip', 'package' => 'requests', 'version' => '>=2 <3']],
			'version is not a string' => [['manager' => 'pip', 'package' => 'requests', 'version' => 2]],
		];

	}//end invalidArguments()

	/**
	 * A registry the admin switched off is refused.
	 *
	 * @return void
	 */
	public function testRegistryTheAdminSwitchedOffIsRefused(): void {
		$policy = $this->policy(stored: '{"installManagers":["npm"]}');

		$this->assertSame(
			'registry_not_allowed',
			$this->code($policy->request(CodeSandboxToolDescriptors::INSTALL_TOOL, ['manager' => 'pip', 'package' => 'requests']))
		);
		$this->assertArrayNotHasKey(
			'error',
			$policy->request(CodeSandboxToolDescriptors::INSTALL_TOOL, ['manager' => 'npm', 'package' => 'left-pad'])
		);

	}//end testRegistryTheAdminSwitchedOffIsRefused()

	/**
	 * Allowlist matching: empty allows all, pip normalises separators and case,
	 * a manager prefix is optional and another manager's entry never matches.
	 *
	 * @return void
	 */
	public function testPermitsMatchesNamesTheWayTheManagerDoes(): void {
		$this->assertTrue(InstallPolicy::permits([], 'pip', 'anything'));
		$this->assertTrue(InstallPolicy::permits(['Typing_Extensions'], 'pip', 'typing-extensions'));
		$this->assertTrue(InstallPolicy::permits(['pip:requests'], 'pip', 'requests'));
		$this->assertFalse(InstallPolicy::permits(['npm:requests'], 'pip', 'requests'));
		$this->assertFalse(InstallPolicy::permits(['requests'], 'pip', 'urllib3'));
		$this->assertFalse(InstallPolicy::permits([42, null], 'pip', 'requests'));
		$this->assertTrue(InstallPolicy::permits(['@Scope/Tool'], 'npm', '@scope/tool'));
		$this->assertFalse(InstallPolicy::permits(['left_pad'], 'npm', 'left-pad'));

	}//end testPermitsMatchesNamesTheWayTheManagerDoes()
}//end class
