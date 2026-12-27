<?php

/**
 * SkillMarketplaceService edge paths: unnamed installs, absent skills, the hub seam
 * and the curator's handling of missing or unparseable dates.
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
 * @spec openspec/changes/skills-marketplace/tasks.md#task-6-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\SkillIdentityResolver;
use OCA\Hermiq\Service\SkillMarketplaceService;
use OCA\Hermiq\Service\SkillSerializer;
use OCA\Hermiq\Service\SkillService;
use OCA\Hermiq\Service\SkillUpsertPolicy;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ContentScanService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Edge paths of the marketplace service.
 */
#[CoversClass(\OCA\Hermiq\Service\SkillMarketplaceService::class)]
#[UsesClass(\OCA\Hermiq\Support\FleetAppId::class)]
#[UsesClass(\OCA\Hermiq\Service\QuarantinedSkillRecord::class)]
final class SkillMarketplaceServiceCoverageTest extends TestCase {

	/**
	 * Saved payloads.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * A skill entity.
	 *
	 * @param string               $uuid    The uuid.
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return ObjectEntity
	 */
	private function skill(string $uuid, array $payload): ObjectEntity {
		$e = new ObjectEntity();
		$e->setUuid($uuid);
		$e->setObject($payload);
		return $e;
	}//end skill()

	/**
	 * The service over doubles.
	 *
	 * @param array<string, mixed>          $o Overrides: serializer, skillService, container, skills, severity.
	 *
	 * @return SkillMarketplaceService
	 */
	private function service(array $o = []): SkillMarketplaceService {
		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->method('setRegister')->willReturnSelf();
		$objectService->method('setSchema')->willReturnSelf();
		$objectService->method('findAll')->willReturn(($o['skills'] ?? []));
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object): ObjectEntity {
				$this->saved[] = $object;
				return new ObjectEntity();
			}
		);

		$severity = ($o['severity'] ?? ContentScanService::SEVERITY_CLEAN);
		$scanner = $this->createMock(originalClassName: ContentScanService::class);
		$scanner->method('scan')->willReturnCallback(
			function (string $content) use ($severity): array {
				$this->saved[] = ['scanned' => $content];
				return ['severity' => $severity, 'findings' => [['reason' => 'r']], 'safe' => false];
			}
		);

		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueInt')->willReturn(0);

		return new SkillMarketplaceService(
			$objectService,
			($o['skillService'] ?? $this->createMock(originalClassName: SkillService::class)),
			($o['serializer'] ?? $this->createMock(originalClassName: SkillSerializer::class)),
			$scanner,
			$this->createMock(originalClassName: SkillIdentityResolver::class),
			$this->createMock(originalClassName: SkillUpsertPolicy::class),
			$config,
			($o['container'] ?? $this->createMock(originalClassName: ContainerInterface::class)),
			$this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end service()

	/**
	 * A nameless package installs as "Untitled skill"; a suspicious verdict is in the reason,
	 * and non-array auxiliary entries are ignored by the scan.
	 *
	 * @return void
	 */
	public function testAnUnnamedSuspiciousInstall(): void {
		$serializer = $this->createMock(originalClassName: SkillSerializer::class);
		$serializer->method('toDirectoryMap')->willReturn([]);
		$serializer->method('fromPackageFiles')->willReturn(
			['frontmatter' => '', 'body' => 'BODY', 'name' => '', 'description' => '', 'files' => ['junk', ['content' => 'AUX']]]
		);

		$this->service(o: ['serializer' => $serializer, 'severity' => ContentScanService::SEVERITY_SUSPICIOUS])
			->installFromSource(package: '---', source: 'hub', createdBy: 'alice');

		$this->assertSame(['scanned' => "BODY\nAUX"], $this->saved[0]);
		$this->assertSame('Untitled skill', $this->saved[1]['name']);
		$this->assertStringContainsString('1 suspicious pattern(s)', $this->saved[1]['quarantineReason']);
	}//end testAnUnnamedSuspiciousInstall()

	/**
	 * Approving an absent skill is null; a skill that is not quarantined comes back unchanged.
	 *
	 * @return void
	 */
	public function testApproveIgnoresAbsentAndNonQuarantinedSkills(): void {
		$active = $this->skill(uuid: 's2', payload: ['state' => 'active']);
		$skills = $this->createMock(originalClassName: SkillService::class);
		$skills->method('getSkill')->willReturnMap([['s1', null], ['s2', $active]]);
		$service = $this->service(o: ['skillService' => $skills]);

		$this->assertNull($service->approveQuarantined(skillId: 's1'));
		$this->assertSame($active, $service->approveQuarantined(skillId: 's2'));
		$this->assertSame([], $this->saved);
	}//end testApproveIgnoresAbsentAndNonQuarantinedSkills()

	/**
	 * Publishing an absent skill is not_found; with the connector present but no hub, hub_unconfigured.
	 *
	 * @return void
	 */
	public function testPublishNotFoundAndUnconfiguredHub(): void {
		$skills = $this->createMock(originalClassName: SkillService::class);
		$skills->method('getSkill')->willReturnCallback(
			fn (string $skillId): ?ObjectEntity => ($skillId === 'x' ? null : $this->skill(uuid: $skillId, payload: []))
		);
		$skills->method('exportSkill')->willReturn('12345');
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn(new \stdClass());
		$service = $this->service(o: ['skillService' => $skills, 'container' => $container]);

		$this->assertSame('not_found', $service->publishToHub(skillId: 'x', hubId: 'h')['error']['code']);
		$result = $service->publishToHub(skillId: 's1', hubId: 'clawhub');
		$this->assertSame('hub_unconfigured', $result['error']['code']);
		$this->assertStringContainsString('"clawhub"', $result['error']['message']);
		$this->assertSame(5, $result['packageBytes']);
	}//end testPublishNotFoundAndUnconfiguredHub()

	/**
	 * A missing or unparseable activity date makes a skill eligible; an unparseable date is
	 * normalised to null on save.
	 *
	 * @return void
	 */
	public function testCuratorTreatsMissingAndBadDatesAsEligible(): void {
		$service = $this->service(o: ['skills' => [
			$this->skill(uuid: 'a', payload: ['state' => 'active']),
			$this->skill(uuid: 'b', payload: ['state' => 'active', 'lastActivityAt' => 'not a date at all']),
			$this->skill(uuid: 'c', payload: ['state' => 'stale', 'staleSince' => 'garbage-date']),
		]]);

		$summary = $service->curate();

		$this->assertSame(['scanned' => 3, 'staled' => 2, 'archived' => 1], $summary);
		$this->assertNull($this->saved[1]['lastActivityAt']);
		$this->assertSame('archived', $this->saved[2]['state']);
		$this->assertNull($this->saved[2]['staleSince']);
	}//end testCuratorTreatsMissingAndBadDatesAsEligible()
}//end class
