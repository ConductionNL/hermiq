<?php

/**
 * Namespaced pass-through shadows of global functions, switched by FunctionShadow.
 *
 * Loaded from the test bootstraps right after the autoloader, before any lib
 * class runs: PHP caches where an unqualified call resolves the first time it
 * runs, so a shadow declared later would never be seen.
 *
 * Every shadow passes straight through to the global function unless a test
 * sets an override with FunctionShadow::override(); tests reset in tearDown().
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair {

	use OCA\Hermiq\Tests\Unit\Support\FunctionShadow;

	if (function_exists('OCA\\Hermiq\\Repair\\file_exists') === false) {
		/**
		 * Shadow of \file_exists().
		 *
		 * @param mixed ...$args The call's arguments.
		 *
		 * @return mixed
		 */
		function file_exists(mixed ...$args): mixed {
			return FunctionShadow::call('file_exists', $args);
		}
	}

	if (function_exists('OCA\\Hermiq\\Repair\\file_get_contents') === false) {
		/**
		 * Shadow of \file_get_contents().
		 *
		 * @param mixed ...$args The call's arguments.
		 *
		 * @return mixed
		 */
		function file_get_contents(mixed ...$args): mixed {
			return FunctionShadow::call('file_get_contents', $args);
		}
	}

	if (function_exists('OCA\\Hermiq\\Repair\\glob') === false) {
		/**
		 * Shadow of \glob().
		 *
		 * @param mixed ...$args The call's arguments.
		 *
		 * @return mixed
		 */
		function glob(mixed ...$args): mixed {
			return FunctionShadow::call('glob', $args);
		}
	}

}

namespace OCA\Hermiq\Service\Chat {

	use OCA\Hermiq\Tests\Unit\Support\FunctionShadow;

	if (function_exists('OCA\\Hermiq\\Service\\Chat\\file_get_contents') === false) {
		/**
		 * Shadow of \file_get_contents().
		 *
		 * @param mixed ...$args The call's arguments.
		 *
		 * @return mixed
		 */
		function file_get_contents(mixed ...$args): mixed {
			return FunctionShadow::call('file_get_contents', $args);
		}
	}

}

namespace OCA\Hermiq\Service\Approval {

	use OCA\Hermiq\Tests\Unit\Support\FunctionShadow;

	if (function_exists('OCA\\Hermiq\\Service\\Approval\\class_exists') === false) {
		/**
		 * Shadow of \class_exists().
		 *
		 * @param mixed ...$args The call's arguments.
		 *
		 * @return mixed
		 */
		function class_exists(mixed ...$args): mixed {
			return FunctionShadow::call('class_exists', $args);
		}
	}

}

namespace OCA\Hermiq\Service\Credential {

	use OCA\Hermiq\Tests\Unit\Support\FunctionShadow;

	if (function_exists('OCA\\Hermiq\\Service\\Credential\\class_exists') === false) {
		/**
		 * Shadow of \class_exists().
		 *
		 * @param mixed ...$args The call's arguments.
		 *
		 * @return mixed
		 */
		function class_exists(mixed ...$args): mixed {
			return FunctionShadow::call('class_exists', $args);
		}
	}

}

namespace OCA\Hermiq\Service {

	use OCA\Hermiq\Tests\Unit\Support\FunctionShadow;

	if (function_exists('OCA\\Hermiq\\Service\\sleep') === false) {
		/**
		 * Shadow of \sleep().
		 *
		 * @param mixed ...$args The call's arguments.
		 *
		 * @return mixed
		 */
		function sleep(mixed ...$args): mixed {
			return FunctionShadow::call('sleep', $args);
		}
	}

}

namespace {

	// Shadows added by other coverage helpers live in their own file, so two
	// helpers never edit the same lines.
	require_once __DIR__ . '/function-shadows-extra.php';

}
