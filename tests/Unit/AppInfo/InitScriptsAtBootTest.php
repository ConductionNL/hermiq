<?php

/**
 * Hermiq's every-page bundles are added at boot, when the user's language is known.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md#2-live
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\AppInfo;

use OCA\Hermiq\AppInfo\Application;
use OCP\AppFramework\Bootstrap\IBootContext;
use PHPUnit\Framework\TestCase;

/**
 * Nextcloud adds an app's translations with its first script, in the language it
 * resolves at that moment. Added in register(), before any user is known, that
 * was the browser's language: an English user on a Dutch browser read Hermiq in
 * Dutch (pixel pass against HmBeheer, 30 Nov 2026).
 *
 * @covers \OCA\Hermiq\AppInfo\Application
 */
class InitScriptsAtBootTest extends TestCase {

	/**
	 * An Application that records what it puts on the page.
	 *
	 * @return Application
	 */
	private function recordingApplication(): Application {
		return new class extends Application {
			/** @var list<string> */
			public array $attached = [];

			public function __construct() {
			}

			public function queue(string $suffix): void {
				$this->addInitScript(suffix: $suffix);
			}

			protected function attachInitScript(string $suffix): void {
				$this->attached[] = $suffix;
			}
		};
	}//end recordingApplication()

	public function testABundleAskedForInRegisterIsNotAddedBeforeBoot(): void {
		$app = $this->recordingApplication();
		$app->queue('-agent-leaf');
		$app->queue('-companion');

		$this->assertSame([], $app->attached);
	}//end testABundleAskedForInRegisterIsNotAddedBeforeBoot()

	public function testBootAddsEveryQueuedBundleInOrderOnce(): void {
		$app = $this->recordingApplication();
		$app->queue('-agent-leaf');
		$app->queue('-companion');

		$app->boot($this->createMock(IBootContext::class));
		$app->boot($this->createMock(IBootContext::class));

		$this->assertSame(['-agent-leaf', '-companion'], $app->attached);
	}//end testBootAddsEveryQueuedBundleInOrderOnce()
}//end class
