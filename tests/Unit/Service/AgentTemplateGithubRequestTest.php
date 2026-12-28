<?php

/**
 * Unit tests for the GitHub install and publish requests of agent templates.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Kernel\Contracts\AgentTemplateServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplateCatalogServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplatePushServiceInterface;
use OCA\Hermiq\Service\AgentTemplateGithubRequest;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The request refuses bad repository coordinates and a missing credential before it
 * reaches GitHub, and answers a missing template, an absent broker and an unreachable
 * repository with their own status.
 */
final class AgentTemplateGithubRequestTest extends TestCase {

	/**
	 * Build the request with the given parameters.
	 *
	 * @param array $params The request parameters.
	 * @param array $mocks  Receives the three service mocks, by name.
	 *
	 * @return AgentTemplateGithubRequest
	 */
	private function requestWith(array $params, array &$mocks = []): AgentTemplateGithubRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key) => ($params[$key] ?? null));
		$mocks = [
			'templates' => $this->createMock(AgentTemplateServiceInterface::class),
			'catalog'   => $this->createMock(GitHubTemplateCatalogServiceInterface::class),
			'push'      => $this->createMock(GitHubTemplatePushServiceInterface::class),
		];
		return new AgentTemplateGithubRequest($request, $mocks['templates'], $mocks['catalog'], $mocks['push'], new NullLogger());
	}//end requestWith()

	/**
	 * An owner or repository that is not a plain name is refused before GitHub is called.
	 *
	 * @return void
	 */
	public function testInstallRefusesAnInvalidRepository(): void {
		$mocks = [];
		$subject = $this->requestWith(params: ['owner' => 'bad owner', 'repo' => 'ok'], mocks: $mocks);
		$mocks['catalog']->expects($this->never())->method('fetchTemplateFile');

		$response = $subject->installTemplate(userId: 'alice');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'invalid_repo'], $response->getData());
	}//end testInstallRefusesAnInvalidRepository()

	/**
	 * A ref with characters outside the allowed set is refused.
	 *
	 * @return void
	 */
	public function testInstallRefusesAnInvalidRef(): void {
		$mocks = [];
		$subject = $this->requestWith(params: ['owner' => 'acme', 'repo' => 'templates', 'ref' => 'main;rm -rf'], mocks: $mocks);
		$mocks['catalog']->expects($this->never())->method('fetchTemplateFile');

		$response = $subject->installTemplate(userId: 'alice');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'invalid_ref'], $response->getData());
	}//end testInstallRefusesAnInvalidRef()

	/**
	 * A repository that cannot be reached answers 404.
	 *
	 * @return void
	 */
	public function testInstallAnswersNotFoundWhenTheRepositoryIsUnreachable(): void {
		$mocks = [];
		$subject = $this->requestWith(params: ['owner' => 'acme', 'repo' => 'templates'], mocks: $mocks);
		$mocks['catalog']->method('fetchTemplateFile')->willReturn(null);

		$response = $subject->installTemplate(userId: 'alice');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => GitHubTemplateCatalogServiceInterface::OUTCOME_UNREACHABLE], $response->getData());
	}//end testInstallAnswersNotFoundWhenTheRepositoryIsUnreachable()

	/**
	 * An unexpected failure while fetching answers 500 without leaking its message.
	 *
	 * @return void
	 */
	public function testInstallAnswersServerErrorOnAnUnexpectedFailure(): void {
		$mocks = [];
		$subject = $this->requestWith(params: ['owner' => 'acme', 'repo' => 'templates'], mocks: $mocks);
		$mocks['catalog']->method('fetchTemplateFile')->willThrowException(new \LogicException('secret detail'));

		$response = $subject->installTemplate(userId: 'alice');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Install failed'], $response->getData());
	}//end testInstallAnswersServerErrorOnAnUnexpectedFailure()

	/**
	 * Publishing needs valid coordinates and a broker credential id.
	 *
	 * @return void
	 */
	public function testPublishRefusesBadCoordinatesAndAMissingCredential(): void {
		$bad = $this->requestWith(params: ['owner' => 'a b', 'repo' => 'ok', 'credentialId' => 'c1'])->publish(id: 't1', userId: 'alice');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $bad->getStatus());

		$missing = $this->requestWith(params: ['owner' => 'acme', 'repo' => 'templates'])->publish(id: 't1', userId: 'alice');
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $missing->getStatus());
	}//end testPublishRefusesBadCoordinatesAndAMissingCredential()

	/**
	 * A template that does not export answers 404, and an absent broker answers 503.
	 *
	 * @return void
	 */
	public function testPublishAnswersNotFoundAndServiceUnavailable(): void {
		$params = ['owner' => 'acme', 'repo' => 'templates', 'credentialId' => 'c1'];

		$mocks = [];
		$subject = $this->requestWith(params: $params, mocks: $mocks);
		$mocks['templates']->method('exportTemplate')->willReturn(null);
		$this->assertSame(Http::STATUS_NOT_FOUND, $subject->publish(id: 'missing', userId: 'alice')->getStatus());

		$mocks = [];
		$subject = $this->requestWith(params: $params, mocks: $mocks);
		$mocks['templates']->method('exportTemplate')->willReturn('{}');
		$mocks['push']->method('isBrokerAvailable')->willReturn(false);
		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $subject->publish(id: 't1', userId: 'alice')->getStatus());
	}//end testPublishAnswersNotFoundAndServiceUnavailable()
}//end class
