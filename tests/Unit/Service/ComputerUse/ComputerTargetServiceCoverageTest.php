<?php

/**
 * Edge paths of ComputerTargetService: failing lookups and the shapes a call answer can take.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-an-admin-registers-a-machine-reached-only-through-integriq-req-computer-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\ComputerUse;

use OCA\Hermiq\Service\ComputerUse\ComputerTargetRefusal;
use OCA\Hermiq\Service\ComputerUse\ComputerTargetService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;

#[CoversClass(\OCA\Hermiq\Service\ComputerUse\ComputerTargetService::class)]
#[UsesClass(\OCA\Hermiq\Service\ComputerUse\ComputerTargetRefusal::class)]
#[UsesClass(\OCA\Hermiq\Support\FleetAppId::class)]
final class ComputerTargetServiceCoverageTest extends TestCase {

	/**
	 * Ids whose lookup throws.
	 *
	 * @var list<string>
	 */
	private array $throwing = [];

	/**
	 * What the call service returns.
	 *
	 * @var mixed
	 */
	private mixed $response = null;

	/**
	 * An entity with a uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}

	/**
	 * The service over one target ct-1 on source src-1.
	 *
	 * @param array<int, mixed> $rows What findAll returns.
	 *
	 * @return ComputerTargetService
	 */
	private function service(array $rows=[]): ComputerTargetService {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options=null): ?ObjectEntity {
				if (in_array((string)$id, $this->throwing, true) === true) {
					throw new RuntimeException('lookup failed');
				}

				if ($id === 'ct-1' && $options?->schema === 'computertarget') {
					return $this->entity(uuid: 'ct-1', data: ['name' => 'W', 'source' => 'src-1']);
				}

				if ($id === 'src-1' && $options?->schema === 'source') {
					return $this->entity(uuid: 'src-1', data: []);
				}

				return null;
			}
		);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturn($rows);

		$test   = $this;
		$caller = new class ($test) {
			public function __construct(private readonly ComputerTargetServiceCoverageTest $test) {
			}

			public function call(object $source, string $endpoint='', string $method='GET', array $config=[]): mixed {
				return $this->test->response();
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($caller): object {
				if ($id === 'OCA\Integriq\Service\CallService') {
					return $caller;
				}

				throw new RuntimeException('no ' . $id);
			}
		);

		return new ComputerTargetService($objects, $container);
	}

	/**
	 * The response the call service double returns.
	 *
	 * @return mixed
	 */
	public function response(): mixed {
		return $this->response;
	}

	/**
	 * Assert the call is refused with a status.
	 *
	 * @param callable $run    The call.
	 * @param int      $status The expected status.
	 *
	 * @return void
	 */
	private function assertRefused(callable $run, int $status): void {
		try {
			$run();
			self::fail('was answered');
		} catch (ComputerTargetRefusal $refusal) {
			self::assertSame($status, $refusal->getStatus());
		}
	}

	public function testATargetWhoseLookupThrowsIsNotFound(): void {
		$this->throwing = ['ct-1'];
		$this->assertRefused(fn () => $this->service()->get(id: 'ct-1'), 404);
	}

	public function testAnEmptyOrFailingSourceIsRefused(): void {
		$this->assertRefused(fn () => $this->service()->save(data: ['name' => 'W', 'source' => '  ']), 400);

		$this->throwing = ['src-1'];
		$this->assertRefused(fn () => $this->service()->save(data: ['name' => 'W', 'source' => 'src-1']), 400);
		$this->assertRefused(fn () => $this->service()->screenshot(id: 'ct-1'), 409);
	}

	public function testAnAnswerWithoutAJsonBodyIsNoScreenshot(): void {
		$this->response = new class {
			public function getResponse(): array {
				return ['statusCode' => 200, 'body' => 'not json'];
			}
		};
		$this->assertRefused(fn () => $this->service()->screenshot(id: 'ct-1'), 502);
	}

	public function testANonObjectAnswerIsNoScreenshot(): void {
		$this->response = 'plain';
		$this->assertRefused(fn () => $this->service()->screenshot(id: 'ct-1'), 502);
	}

	public function testAnObjectWithoutAResponseIsNoScreenshot(): void {
		$this->response = new stdClass();
		$this->assertRefused(fn () => $this->service()->screenshot(id: 'ct-1'), 502);
	}

	public function testAnEmptyResponseFallsBackToTheCallLogObject(): void {
		$image          = base64_encode('PNG');
		$this->response = new class ($image) {
			public function __construct(private readonly string $image) {
			}

			public function getResponse(): array {
				return [];
			}

			public function getObject(): array {
				return ['response' => ['statusCode' => 200, 'body' => json_encode(['image' => $this->image, 'width' => 8, 'height' => 6])]];
			}
		};

		self::assertSame(
			['image' => $image, 'mimeType' => 'image/png', 'width' => 8, 'height' => 6],
			$this->service()->screenshot(id: 'ct-1')
		);
	}

	public function testAListedRowThatIsNoEntityBecomesAnEmptyRow(): void {
		self::assertSame([[]], $this->service(rows: [new stdClass(), 'skipped'])->list());
	}
}
