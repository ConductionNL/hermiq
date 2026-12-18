<?php

/**
 * Hermiq McpRunShapes.
 *
 * The JSON-RPC 2.0 and MCP `tools/call` shapes the run endpoint answers with,
 * split out of `McpRunController`, which keeps the token, the dispatch and the run scope.
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;

/**
 * Stateless shapes.
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
 */
final class McpRunShapes
{
	/**
	 * Wrap a `FacadeToolInvoker` result string as an MCP `tools/call` result. The
	 * invoker returns a JSON string; a governed refusal carries `isError: true`,
	 * which becomes the MCP result's `isError`.
	 *
	 * @param string $resultJson The invoker's JSON-encoded result.
	 *
	 * @return array<string, mixed> The MCP result envelope.
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function toolResultFromInvoker(string $resultJson): array {
		$isError = false;
		$decoded = json_decode($resultJson, true);
		if (is_array($decoded) === true && ($decoded['isError'] ?? false) === true) {
			$isError = true;
		}

		return [
			'content' => [['type' => 'text', 'text' => $resultJson]],
			'isError' => $isError,
		];

	}//end toolResultFromInvoker()
	/**
	 * Build a tool-level error result (HTTP 200, `isError: true`) for the model.
	 *
	 * @param string $text The explanatory message the model sees.
	 *
	 * @return array<string, mixed> The MCP result envelope.
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function toolError(string $text): array {
		return [
			'content' => [['type' => 'text', 'text' => $text]],
			'isError' => true,
		];

	}//end toolError()
	/**
	 * Build a JSON-RPC 2.0 success response (HTTP 200).
	 *
	 * @param mixed $id The request id.
	 * @param mixed $result The result payload.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function jsonRpcSuccess(mixed $id, mixed $result): JSONResponse {
		return new JSONResponse(
			['jsonrpc' => '2.0', 'id' => $id, 'result' => $result],
			Http::STATUS_OK
		);

	}//end jsonRpcSuccess()
	/**
	 * Build a JSON-RPC 2.0 error response. Messages are static and generic per
	 * ADR-005 — never `$e->getMessage()`, never a token value.
	 *
	 * @param mixed $id The request id.
	 * @param int $code The JSON-RPC error code.
	 * @param string $message A static, generic message.
	 * @param int $status The HTTP status.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function jsonRpcError(mixed $id, int $code, string $message, int $status): JSONResponse {
		return new JSONResponse(
			['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]],
			$status
		);

	}//end jsonRpcError()
	/**
	 * An agent's tool grants; a non-array value grants nothing.
	 *
	 * @param ObjectEntity $agent The agent.
	 *
	 * @return array<mixed> The grants.
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function grantsOf(ObjectEntity $agent): array {
		$grants = ($agent->getObject()['tools'] ?? []);
		if (is_array($grants) === false) {
			return [];
		}

		return $grants;

	}//end grantsOf()
	/**
	 * Whether an MCP tool name matches a granted descriptor (by `name` or `mcpId`).
	 *
	 * @param string $name The requested tool name.
	 * @param array<int, array<string, mixed>> $descriptors The resolved descriptors.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function isDescriptorGranted(string $name, array $descriptors): bool {
		foreach ($descriptors as $descriptor) {
			if (($descriptor['name'] ?? null) === $name || ($descriptor['mcpId'] ?? null) === $name) {
				return true;
			}
		}

		return false;
	}//end isDescriptorGranted()
	/**
	 * The agent's organisation (for the guardrail policy), or '' when unset.
	 * OpenRegister keeps it on the object entity, not in the object data.
	 *
	 * @param ObjectEntity|null $agent The agent object.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-tool-risk-classification-enforced-before-invocation
	 */
	public function organisationOf(?ObjectEntity $agent): string {
		if ($agent === null) {
			return '';
		}

		return (string)($agent->getOrganisation() ?? '');
	}//end organisationOf()
}//end class
