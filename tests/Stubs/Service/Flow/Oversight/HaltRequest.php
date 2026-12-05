<?php

/**
 * Test stub of OpenRegister's HaltRequest (organisation-capability-halt).
 *
 * Mirrors the real constructor; resolves only when OpenRegister is absent.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Flow\Oversight;

final class HaltRequest {

	public function __construct(
		public readonly string $organisation,
		public readonly string $app,
		public readonly string $reason,
		public readonly string $nodeTypePrefix = '',
	) {
	}
}
