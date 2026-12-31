<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\AiOversightService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Hermiq\Tests\Support\LegacyObjectArgs;

/**
 * Covers the advisory oversight record: what it writes, and what it refuses.
 *
 * @spec openspec/specs/ai-oversight/spec.md
 */
class AiOversightServiceTest extends TestCase {

    /**
     * @var ObjectService&MockObject
     */
    private $objectService;

    /**
     * @var LoggerInterface&MockObject
     */
    private $logger;

    /**
     * @var AiOversightService
     */
    private AiOversightService $service;


    /**
     * Set up the subject under test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->objectService = $this->createMock(ObjectService::class);
        $this->logger        = $this->createMock(LoggerInterface::class);
        $this->service       = new AiOversightService($this->objectService, $this->logger);

    }//end setUp()


    /**
     * A complete record with a well-formed set of keys.
     *
     * @param array<string, mixed> $overrides Keys to replace.
     *
     * @return array<string, mixed> The record.
     */
    private function record(array $overrides=[]): array {
        return array_merge(
            [
                'originApp'      => 'procest',
                'subjectType'    => 'case',
                'subjectId'      => 'Z-2026-0042',
                'humanAction'    => 'accepted',
                'userId'         => 'alice',
                'decidedAt'      => '2026-08-22T10:25:00+00:00',
                'suggestionType' => 'classification',
                'action'         => 'classify-document',
                'model'          => 'llama3.1:8b',
                'prompt'         => 'Classify this document.',
                'suggestion'     => 'Bezwaar',
                'confidence'     => 0.71,
                'responseTimeMs' => 840,
            ],
            $overrides
        );

    }//end record()


    /**
     * Capture the object handed to saveObject and return a stub uuid.
     *
     * @param array<string, mixed>|null $captured Receives the written object.
     *
     * @return void
     */
    private function expectSave(?array &$captured): void {
        $entity = $this->createMock(ObjectEntity::class);
        $entity->method('getUuid')->willReturn('written-uuid');

        $this->objectService->expects($this->once())
            ->method('saveObject')
            ->willReturnCallback(
                function (...$args) use (&$captured, $entity) {
                    $args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
                    $captured = $args[0];
                    return $entity;
                }
            );

    }//end expectSave()


    /**
     * An accepted suggestion becomes a terminal `approved` advisory Approval.
     *
     * @return void
     */
    public function testAcceptedIsWrittenAsApprovedAdvisory(): void {
        $captured = null;
        $this->expectSave($captured);

        $uuid = $this->service->record($this->record());

        $this->assertSame('written-uuid', $uuid);
        $this->assertSame('approved', $captured['status']);
        $this->assertSame('advisory', $captured['sourceType']);
        // Terminal at creation: no interval between asked and decided, so both
        // stamps carry the decision time and no inbox query sees a null.
        $this->assertSame('2026-08-22T10:25:00+00:00', $captured['requestedAt']);
        $this->assertSame('2026-08-22T10:25:00+00:00', $captured['decidedAt']);
        $this->assertSame('alice', $captured['decidedBy']);
        $this->assertSame('origin-app', $captured['decidedVia']);

    }//end testAcceptedIsWrittenAsApprovedAdvisory()


    /**
     * The whole point of the variant: `overridden` survives as its own state.
     *
     * Flattening it into `denied` would erase the difference between "the human
     * ignored the model" and "the human corrected it", which is the single most
     * useful signal in an Art. 14 audit.
     *
     * @return void
     */
    public function testOverriddenKeepsItsOwnStatusAndActualValue(): void {
        $captured = null;
        $this->expectSave($captured);

        $this->service->record(
            $this->record(['humanAction' => 'overridden', 'actualValue' => 'Klacht'])
        );

        $this->assertSame('overridden', $captured['status']);
        $this->assertSame('Klacht', $captured['advisoryContext']['actualValue']);
        $this->assertSame('Bezwaar', $captured['advisoryContext']['suggestion']);

    }//end testOverriddenKeepsItsOwnStatusAndActualValue()


    /**
     * A rejected suggestion maps onto the gate's `denied`.
     *
     * @return void
     */
    public function testRejectedIsWrittenAsDenied(): void {
        $captured = null;
        $this->expectSave($captured);

        $this->service->record($this->record(['humanAction' => 'rejected']));

        $this->assertSame('denied', $captured['status']);

    }//end testRejectedIsWrittenAsDenied()


    /**
     * A reported confidence of 0.0 stays 0.0, and a null response time stays null.
     *
     * @return void
     */
    public function testReportedZeroConfidenceStaysZero(): void {
        $captured = null;
        $this->expectSave($captured);

        $this->service->record($this->record(['confidence' => 0.0, 'responseTimeMs' => null]));

        $this->assertSame(0.0, $captured['advisoryContext']['confidence']);
        $this->assertNull($captured['advisoryContext']['responseTimeMs']);

    }//end testReportedZeroConfidenceStaysZero()

    /**
     * A record without the two numbers carries null for both, not zero.
     *
     * @return void
     */
    public function testAbsentNumbersAreNull(): void {
        $captured = null;
        $this->expectSave($captured);
        $withoutNumbers = $this->record();
        unset($withoutNumbers['confidence'], $withoutNumbers['responseTimeMs']);

        $this->service->record($withoutNumbers);

        $this->assertNull($captured['advisoryContext']['confidence']);
        $this->assertNull($captured['advisoryContext']['responseTimeMs']);

    }//end testAbsentNumbersAreNull()


    /**
     * The origin app's subject is carried verbatim, not resolved.
     *
     * Hermiq must never need another app's register to render its own audit
     * trail — that is what keeps the log readable when the origin app is
     * uninstalled.
     *
     * @return void
     */
    public function testSubjectIsCarriedVerbatim(): void {
        $captured = null;
        $this->expectSave($captured);

        $this->service->record($this->record());

        $this->assertSame('procest', $captured['advisoryContext']['originApp']);
        $this->assertSame('case', $captured['advisoryContext']['subjectType']);
        $this->assertSame('Z-2026-0042', $captured['advisoryContext']['subjectId']);

    }//end testSubjectIsCarriedVerbatim()


    /**
     * A record missing a required key is refused, not stored half-formed.
     *
     * @param string $missing The key to drop.
     *
     * @return void
     */
    #[DataProvider('requiredKeyProvider')]
    public function testRecordMissingARequiredKeyIsRefused(string $missing): void {
        $this->objectService->expects($this->never())->method('saveObject');

        $record = $this->record();
        unset($record[$missing]);

        $this->assertNull($this->service->record($record));

    }//end testRecordMissingARequiredKeyIsRefused()


    /**
     * The keys without which the record is evidence of nothing.
     *
     * @return array<string, string[]> The data set.
     */
    public static function requiredKeyProvider(): array {
        return [
            'originApp'   => ['originApp'],
            'subjectType' => ['subjectType'],
            'subjectId'   => ['subjectId'],
            'humanAction' => ['humanAction'],
        ];

    }//end requiredKeyProvider()


    /**
     * An unrecognised humanAction is refused rather than guessed at.
     *
     * @return void
     */
    public function testUnknownHumanActionIsRefused(): void {
        $this->objectService->expects($this->never())->method('saveObject');

        $this->assertNull($this->service->record($this->record(['humanAction' => 'maybe'])));

    }//end testUnknownHumanActionIsRefused()


    /**
     * A storage failure returns null instead of raising.
     *
     * The origin app has already completed the user's action; failing its
     * request after the fact would turn an audit outage into a functional one.
     *
     * @return void
     */
    public function testStorageFailureIsSwallowedAndReported(): void {
        $this->objectService->method('saveObject')
            ->willThrowException(new \RuntimeException('register unavailable'));
        $this->logger->expects($this->once())->method('error');

        $this->assertNull($this->service->record($this->record()));

    }//end testStorageFailureIsSwallowedAndReported()


    /**
     * A record without a decidedAt is stamped rather than stored undated.
     *
     * @return void
     */
    public function testMissingDecidedAtIsStamped(): void {
        $captured = null;
        $this->expectSave($captured);

        $record = $this->record();
        unset($record['decidedAt']);
        $this->service->record($record);

        $this->assertNotSame('', $captured['decidedAt']);
        $this->assertSame($captured['decidedAt'], $captured['requestedAt']);

    }//end testMissingDecidedAtIsStamped()


    /**
     * A shown suggestion nobody acted on becomes a terminal `unused` record.
     *
     * @return void
     */
    public function testIgnoredIsWrittenAsUnusedWithItsCause(): void {
        $captured = null;
        $this->expectSave($captured);

        $this->service->record($this->record(['humanAction' => 'ignored', 'unusedBecause' => 'superseded']));

        $this->assertSame('unused', $captured['status']);
        $this->assertSame('superseded', $captured['advisoryContext']['unusedBecause']);

    }//end testIgnoredIsWrittenAsUnusedWithItsCause()


    /**
     * A record without a subjectId is refused and the refusal names the missing key.
     *
     * @return void
     */
    public function testRefusalWithoutASubjectLogsTheMissingKey(): void {
        $this->objectService->expects($this->never())->method('saveObject');
        $this->logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('missing required key'), $this->callback(static fn (array $c): bool => $c['missing'] === ['subjectId']));

        $record = $this->record();
        unset($record['subjectId']);

        $this->assertNull($this->service->record($record));

    }//end testRefusalWithoutASubjectLogsTheMissingKey()


    /**
     * An unknown unusedBecause is refused and the refusal logs the cause it saw.
     *
     * @return void
     */
    public function testRefusalOfAnUnknownCauseLogsWhy(): void {
        $this->objectService->expects($this->never())->method('saveObject');
        $this->logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('unknown unusedBecause'), $this->callback(static fn (array $c): bool => $c['unusedBecause'] === 'bored'));

        $this->assertNull($this->service->record($this->record(['humanAction' => 'ignored', 'unusedBecause' => 'bored'])));

    }//end testRefusalOfAnUnknownCauseLogsWhy()


    /**
     * The subject listing reads without RBAC, filters on the subject and
     * drops any row that is not about exactly that subject.
     *
     * @return void
     */
    public function testListForSubjectKeepsOnlyRowsAboutTheSubject(): void {
        $about = [
            'sourceType'      => 'advisory',
            'status'          => 'approved',
            'advisoryContext' => ['originApp' => 'pipelinq', 'subjectType' => 'case', 'subjectId' => 'case-1'],
        ];
        $other = [
            'sourceType'      => 'advisory',
            'status'          => 'denied',
            'advisoryContext' => ['originApp' => 'pipelinq', 'subjectType' => 'case', 'subjectId' => 'case-2'],
        ];
        $gate  = ['sourceType' => 'schedule', 'status' => 'pending'];

        $this->objectService->method('setRegister')->willReturnSelf();
        $this->objectService->method('setSchema')->willReturnSelf();
        $this->objectService->expects($this->once())
            ->method('searchObjectsPaginated')
            ->with(
                $this->callback(
                    static fn (array $query): bool => $query['sourceType'] === 'advisory'
                        && $query['advisoryContext.originApp'] === 'pipelinq'
                        && $query['advisoryContext.subjectId'] === 'case-1'
                        && $query['_limit'] === 200
                ),
                false,
                false
            )
            ->willReturn(['results' => [$about, $other, $gate], 'total' => 3]);

        $page = $this->service->listForSubject(originApp: 'pipelinq', subjectId: 'case-1', limit: 5000);

        $this->assertSame([$about], $page['results']);
        $this->assertSame(1, $page['total']);

    }//end testListForSubjectKeepsOnlyRowsAboutTheSubject()


    /**
     * A record whose origin app is no longer installed is still listed, with the
     * identifiers of its subject: the listing reads the stored record and asks
     * nothing of the app that wrote it.
     *
     * @return void
     *
     * @spec openspec/specs/ai-oversight/spec.md#scenario-the-log-survives-the-origin-apps-removal
     */
    public function testARecordOfAnAppThatIsGoneIsStillListedWithItsSubject(): void {
        $kept = [
            'sourceType'      => 'advisory',
            'status'          => 'approved',
            'decidedAt'       => '2026-08-22T10:25:00+00:00',
            'advisoryContext' => ['originApp' => 'removed-app', 'subjectType' => 'case', 'subjectId' => 'Z-2026-0042'],
        ];

        $this->objectService->method('setRegister')->willReturnSelf();
        $this->objectService->method('setSchema')->willReturnSelf();
        $this->objectService->method('searchObjectsPaginated')->willReturn(['results' => [$kept], 'total' => 1]);

        $page = $this->service->listForSubject(originApp: 'removed-app', subjectId: 'Z-2026-0042');

        $this->assertSame(1, $page['total']);
        $this->assertSame('case', $page['results'][0]['advisoryContext']['subjectType']);
        $this->assertSame('Z-2026-0042', $page['results'][0]['advisoryContext']['subjectId']);
        $this->assertSame('removed-app', $page['results'][0]['advisoryContext']['originApp']);

    }//end testARecordOfAnAppThatIsGoneIsStillListedWithItsSubject()


    /**
     * Records stored under the origin app's former id are found too, newest
     * first across both ids, and rows of another app are still dropped.
     *
     * @return void
     *
     * @spec openspec/specs/ai-oversight/spec.md#requirement-an-advisory-record-is-readable-only-through-its-subject
     */
    public function testListForSubjectIncludesRecordsUnderTheFormerAppId(): void {
        $old   = [
            'sourceType'      => 'advisory',
            'decidedAt'       => '2026-08-01T10:00:00+00:00',
            'advisoryContext' => ['originApp' => 'procest', 'subjectType' => 'case', 'subjectId' => 'case-1'],
        ];
        $new   = [
            'sourceType'      => 'advisory',
            'decidedAt'       => '2026-10-20T10:00:00+00:00',
            'advisoryContext' => ['originApp' => 'dossiq', 'subjectType' => 'case', 'subjectId' => 'case-1'],
        ];
        $other = [
            'sourceType'      => 'advisory',
            'decidedAt'       => '2026-10-21T10:00:00+00:00',
            'advisoryContext' => ['originApp' => 'pipelinq', 'subjectType' => 'case', 'subjectId' => 'case-1'],
        ];

        $this->objectService->method('setRegister')->willReturnSelf();
        $this->objectService->method('setSchema')->willReturnSelf();
        $asked = [];
        $this->objectService->expects($this->exactly(2))
            ->method('searchObjectsPaginated')
            ->willReturnCallback(
                function (array $query) use (&$asked, $old, $new, $other): array {
                    $asked[] = $query['advisoryContext.originApp'];
                    if ($query['advisoryContext.originApp'] === 'procest') {
                        return ['results' => [$old], 'total' => 1];
                    }

                    return ['results' => [$new, $other], 'total' => 2];
                }
            );

        $page = $this->service->listForSubject(originApp: 'dossiq', subjectId: 'case-1');

        $this->assertSame(['dossiq', 'procest'], $asked);
        $this->assertSame([$new, $old], $page['results']);
        $this->assertSame(2, $page['total']);

    }//end testListForSubjectIncludesRecordsUnderTheFormerAppId()


    /**
     * A subject type narrows the query; stored entities are rendered to their
     * data and a row that is neither an entity nor an array is dropped.
     *
     * @return void
     */
    public function testListForSubjectNarrowsOnTypeAndRendersEntities(): void {
        $about = [
            'sourceType'      => 'advisory',
            'decidedAt'       => '2026-10-20T10:00:00+00:00',
            'advisoryContext' => ['originApp' => 'pipelinq', 'subjectType' => 'case', 'subjectId' => 'case-1'],
        ];
        $entity = new ObjectEntity();
        $entity->setUuid('ap-1');
        $entity->setObject($about);

        $this->objectService->method('setRegister')->willReturnSelf();
        $this->objectService->method('setSchema')->willReturnSelf();
        $this->objectService->expects($this->once())
            ->method('searchObjectsPaginated')
            ->with($this->callback(static fn (array $query): bool => $query['advisoryContext.subjectType'] === 'case'))
            ->willReturn(['results' => [$entity, 'garbage'], 'total' => 2]);

        $page = $this->service->listForSubject(originApp: 'pipelinq', subjectId: 'case-1', subjectType: 'case');

        $this->assertCount(1, $page['results']);
        $this->assertSame($about['advisoryContext'], $page['results'][0]['advisoryContext']);
        $this->assertSame(1, $page['total']);

    }//end testListForSubjectNarrowsOnTypeAndRendersEntities()

    /**
     * When every row of a page is about the subject, the search filter was
     * exact, so the rows beyond the window count towards the total; and rows
     * from several app ids come back newest first whatever order the ids were
     * read in.
     *
     * @return void
     */
    public function testListForSubjectCountsBeyondTheWindowAndSortsNewestFirst(): void {
        $older = [
            'sourceType'      => 'advisory',
            'decidedAt'       => '2026-08-01T10:00:00+00:00',
            'advisoryContext' => ['originApp' => 'dossiq', 'subjectType' => 'case', 'subjectId' => 'case-1'],
        ];
        $newer = [
            'sourceType'      => 'advisory',
            'decidedAt'       => '2026-10-20T10:00:00+00:00',
            'advisoryContext' => ['originApp' => 'procest', 'subjectType' => 'case', 'subjectId' => 'case-1'],
        ];

        $this->objectService->method('setRegister')->willReturnSelf();
        $this->objectService->method('setSchema')->willReturnSelf();
        $this->objectService->method('searchObjectsPaginated')
            ->willReturnCallback(
                static function (array $query) use ($older, $newer): array {
                    if ($query['advisoryContext.originApp'] === 'procest') {
                        return ['results' => [$newer], 'total' => 4];
                    }

                    return ['results' => [$older], 'total' => 3];
                }
            );

        $page = $this->service->listForSubject(originApp: 'dossiq', subjectId: 'case-1', limit: 1);

        $this->assertSame([$newer], $page['results']);
        $this->assertSame(7, $page['total']);

    }//end testListForSubjectCountsBeyondTheWindowAndSortsNewestFirst()


    /**
     * Advisory records whose origin app is no longer installed are still listed with their
     * subject identifiers: the listing reads the stored records and never asks whether the
     * app that wrote them is still there.
     *
     * @return void
     *
     * @spec openspec/specs/ai-oversight/spec.md#scenario-the-log-survives-the-origin-apps-removal
     */
    public function testRecordsOfAnAppThatIsGoneAreStillListedWithTheirSubject(): void {
        $orphan = [
            'sourceType'      => 'advisory',
            'status'          => 'approved',
            'advisoryContext' => ['originApp' => 'removed-app', 'subjectType' => 'case', 'subjectId' => 'case-9'],
        ];

        $this->objectService->method('setRegister')->willReturnSelf();
        $this->objectService->method('setSchema')->willReturnSelf();
        $this->objectService->method('searchObjectsPaginated')->willReturn(['results' => [$orphan], 'total' => 1]);

        $page = $this->service->listForSubject(originApp: 'removed-app', subjectId: 'case-9');

        $this->assertSame([$orphan], $page['results']);
        $this->assertSame('case-9', $page['results'][0]['advisoryContext']['subjectId']);
        $this->assertSame('case', $page['results'][0]['advisoryContext']['subjectType']);

    }//end testRecordsOfAnAppThatIsGoneAreStillListedWithTheirSubject()


}//end class
