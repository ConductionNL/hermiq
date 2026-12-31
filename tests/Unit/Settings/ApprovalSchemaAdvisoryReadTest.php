<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Settings
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The shipped Approval schema keeps advisory rows out of the plain object list.
 *
 * @spec openspec/specs/ai-oversight/spec.md
 */
class ApprovalSchemaAdvisoryReadTest extends TestCase {

    /**
     * Read the `read` rules of the shipped Approval schema.
     *
     * @return array<int, mixed> The read rules
     */
    private function readRules(): array {
        $register = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertArrayHasKey('Approval', $register['components']['schemas']);

        return $register['components']['schemas']['Approval']['authorization']['read'];
    }

    /**
     * An authenticated user without the oversight role never gets an advisory row.
     *
     * @spec openspec/specs/ai-oversight/spec.md#requirement-an-advisory-record-is-readable-only-through-its-subject
     */
    public function testAuthenticatedReadersAreExcludedFromAdvisoryRows(): void {
        $rules = $this->readRules();

        $authenticated = array_values(array_filter(
            $rules,
            static fn ($rule): bool => is_array($rule) && ($rule['group'] ?? null) === 'authenticated'
        ));
        $this->assertNotEmpty($authenticated);
        foreach ($authenticated as $rule) {
            $this->assertArrayHasKey('match', $rule, 'a bare authenticated grant would leak advisory rows');
            $sourceType = $rule['match']['sourceType'];
            $this->assertTrue(
                $sourceType === null || $sourceType === ['$ne' => 'advisory'],
                'authenticated may only read rows with no sourceType or one other than advisory'
            );
        }
        $this->assertNotContains('authenticated', $rules, 'no unconditional authenticated read');
        $this->assertNotContains('public', $rules);
    }

    /**
     * Only the oversight group and administrators read every record.
     */
    public function testOversightGroupAndAdminReadEveryRecord(): void {
        $rules = $this->readRules();

        $this->assertContains('ai-oversight', $rules);
        $this->assertContains('admin', $rules);
    }
}
