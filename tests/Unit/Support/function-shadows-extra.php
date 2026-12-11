<?php

/**
 * More namespaced pass-through shadows, in the format of function-shadows.php.
 *
 * Required at the end of function-shadows.php. Kept apart so a second coverage
 * helper can add shadows without editing the same file; each shadow keeps its
 * own `function_exists()` guard, so a namespace/function pair already declared
 * in function-shadows.php is simply skipped here.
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
