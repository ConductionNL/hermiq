<?php

/**
 * Tests for ObjectSaver.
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

use OCA\Hermiq\Service\ObjectSaver;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * ObjectSaver passes the object, its address and the flags given to the object service.
 */
#[CoversClass(ObjectSaver::class)]
final class ObjectSaverTest extends TestCase {

	/**
	 * A create passes no uuid and no flags.
	 *
	 * @return void
	 */
	public function testACreatePassesTheAddressOnly(): void {
		$service = new class {
			/** @var array<string, mixed> */
			public array $call = [];

			/**
			 * Record the call.
			 *
			 * @param array<string, mixed> $object  The object.
			 * @param ObjectSaveOptions    $options The options.
			 * @param bool|null            $_rbac   RBAC.
			 *
			 * @return string
			 */
			public function saveObject(array $object, ObjectSaveOptions $options, ?bool $_rbac=null, ?bool $_multitenancy=null): string {
				$this->call = ['object' => $object, 'register' => $options->target->register, 'schema' => $options->target->schema, 'uuid' => $options->uuid, 'rbac' => $_rbac, 'multitenancy' => $_multitenancy];
				return 'saved';
			}
		};

		$this->assertSame('saved', (new ObjectSaver())->save(objectService: $service, object: ['a' => 1], target: new ObjectFindTarget(register: 'hermiq', schema: 'agent')));
		$this->assertSame(['object' => ['a' => 1], 'register' => 'hermiq', 'schema' => 'agent', 'uuid' => null, 'rbac' => null, 'multitenancy' => null], $service->call);
	}//end testACreatePassesTheAddressOnly()

	/**
	 * An update passes the uuid and the flags given.
	 *
	 * @return void
	 */
	public function testAnUpdatePassesTheUuidAndTheFlags(): void {
		$service = new class {
			/** @var array<string, mixed> */
			public array $call = [];

			/**
			 * Record the call.
			 *
			 * @param array<string, mixed> $object  The object.
			 * @param ObjectSaveOptions    $options The options.
			 * @param bool|null            $_rbac   RBAC.
			 *
			 * @return string
			 */
			public function saveObject(array $object, ObjectSaveOptions $options, ?bool $_rbac=null, ?bool $_multitenancy=null): string {
				$this->call = ['uuid' => $options->uuid, 'rbac' => $_rbac, 'multitenancy' => $_multitenancy];
				return 'saved';
			}
		};

		(new ObjectSaver())->save(objectService: $service, object: [], target: new ObjectFindTarget(register: 1, schema: 2), options: ['uuid' => 'u-1', 'rbac' => false, 'multitenancy' => false]);
		$this->assertSame(['uuid' => 'u-1', 'rbac' => false, 'multitenancy' => false], $service->call);
	}//end testAnUpdatePassesTheUuidAndTheFlags()
}//end class
