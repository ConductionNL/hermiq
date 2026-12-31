<?php

/**
 * Tests for RunProviderRecord: what a turn records about the providers it called.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\RunProviderRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers the disclosure that names the providers that received the prompt, and the reference answers.
 */
#[CoversClass(RunProviderRecord::class)]
class RunProviderRecordTest extends TestCase
{
    /**
     * Without a disclosure there is nothing to extend, even when attempts were recorded.
     *
     * @return void
     */
    public function testNoDisclosureStaysNull(): void
    {
        $record = new RunProviderRecord();
        $record->recordAttempt('openai', 'gpt', 'ok', '', 10, true);

        self::assertNull(actual: $record->disclosure());
    }

    /**
     * A disclosure without attempts is returned as recorded.
     *
     * @return void
     */
    public function testDisclosureWithoutAttemptsIsUnchanged(): void
    {
        $record = new RunProviderRecord();
        $record->recordDisclosure(['feature' => 'chat']);

        self::assertSame(expected: 'chat', actual: $record->disclosure()['feature']);
        self::assertArrayNotHasKey(key: 'receivedBy', array: $record->disclosure());
    }

    /**
     * Once a turn has attempts, the disclosure names each provider that received the prompt, once.
     *
     * @return void
     */
    public function testDisclosureNamesProvidersThatReceivedThePrompt(): void
    {
        $record = new RunProviderRecord();
        $record->recordDisclosure(['feature' => 'chat']);
        $record->recordAttempt('openai', 'gpt', 'failed', 'timeout', 10, true);
        $record->recordAttempt('openai', 'gpt', 'ok', '', 12, true);
        $record->recordAttempt('anthropic', 'claude', 'refused', 'policy', 1, false);

        $disclosure = $record->disclosure();

        self::assertSame(expected: 'chat', actual: $disclosure['feature']);
        self::assertSame(expected: [['provider' => 'openai', 'model' => 'gpt']], actual: $disclosure['receivedBy']);
    }

    /**
     * Reference answers are kept in the order they were recorded.
     *
     * @return void
     */
    public function testReferenceAnswersKeepTheirOrder(): void
    {
        $record = new RunProviderRecord();
        $record->recordReferenceAnswer('a', 'm1', 'first');
        $record->recordReferenceAnswer('b', 'm2', 'second');

        self::assertSame(
            expected: [
                ['provider' => 'a', 'model' => 'm1', 'text' => 'first'],
                ['provider' => 'b', 'model' => 'm2', 'text' => 'second'],
            ],
            actual: $record->referenceAnswers()
        );
    }
}//end class
