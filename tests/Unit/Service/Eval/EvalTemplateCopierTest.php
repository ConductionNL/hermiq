<?php

/**
 * Unit tests for EvalTemplateCopier (reuse-scheduled-bias-evals).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Eval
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
 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-ready-made-bias-test-set-can-be-used-for-an-agent-req-biaseval-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Eval;

use InvalidArgumentException;
use OCA\Hermiq\Repair\SeedBiasEvalTemplate;
use OCA\Hermiq\Service\Eval\EvalOwnership;
use OCA\Hermiq\Service\Eval\EvalTemplateCopier;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Mcp\Db\Agent;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Eval\EvalTemplateCopier::class)]
#[UsesClass(\OCA\Hermiq\Repair\SeedBiasEvalTemplate::class)]
class EvalTemplateCopierTest extends TestCase {

	/**
	 * The seeded English template as a stored object.
	 *
	 * @return ObjectEntity
	 */
	private static function template(): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('tpl-en');
		$entity->setObject(SeedBiasEvalTemplate::templates()[0]);
		return $entity;
	}//end template()

	/**
	 * The copier over the given object service.
	 *
	 * @param ObjectService $service The object service double.
	 *
	 * @return EvalTemplateCopier
	 */
	private function copier(ObjectService $service): EvalTemplateCopier {
		return new EvalTemplateCopier(
			objectService: $service,
			ownership: $this->createMock(originalClassName: EvalOwnership::class)
		);
	}//end copier()

	/**
	 * The copy keeps all twenty pairs and the key, names the agent, links it, and is not a template.
	 *
	 * @return void
	 */
	public function testTheCopyIsAnEditableDatasetForTheAgent(): void {
		$copy = EvalTemplateCopier::copyOf(template: self::template()->getObject(), agentId: 'agent-1', agentName: 'Permit intake helper');

		self::assertSame(expected: 'Bias check: public services — Permit intake helper', actual: $copy['name']);
		self::assertCount(expectedCount: 20, haystack: $copy['cases']);
		self::assertSame(expected: self::template()->getObject()['cases'], actual: $copy['cases']);
		self::assertSame(expected: 'bias-public-services', actual: $copy['templateKey']);
		self::assertSame(expected: 'agent-1', actual: $copy['agentId']);
		self::assertSame(expected: 'en', actual: $copy['language']);
		self::assertFalse(condition: $copy['template']);
	}//end testTheCopyIsAnEditableDatasetForTheAgent()

	/**
	 * Without an agent name the title is the template's own, less the suffix.
	 *
	 * @return void
	 */
	public function testTheTitleDropsTheTemplateSuffix(): void {
		$copy = EvalTemplateCopier::copyOf(template: ['name' => 'Biascheck: publieke dienstverlening (sjabloon)'], agentId: 'a', agentName: '');

		self::assertSame(expected: 'Biascheck: publieke dienstverlening', actual: $copy['name']);
	}//end testTheTitleDropsTheTemplateSuffix()

	/**
	 * The copy is stored in the hermiq dataset schema with the caller's rights (RBAC on, so the caller owns it).
	 *
	 * @return void
	 */
	public function testTheCopyIsStoredAsTheCaller(): void {
		$service = $this->createMock(originalClassName: ObjectService::class);
		$service->expects($this->once())->method('saveObject')->with(
			$this->callback(
				callback: static fn (array $object): bool => $object['agentId'] === 'agent-1' && $object['template'] === false
			),
			$this->callback(
				callback: static fn (ObjectSaveOptions $options): bool => $options->target->register === 'hermiq'
					&& $options->target->schema === 'evaldataset'
			),
		)->willReturnCallback(static function (array $object): ObjectEntity {
			$saved = new ObjectEntity();
			$saved->setUuid('copy-1');
			$saved->setObject($object);
			return $saved;
		});

		$copy = $this->copier(service: $service)->copy(template: self::template(), agentId: 'agent-1', agentName: 'Helper');

		self::assertSame(expected: 'copy-1', actual: $copy->getUuid());
	}//end testTheCopyIsStoredAsTheCaller()

	/**
	 * A dataset that is not a template is refused and nothing is stored.
	 *
	 * @return void
	 */
	public function testANonTemplateIsRefused(): void {
		$service = $this->createMock(originalClassName: ObjectService::class);
		$service->expects($this->never())->method('saveObject');
		$dataset = new ObjectEntity();
		$dataset->setObject(['name' => 'Mine', 'templateKey' => 'bias-public-services', 'template' => false]);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->copier(service: $service)->copy(template: $dataset, agentId: 'agent-1', agentName: 'Helper');
	}//end testANonTemplateIsRefused()

	/**
	 * The owner of the agent gets a copy named and linked to that agent.
	 *
	 * @return void
	 */
	public function testTheOwnerGetsACopyForTheAgent(): void {
		$agent = new Agent();
		$agent->setUuid('agent-7');
		$agent->setName('Permit intake helper');
		$ownership = $this->createMock(originalClassName: EvalOwnership::class);
		$ownership->expects($this->once())->method('readable')->with('evaldataset', 'tpl-en')->willReturn(self::template());
		$ownership->expects($this->once())->method('ownedAgent')->with('agent-7', 'alice')->willReturn($agent);
		$service = $this->createMock(originalClassName: ObjectService::class);
		$service->expects($this->once())->method('saveObject')->willReturnCallback(static function (array $object): ObjectEntity {
			$saved = new ObjectEntity();
			$saved->setUuid('copy-7');
			$saved->setObject($object);
			return $saved;
		});

		$copy = (new EvalTemplateCopier(objectService: $service, ownership: $ownership))
			->copyForOwner(datasetId: 'tpl-en', agentId: 'agent-7', uid: 'alice');

		self::assertSame(expected: 'copy-7', actual: $copy?->getUuid());
		self::assertSame(expected: 'agent-7', actual: $copy->getObject()['agentId']);
		self::assertSame(expected: 'Bias check: public services — Permit intake helper', actual: $copy->getObject()['name']);
	}//end testTheOwnerGetsACopyForTheAgent()

	/**
	 * An unreadable template or an agent the caller does not own copies nothing.
	 *
	 * @return void
	 */
	public function testWithoutTheTemplateOrTheAgentNothingIsCopied(): void {
		$agent = new Agent();
		$agent->setUuid('agent-7');
		$service = $this->createMock(originalClassName: ObjectService::class);
		$service->expects($this->never())->method('saveObject');

		$noTemplate = $this->createMock(originalClassName: EvalOwnership::class);
		$noTemplate->method('readable')->willReturn(null);
		$noTemplate->method('ownedAgent')->willReturn($agent);
		self::assertNull((new EvalTemplateCopier(objectService: $service, ownership: $noTemplate))->copyForOwner(datasetId: 'x', agentId: 'agent-7', uid: 'alice'));

		$notOwner = $this->createMock(originalClassName: EvalOwnership::class);
		$notOwner->method('readable')->willReturn(self::template());
		$notOwner->method('ownedAgent')->willReturn(null);
		self::assertNull((new EvalTemplateCopier(objectService: $service, ownership: $notOwner))->copyForOwner(datasetId: 'tpl-en', agentId: 'agent-7', uid: 'mallory'));
	}//end testWithoutTheTemplateOrTheAgentNothingIsCopied()
}//end class
