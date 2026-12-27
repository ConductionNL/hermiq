<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\Schedule
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use OCA\Hermiq\Service\Schedule\ScheduleFlowPublisher;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\FlowVersion;
use OCA\OpenRegister\Service\Flow\FlowVersionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Publishing and drafting a mirror flow's head only when its lifecycle needs it.
 */
#[CoversClass(\OCA\Hermiq\Service\Schedule\ScheduleFlowPublisher::class)]
class ScheduleFlowPublisherTest extends TestCase {

	/**
	 * A publisher whose container answers this version service.
	 *
	 * @param FlowVersionService $versions The version service.
	 *
	 * @return ScheduleFlowPublisher
	 */
	private function publisher(FlowVersionService $versions): ScheduleFlowPublisher {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($versions);

		return new ScheduleFlowPublisher(container: $container);
	}//end publisher()

	/**
	 * A flow in this lifecycle state.
	 *
	 * @param string $status The lifecycle status.
	 *
	 * @return Flow
	 */
	private static function flow(string $status): Flow {
		$flow = new Flow();
		$flow->setLifecycleStatus($status);
		return $flow;
	}//end flow()

	/**
	 * An already-published head is neither drafted nor published again.
	 *
	 * @return void
	 */
	public function testAPublishedHeadIsLeftAlone(): void {
		$versions = $this->createMock(FlowVersionService::class);
		$versions->expects($this->never())->method('createDraft');
		$versions->expects($this->never())->method('publish');

		$this->publisher(versions: $versions)->publishHead(flow: self::flow(FlowVersion::STATUS_PUBLISHED));
	}//end testAPublishedHeadIsLeftAlone()

	/**
	 * Only a published head is drafted before a redefinition.
	 *
	 * @return void
	 */
	public function testOnlyAPublishedHeadIsDraftedForRedefinition(): void {
		$published = self::flow(FlowVersion::STATUS_PUBLISHED);
		$versions = $this->createMock(FlowVersionService::class);
		$versions->expects($this->once())->method('createDraft')->with($published);
		$publisher = $this->publisher(versions: $versions);

		$publisher->draftForRedefinition(flow: self::flow(FlowVersion::STATUS_DRAFT));
		$publisher->draftForRedefinition(flow: $published);
	}//end testOnlyAPublishedHeadIsDraftedForRedefinition()
}//end class
