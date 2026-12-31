<?php

/**
 * McpRunShapes: the stateless result and error shapes of the governed MCP transport.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\McpRunShapes;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The envelopes a tools/call answers with and the grant lookups behind them.
 */
#[CoversClass(\OCA\Hermiq\Controller\McpRunShapes::class)]
final class McpRunShapesTest extends TestCase {

	/**
	 * The class under test.
	 *
	 * @var McpRunShapes
	 */
	private McpRunShapes $shapes;

	/**
	 * Build it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->shapes = new McpRunShapes();
	}//end setUp()

	/**
	 * An invoker result is passed through as text; only `isError: true` marks the envelope as an error.
	 *
	 * @return void
	 */
	public function testAnInvokerResultIsWrappedAndOnlyARefusalIsAnError(): void {
		$ok = $this->shapes->toolResultFromInvoker(resultJson: '{"rows":3}');
		self::assertSame([['type' => 'text', 'text' => '{"rows":3}']], $ok['content']);
		self::assertFalse($ok['isError']);

		self::assertTrue($this->shapes->toolResultFromInvoker(resultJson: '{"isError":true,"message":"refused"}')['isError']);
		self::assertFalse($this->shapes->toolResultFromInvoker(resultJson: '{"isError":"true"}')['isError']);
		self::assertFalse($this->shapes->toolResultFromInvoker(resultJson: 'not json')['isError']);
		self::assertFalse($this->shapes->toolResultFromInvoker(resultJson: '"isError"')['isError']);
	}//end testAnInvokerResultIsWrappedAndOnlyARefusalIsAnError()

	/**
	 * A tool-level error carries the sentence the model sees and always flags the error.
	 *
	 * @return void
	 */
	public function testAToolErrorCarriesTheSentenceAndTheFlag(): void {
		self::assertSame(
			['content' => [['type' => 'text', 'text' => 'Tool not granted']], 'isError' => true],
			$this->shapes->toolError(text: 'Tool not granted')
		);
	}//end testAToolErrorCarriesTheSentenceAndTheFlag()

	/**
	 * A JSON-RPC success answers 200 with the request id echoed and the result unchanged.
	 *
	 * @return void
	 */
	public function testASuccessEchoesTheIdAndTheResult(): void {
		$response = $this->shapes->jsonRpcSuccess(id: 7, result: ['ok' => true]);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['jsonrpc' => '2.0', 'id' => 7, 'result' => ['ok' => true]], $response->getData());
	}//end testASuccessEchoesTheIdAndTheResult()

	/**
	 * A JSON-RPC error carries its code and static message and the given HTTP status; a null id stays null.
	 *
	 * @return void
	 */
	public function testAnErrorCarriesItsCodeMessageAndStatus(): void {
		$response = $this->shapes->jsonRpcError(id: null, code: -32600, message: 'Invalid request', status: Http::STATUS_BAD_REQUEST);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(
			['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']],
			$response->getData()
		);
	}//end testAnErrorCarriesItsCodeMessageAndStatus()

	/**
	 * An agent's tool grants are returned as stored; a missing or non-array value grants nothing.
	 *
	 * @return void
	 */
	public function testAgentGrantsAreReadAndAMalformedValueGrantsNothing(): void {
		self::assertSame([['name' => 'search']], $this->shapes->grantsOf(agent: $this->agent(['tools' => [['name' => 'search']]])));
		self::assertSame([], $this->shapes->grantsOf(agent: $this->agent([])));
		self::assertSame([], $this->shapes->grantsOf(agent: $this->agent(['tools' => 'search'])));
	}//end testAgentGrantsAreReadAndAMalformedValueGrantsNothing()

	/**
	 * A tool is granted when its name matches a descriptor's `name` or its `mcpId`, and not otherwise.
	 *
	 * @return void
	 */
	public function testAToolIsGrantedByNameOrMcpId(): void {
		$descriptors = [['name' => 'search', 'mcpId' => 'mcp.search'], ['name' => 'write']];

		self::assertTrue($this->shapes->isDescriptorGranted(name: 'search', descriptors: $descriptors));
		self::assertTrue($this->shapes->isDescriptorGranted(name: 'mcp.search', descriptors: $descriptors));
		self::assertTrue($this->shapes->isDescriptorGranted(name: 'write', descriptors: $descriptors));
		self::assertFalse($this->shapes->isDescriptorGranted(name: 'delete', descriptors: $descriptors));
		self::assertFalse($this->shapes->isDescriptorGranted(name: 'search', descriptors: []));
	}//end testAToolIsGrantedByNameOrMcpId()

	/**
	 * The organisation comes from the entity, and is empty for no agent or an agent without one.
	 *
	 * @return void
	 */
	public function testTheOrganisationComesFromTheEntity(): void {
		$agent = $this->agent([]);
		$agent->setOrganisation('org-1');

		self::assertSame('org-1', $this->shapes->organisationOf(agent: $agent));
		self::assertSame('', $this->shapes->organisationOf(agent: $this->agent([])));
		self::assertSame('', $this->shapes->organisationOf(agent: null));
	}//end testTheOrganisationComesFromTheEntity()

	/**
	 * An agent entity holding the given object data.
	 *
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private function agent(array $data): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setObject($data);

		return $agent;
	}//end agent()
}//end class
