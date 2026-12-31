<?php

/**
 * Unit tests for the API contract middleware.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Middleware
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Middleware;

use OCA\Hermiq\Middleware\ApiContractMiddleware;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Pins the `API-Version` header, the deprecation of unversioned paths and the
 * problem details shape of API errors.
 */
#[CoversClass(\OCA\Hermiq\Middleware\ApiContractMiddleware::class)]
#[UsesClass(\OCA\Hermiq\Middleware\Support\ApiPathAliases::class)]
#[UsesClass(\OCA\Hermiq\Middleware\Support\StandardProtocolPaths::class)]
class ApiContractMiddlewareTest extends TestCase {

	/**
	 * Run the middleware for a request on the given path.
	 *
	 * @param string|false $path     The request path info.
	 * @param Response     $response The controller response.
	 * @param string|null  $uri      The request URI, or null for one behind `/index.php`.
	 *
	 * @return Response The decorated response.
	 */
	private function decorate(string|false $path, Response $response, ?string $uri=null): Response {
		$request = $this->createMock(type: IRequest::class);
		$request->method('getPathInfo')->willReturn($path);
		$request->method('getRequestUri')->willReturn($uri ?? '/index.php'.(string) $path.'?q=1');
		$appManager = $this->createMock(type: IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.2.3');

		return (new ApiContractMiddleware(request: $request, appManager: $appManager))
			->afterController(controller: null, methodName: 'any', response: $response);
	}//end decorate()

	/**
	 * A successful API response carries the installed version and keeps its body.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-every-api-response-carries-the-api-version
	 */
	public function testApiResponseCarriesTheVersionHeader(): void {
		$response = $this->decorate(path: '/apps/hermiq/api/things', response: new JSONResponse(data: ['id' => 1]));

		$this->assertSame(expected: '1.2.3', actual: $this->headersOf(response: $response)['API-Version']);
		$this->assertSame(expected: ['id' => 1], actual: $response->getData());
		$this->assertSame(expected: 'application/json; charset=utf-8', actual: $this->headersOf(response: $response)['Content-Type']);
	}//end testApiResponseCarriesTheVersionHeader()

	/**
	 * An unknown OpenRegister object that escapes a controller on the API is a
	 * 404 problem response, not Nextcloud's HTML 500 page; outside the API, and
	 * for any other exception, the exception is rethrown.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-api-errors-are-problem-details
	 */
	public function testUnknownObjectOnTheApiIs404AndEverythingElseIsRethrown(): void {
		$middleware = function (string $path): ApiContractMiddleware {
			$request = $this->createMock(type: IRequest::class);
			$request->method('getPathInfo')->willReturn($path);
			$request->method('getRequestUri')->willReturn('/index.php'.$path);
			$appManager = $this->createMock(type: IAppManager::class);
			$appManager->method('getAppVersion')->willReturn('1.2.3');
			return new ApiContractMiddleware(request: $request, appManager: $appManager);
		};

		$response = $middleware('/apps/hermiq/api/v1/things/x')->afterException(
			controller: null,
			methodName: 'any',
			exception: new \OCP\AppFramework\Db\DoesNotExistException('Object x not found')
		);
		$this->assertSame(expected: 404, actual: $response->getStatus());
		$this->assertStringNotContainsString(needle: 'Object x', haystack: (string) json_encode($response->getData()));

		foreach ([
			['/apps/hermiq/things/x', new \OCP\AppFramework\Db\DoesNotExistException('x')],
			['/apps/hermiq/api/things/x', new \RuntimeException('boom')],
		] as [$path, $exception]) {
			try {
				$middleware($path)->afterException(controller: null, methodName: 'any', exception: $exception);
				$this->fail(message: 'Expected the exception to be rethrown for '.$path);
			} catch (\Exception $caught) {
				$this->assertSame(expected: $exception, actual: $caught);
			}
		}
	}//end testUnknownObjectOnTheApiIs404AndEverythingElseIsRethrown()

	/**
	 * A page response outside the API is left alone.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-every-api-response-carries-the-api-version
	 */
	public function testNonApiResponseIsUntouched(): void {
		$response = $this->decorate(path: '/apps/hermiq/', response: new JSONResponse(data: ['error' => 'x'], statusCode: 404));

		$this->assertArrayNotHasKey(key: 'API-Version', array: $this->headersOf(response: $response));
		$this->assertSame(expected: ['error' => 'x'], actual: $response->getData());

		$missing = $this->decorate(path: false, response: new JSONResponse(data: []));
		$this->assertArrayNotHasKey(key: 'API-Version', array: $this->headersOf(response: $missing));
	}//end testNonApiResponseIsUntouched()

	/**
	 * A JSON error becomes problem details and keeps the members it had.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-api-errors-are-problem-details
	 */
	public function testJsonErrorBecomesProblemDetails(): void {
		$response = $this->decorate(
			path: '/apps/hermiq/api/v1/things/7',
			response: new JSONResponse(data: ['error' => 'Thing not found'], statusCode: 404)
		);

		$expected = [
			'type'   => 'about:blank',
			'title'  => 'Not Found',
			'status' => 404,
			'detail' => 'Thing not found',
			'error'  => 'Thing not found',
		];
		$this->assertSame(expected: $expected, actual: $response->getData());
		$this->assertSame(expected: ApiContractMiddleware::PROBLEM_CONTENT_TYPE, actual: $this->headersOf(response: $response)['Content-Type']);
		$this->assertSame(expected: '1.2.3', actual: $this->headersOf(response: $response)['API-Version']);
	}//end testJsonErrorBecomesProblemDetails()

	/**
	 * `message` is used as detail when there is no `detail`, and an unknown status still gets a title.
	 *
	 * @return void
	 */
	public function testMessageIsUsedAsDetailAndUnknownStatusHasATitle(): void {
		$response = $this->decorate(
			path: '/apps/hermiq/api/v1/things',
			response: new JSONResponse(data: ['message' => 'Teapot', 'error' => 'ignored'], statusCode: 418)
		);

		$data = $response->getData();
		$this->assertSame(expected: 'Error', actual: $data['title']);
		$this->assertSame(expected: 'Teapot', actual: $data['detail']);
		$this->assertSame(expected: 418, actual: $data['status']);
	}//end testMessageIsUsedAsDetailAndUnknownStatusHasATitle()

	/**
	 * A body that uses a problem member for something else, or is a list, keeps its shape.
	 *
	 * @return void
	 */
	public function testConflictingOrListBodiesAreLeftAlone(): void {
		$conflict = $this->decorate(
			path: '/apps/hermiq/api/v1/things',
			response: new JSONResponse(data: ['status' => 'error', 'message' => 'No'], statusCode: 400)
		);
		$this->assertSame(expected: ['status' => 'error', 'message' => 'No'], actual: $conflict->getData());
		$this->assertSame(expected: 'application/json; charset=utf-8', actual: $this->headersOf(response: $conflict)['Content-Type']);

		$list = $this->decorate(path: '/apps/hermiq/api/v1/things', response: new JSONResponse(data: ['a', 'b'], statusCode: 400));
		$this->assertSame(expected: ['a', 'b'], actual: $list->getData());
	}//end testConflictingOrListBodiesAreLeftAlone()

	/**
	 * A body that already is problem details is kept, and an empty body gets the members.
	 *
	 * @return void
	 */
	public function testExistingProblemAndEmptyBodies(): void {
		$problem = ['type' => 'about:blank', 'title' => 'Forbidden', 'status' => 403, 'detail' => 'No access'];
		$kept    = $this->decorate(path: '/apps/hermiq/api/v1/things', response: new JSONResponse(data: $problem, statusCode: 403));
		$this->assertSame(expected: $problem, actual: $kept->getData());

		$empty = $this->decorate(path: '/apps/hermiq/api/v1/things', response: new JSONResponse(data: [], statusCode: 500));
		$this->assertSame(expected: ['type' => 'about:blank', 'title' => 'Internal Server Error', 'status' => 500], actual: $empty->getData());
	}//end testExistingProblemAndEmptyBodies()

	/**
	 * A non-JSON error response gets the header but no body rewrite.
	 *
	 * @return void
	 */
	public function testNonJsonErrorOnlyGetsTheHeader(): void {
		$response = $this->decorate(path: '/apps/hermiq/api/files', response: new DataDisplayResponse(data: 'gone', statusCode: 410));

		$this->assertSame(expected: '1.2.3', actual: $this->headersOf(response: $response)['API-Version']);
		$this->assertSame(expected: 'gone', actual: $response->getData());
	}//end testNonJsonErrorOnlyGetsTheHeader()

	/**
	 * An unversioned API path keeps its error body and content type; it only gains headers.
	 *
	 * @return void
	 */
	public function testUnversionedErrorKeepsItsBodyAndContentType(): void {
		$response = $this->decorate(
			path: '/apps/hermiq/api/things/7/parts',
			response: new JSONResponse(data: ['error' => 'Thing not found'], statusCode: 404)
		);

		$headers = $this->headersOf(response: $response);
		$this->assertSame(expected: ['error' => 'Thing not found'], actual: $response->getData());
		$this->assertSame(expected: 'application/json; charset=utf-8', actual: $headers['Content-Type']);
		$this->assertSame(expected: '1.2.3', actual: $headers['API-Version']);
		$this->assertArrayHasKey(key: 'Deprecation', array: $headers);
	}//end testUnversionedErrorKeepsItsBodyAndContentType()

	/**
	 * An unversioned API path keeps answering and names its `/api/v1/` successor.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-every-api-path-is-served-under-its-major-version
	 */
	public function testUnversionedPathAnnouncesItsSuccessor(): void {
		$response = $this->decorate(path: '/apps/hermiq/api/things/7/parts', response: new JSONResponse(data: ['id' => 7]));
		$headers  = $this->headersOf(response: $response);

		$this->assertSame(expected: ['id' => 7], actual: $response->getData());
		$this->assertSame(expected: '@1794441600', actual: $headers['Deprecation']);
		$this->assertSame(expected: '</index.php/apps/hermiq/api/v1/things/7/parts>; rel="successor-version"', actual: $headers['Link']);
	}//end testUnversionedPathAnnouncesItsSuccessor()

	/**
	 * When the request URI does not carry the path info, the successor link has no prefix.
	 *
	 * @return void
	 */
	public function testSuccessorLinkWithoutThePathInTheUriHasNoPrefix(): void {
		$response = $this->decorate(
			path: '/apps/hermiq/api/things/7',
			response: new JSONResponse(data: ['id' => 7]),
			uri: '/rewritten/elsewhere'
		);
		$headers  = $this->headersOf(response: $response);

		$this->assertSame(expected: '@1794441600', actual: $headers['Deprecation']);
		$this->assertSame(expected: '</apps/hermiq/api/v1/things/7>; rel="successor-version"', actual: $headers['Link']);
	}//end testSuccessorLinkWithoutThePathInTheUriHasNoPrefix()

	/**
	 * A versioned API path is not deprecated, and still carries the version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-every-api-path-is-served-under-its-major-version
	 */
	public function testVersionedPathIsNotDeprecated(): void {
		$headers = $this->headersOf(response: $this->decorate(path: '/apps/hermiq/api/v1/things/7', response: new JSONResponse(data: [])));

		$this->assertSame(expected: '1.2.3', actual: $headers['API-Version']);
		$this->assertArrayNotHasKey(key: 'Deprecation', array: $headers);
		$this->assertArrayNotHasKey(key: 'Link', array: $headers);
	}//end testVersionedPathIsNotDeprecated()

	/**
	 * A path that speaks a protocol defined elsewhere keeps that protocol's formats.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-standard-protocol-paths-keep-their-own-formats
	 */
	public function testStandardProtocolPathIsUntouched(): void {
		$response = $this->decorate(path: '/apps/hermiq/api/mcp/run', response: new JSONResponse(data: ['error' => 'x'], statusCode: 400));
		$headers  = $this->headersOf(response: $response);

		$this->assertSame(expected: ['error' => 'x'], actual: $response->getData());
		$this->assertArrayNotHasKey(key: 'API-Version', array: $headers);
		$this->assertArrayNotHasKey(key: 'Deprecation', array: $headers);
	}//end testStandardProtocolPathIsUntouched()

	/**
	 * The headers a response set, read without the server container that
	 * Response::getHeaders() needs.
	 *
	 * @param Response $response The response.
	 *
	 * @return array<string,string> The headers by name.
	 */
	private function headersOf(Response $response): array {
		$property = new ReflectionProperty(Response::class, 'headers');

		return $property->getValue($response);
	}//end headersOf()
}//end class
