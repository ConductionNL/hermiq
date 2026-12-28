<?php

/**
 * Unit tests for EvalTemplateGuardListener (reuse-scheduled-bias-evals).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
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

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Listener\EvalTemplateGuardListener;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Hermiq\Listener\EvalTemplateGuardListener::class)]
class EvalTemplateGuardListenerTest extends TestCase {

	/**
	 * The listener, with schema 7 being hermiq's evaldataset and schema 8 another schema.
	 *
	 * @param string $register The slug register 3 resolves to.
	 *
	 * @return EvalTemplateGuardListener
	 */
	private function listener(string $register = 'hermiq'): EvalTemplateGuardListener {
		$dataset = new Schema();
		$dataset->setSlug('evaldataset');
		$other = new Schema();
		$other->setSlug('agent');
		$schemas = $this->createMock(originalClassName: SchemaMapper::class);
		$schemas->method('find')->willReturnMap([[7, $dataset], [8, $other]]);

		$registerEntity = new Register();
		$registerEntity->setSlug($register);
		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$registers->method('find')->willReturn($registerEntity);

		return new EvalTemplateGuardListener(
			schemaMapper: $schemas,
			registerMapper: $registers,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end listener()

	/**
	 * A dataset object.
	 *
	 * @param array<string, mixed> $data   Its fields.
	 * @param string               $schema The schema id or slug.
	 *
	 * @return ObjectEntity
	 */
	private static function dataset(array $data, string $schema = '7'): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid('tpl-1');
		$object->setSchema($schema);
		$object->setRegister('3');
		$object->setObject(array_merge(['name' => 'Bias check: public services (template)'], $data));
		return $object;
	}//end dataset()

	/**
	 * An edit of a stored template is refused, with the reason.
	 *
	 * @return void
	 */
	public function testAnEditOfATemplateIsRefused(): void {
		$event = new ObjectUpdatingEvent(self::dataset(data: ['template' => true, 'name' => 'Renamed']), self::dataset(data: ['template' => true]));

		$this->listener()->handle($event);

		self::assertTrue(condition: $event->isPropagationStopped());
		self::assertSame(expected: ['template' => EvalTemplateGuardListener::REFUSED], actual: $event->getErrors());
	}//end testAnEditOfATemplateIsRefused()

	/**
	 * Clearing the template flag is an edit of a template too, and is refused.
	 *
	 * @return void
	 */
	public function testUnmarkingATemplateIsRefused(): void {
		$event = new ObjectUpdatingEvent(self::dataset(data: ['template' => false]), self::dataset(data: ['template' => true]));

		$this->listener()->handle($event);

		self::assertTrue(condition: $event->isPropagationStopped());
	}//end testUnmarkingATemplateIsRefused()

	/**
	 * A copy of a template, or any other dataset, stays editable.
	 *
	 * @return void
	 */
	public function testAnOrdinaryDatasetStaysEditable(): void {
		$copy  = ['template' => false, 'templateKey' => 'bias-public-services'];
		$event = new ObjectUpdatingEvent(self::dataset(data: $copy + ['name' => 'Mine']), self::dataset(data: $copy));

		$this->listener()->handle($event);

		self::assertFalse(condition: $event->isPropagationStopped());
		self::assertSame(expected: [], actual: $event->getErrors());
	}//end testAnOrdinaryDatasetStaysEditable()

	/**
	 * An update without a stored object to compare with is left alone.
	 *
	 * @return void
	 */
	public function testAnUpdateWithoutAStoredObjectIsLeftAlone(): void {
		$event = new ObjectUpdatingEvent(self::dataset(data: ['template' => true]), null);

		$this->listener()->handle($event);

		self::assertFalse(condition: $event->isPropagationStopped());
		self::assertSame(expected: [], actual: $event->getErrors());
	}//end testAnUpdateWithoutAStoredObjectIsLeftAlone()

	/**
	 * Another schema's object with a template field is not hermiq's dataset.
	 *
	 * @return void
	 */
	public function testAnotherSchemasObjectIsLeftAlone(): void {
		$event = new ObjectUpdatingEvent(self::dataset(data: ['template' => true], schema: '8'), self::dataset(data: ['template' => true], schema: '8'));

		$this->listener()->handle($event);

		self::assertFalse(condition: $event->isPropagationStopped());
	}//end testAnotherSchemasObjectIsLeftAlone()

	/**
	 * A schema slugged evaldataset in another app's register is left alone.
	 *
	 * @return void
	 */
	public function testAnotherRegistersDatasetIsLeftAlone(): void {
		$event = new ObjectUpdatingEvent(self::dataset(data: ['template' => true]), self::dataset(data: ['template' => true]));

		$this->listener(register: 'otherapp')->handle($event);

		self::assertFalse(condition: $event->isPropagationStopped());
	}//end testAnotherRegistersDatasetIsLeftAlone()

	/**
	 * A create is not an edit: the seed stores the template through it.
	 *
	 * @return void
	 */
	public function testACreateIsNotRefused(): void {
		$event = new ObjectCreatingEvent(self::dataset(data: ['template' => true]));

		$this->listener()->handle($event);

		self::assertFalse(condition: $event->isPropagationStopped());
	}//end testACreateIsNotRefused()
}//end class
