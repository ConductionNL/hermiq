<?php

/**
 * Unit tests for the stored shape of a quarantined skill.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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
 * @spec openspec/specs/skills-marketplace/spec.md#requirement-quarantine-security-scan-on-install
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\QuarantinedSkillRecord;
use PHPUnit\Framework\TestCase;

/**
 * A fresh install is quarantined, carries its scan report and keeps its source url only when it has one.
 */
class QuarantinedSkillRecordTest extends TestCase
{

    /**
     * The package, install facts and scan end up on the object.
     *
     * @return void
     */
    public function testBuildQuarantinesAndKeepsTheSourceUrlWhenGiven(): void
    {
        $parsed  = ['name' => 'Triage', 'description' => 'd', 'frontmatter' => ['a' => 1], 'body' => 'b', 'files' => []];
        $install = ['source' => 'marketplace', 'reason' => 'new', 'createdBy' => 'alice', 'sourceUrl' => 'https://x/y', 'now' => '2026-12-22'];
        $object  = (new QuarantinedSkillRecord())->build(parsed: $parsed, install: $install, scan: ['verdict' => 'clean']);

        self::assertSame('quarantined', $object['state']);
        self::assertSame('Triage', $object['name']);
        self::assertSame(['verdict' => 'clean'], $object['scanReport']);
        self::assertSame('https://x/y', $object['sourceUrl']);
        self::assertSame('2026-12-22', $object['sourceUpdatedAt']);

        $install['sourceUrl'] = '';
        $local = (new QuarantinedSkillRecord())->build(parsed: $parsed, install: $install, scan: []);
        self::assertArrayNotHasKey('sourceUrl', $local);
        self::assertArrayNotHasKey('sourceUpdatedAt', $local);
    }//end testBuildQuarantinesAndKeepsTheSourceUrlWhenGiven()
}//end class
