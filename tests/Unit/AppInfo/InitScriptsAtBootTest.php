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
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\AppInfo;

use OCA\Hermiq\AppInfo\Application;
use OCP\AppFramework\Bootstrap\IBootContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Nextcloud adds an app's translations with its first script, in the language it
 * resolves at that moment. Added in register(), before any user is known, that
 * was the browser's language: an English user on a Dutch browser read Hermiq in
 * Dutch (pixel pass against HmAdmin, 30 Nov 2026).
 */
#[CoversClass(\OCA\Hermiq\AppInfo\Application::class)]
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

			/**
			 * Skip the app container: only the queue is under test.
			 *
			 * @return void
			 */
			public function __construct() {
			}

			/**
			 * Ask for a bundle the way register() does.
			 *
			 * @param string $suffix The bundle name after the app id.
			 *
			 * @return void
			 */
			public function queue(string $suffix): void {
				$this->addInitScript(suffix: $suffix);
			}

			/**
			 * Record the bundle instead of adding it to a page.
			 *
			 * @param string $suffix The bundle name after the app id.
			 *
			 * @return void
			 */
			protected function attachInitScript(string $suffix): void {
				$this->attached[] = $suffix;
			}
		};
	}//end recordingApplication()

	/**
	 * A bundle asked for in register() waits for boot().
	 *
	 * @return void
	 */
	public function testABundleAskedForInRegisterIsNotAddedBeforeBoot(): void {
		$app = $this->recordingApplication();
		$app->queue('-agent-leaf');
		$app->queue('-companion');

		$this->assertSame(expected: [], actual: $app->attached);
	}//end testABundleAskedForInRegisterIsNotAddedBeforeBoot()

	/**
	 * boot() adds every queued bundle, in order, and only once.
	 *
	 * @return void
	 */
	public function testBootAddsEveryQueuedBundleInOrderOnce(): void {
		$app = $this->recordingApplication();
		$app->queue('-agent-leaf');
		$app->queue('-companion');

		$app->boot(context: $this->createMock(originalClassName: IBootContext::class));
		$app->boot(context: $this->createMock(originalClassName: IBootContext::class));

		$this->assertSame(expected: ['-agent-leaf', '-companion'], actual: $app->attached);
	}//end testBootAddsEveryQueuedBundleInOrderOnce()
}//end class
