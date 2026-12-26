<?php

/**
 * Hermiq QuarantinedSkillRecord.
 *
 * The stored shape of a freshly installed, quarantined skill.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

/**
 * The object a freshly installed skill is stored as: quarantined, with its scan report.
 *
 * @spec openspec/changes/archive/2026-09-06-skills-marketplace/tasks.md#2-skillmarketplaceservice
 */
class QuarantinedSkillRecord
{

    /**
     * The object to store for a new, quarantined skill.
     *
     * @param array<string, mixed>  $parsed  The parsed package, with the effective `name`.
     * @param array<string, string> $install The install facts: source, reason, createdBy, sourceUrl and now.
     * @param array<string, mixed>  $scan    The scan report.
     *
     * @return array<string, mixed> The skill object.
     *
     * @spec openspec/changes/archive/2026-09-06-skills-marketplace/tasks.md#2-skillmarketplaceservice
     */
    public function build(array $parsed, array $install, array $scan): array
    {
        $object = [
            'name'             => $parsed['name'],
            'description'      => $parsed['description'],
            'frontmatter'      => $parsed['frontmatter'],
            'body'             => $parsed['body'],
            'files'            => $parsed['files'],
            'state'            => 'quarantined',
            'source'           => $install['source'],
            'quarantineReason' => $install['reason'],
            'scanReport'       => $scan,
            'lastActivityAt'   => $install['now'],
            'createdBy'        => $install['createdBy'],
            'installedOn'      => [],
        ];

        if ($install['sourceUrl'] !== '') {
            $object['sourceUrl']       = $install['sourceUrl'];
            $object['sourceUpdatedAt'] = $install['now'];
        }

        return $object;
    }//end build()
}//end class
