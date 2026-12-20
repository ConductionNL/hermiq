<?php

/**
 * Unit tests for ApprovalScreen.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Approval
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Approval;

use OCA\Hermiq\Kernel\Contracts\ComputerUseServiceInterface;
use OCA\Hermiq\Mcp\ComputerToolDescriptors;
use OCA\Hermiq\Service\Approval\ApprovalScreen;
use PHPUnit\Framework\TestCase;

/**
 * The screen a reviewer sees for a pending computer action.
 */
final class ApprovalScreenTest extends TestCase {

	/**
	 * No computer use, or an approval that is not a computer action, has no screen.
	 *
	 * @return void
	 */
	public function testNoScreenWithoutComputerUseOrForANonComputerTool(): void {
		$this->assertNull(actual: (new ApprovalScreen())->read(['toolId' => ComputerToolDescriptors::CLICK], 'alice'));

		$computer = $this->createMock(originalClassName: ComputerUseServiceInterface::class);
		$computer->expects($this->never())->method('invoke');
		$this->assertNull(actual: (new ApprovalScreen(computerUse: $computer))->read(['toolId' => 'hermiq.talkPost'], 'alice'));
	}//end testNoScreenWithoutComputerUseOrForANonComputerTool()

	/**
	 * The screenshot is taken on the action's target as the reviewer, with the action's point.
	 *
	 * @return void
	 */
	public function testTheScreenCarriesTheActionsPoint(): void {
		$computer = $this->createMock(originalClassName: ComputerUseServiceInterface::class);
		$computer->expects($this->once())->method('invoke')
			->with('bob', ComputerToolDescriptors::SCREENSHOT, ['target' => 'pc-1'])
			->willReturn(['image' => 'AAA', 'mimeType' => 'image/jpeg', 'width' => 800, 'height' => 600]);

		$screen = (new ApprovalScreen(computerUse: $computer))->read(
			['toolId' => ComputerToolDescriptors::CLICK, 'toolArguments' => ['target' => 'pc-1', 'x' => 12, 'y' => '34']],
			'bob'
		);

		$this->assertSame(
			expected: ['image' => 'AAA', 'mimeType' => 'image/jpeg', 'width' => 800, 'height' => 600, 'x' => 12, 'y' => 34],
			actual: $screen
		);
	}//end testTheScreenCarriesTheActionsPoint()

	/**
	 * A coordinate that is not a whole number is no point; defaults fill a sparse screenshot.
	 *
	 * @return void
	 */
	public function testANonNumericCoordinateIsNoPoint(): void {
		$computer = $this->createMock(originalClassName: ComputerUseServiceInterface::class);
		$computer->method('invoke')->willReturn([]);

		$screen = (new ApprovalScreen(computerUse: $computer))->read(
			['toolId' => ComputerToolDescriptors::TYPE, 'toolArguments' => ['x' => '1.5', 'y' => 'top']],
			'bob'
		);

		$this->assertSame(
			expected: ['image' => '', 'mimeType' => 'image/png', 'width' => 0, 'height' => 0, 'x' => null, 'y' => null],
			actual: $screen
		);
	}//end testANonNumericCoordinateIsNoPoint()

	/**
	 * A machine that cannot be read answers an error.
	 *
	 * @return void
	 */
	public function testAnUnreadableMachineAnswersAnError(): void {
		$computer = $this->createMock(originalClassName: ComputerUseServiceInterface::class);
		$computer->method('invoke')->willReturn(['error' => ['message' => 'offline']]);

		$screen = (new ApprovalScreen(computerUse: $computer))->read(['toolId' => ComputerToolDescriptors::KEY], 'bob');

		$this->assertSame(expected: ['error' => 'offline'], actual: $screen);
	}//end testAnUnreadableMachineAnswersAnError()
}//end class
