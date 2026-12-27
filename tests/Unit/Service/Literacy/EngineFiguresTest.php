<?php

/**
 * Tests of the literacy figures read from the report engine.
 *
 * The engine is replaced by a generator that renders the shipped `ai-literacy`
 * template over an in-memory fixture the way the engine counts: filters on the
 * bound template, `count_distinct` per group, a date window on `_updated`. The
 * expected figures are those the former LiteracyReport produced for the same
 * fixture.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Literacy
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/literacy-report-on-engine/specs/compliance-control-packs/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Literacy;

use DateTime;
use OCA\Hermiq\Service\Literacy\EngineFigures;
use OCA\OpenRegister\Search\Service\Reporting\ReportParameters;
use OCA\OpenRegister\Search\Service\Reporting\ReportPeriod;
use OCA\OpenRegister\Search\Service\Reporting\ReportTemplateGenerator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Parity of the template's figures with the former report code.
 *
 * @spec openspec/changes/literacy-report-on-engine/specs/compliance-control-packs/spec.md
 */
final class EngineFiguresTest extends TestCase {

	/**
	 * The in-memory store: report template, lessons, completions and sessions.
	 *
	 * @var InMemoryObjects
	 */
	private InMemoryObjects $objects;

	/**
	 * Seed the shipped template and two English lessons.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = new InMemoryObjects();
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../../lib/Settings/hermiq_register.json'), true);
		foreach ($register['components']['objects'] as $object) {
			if (($object['slug'] ?? '') === 'ai-literacy') {
				$this->objects->put('report-templates', $object);
			}
		}

		foreach (['one', 'two'] as $slug) {
			$this->objects->put('literacylesson', ['slug' => $slug, 'locale' => 'en']);
			$this->objects->put('literacylesson', ['slug' => $slug, 'locale' => 'nl']);
		}

	}//end setUp()

	/**
	 * The adapter over a generator that counts the fixture.
	 *
	 * @return EngineFigures
	 */
	private function figures(): EngineFigures {
		$objects = $this->objects;
		$engine = new class($objects) extends ReportTemplateGenerator {

			/**
			 * Constructor.
			 *
			 * @param InMemoryObjects $objects The fixture.
			 */
			public function __construct(private readonly InMemoryObjects $objects) {
			}//end __construct()

			/**
			 * Render the sections the way the engine counts.
			 *
			 * @param array<string, mixed> $template The bound template.
			 * @param ReportPeriod         $period   The period.
			 * @param string               $format   The format.
			 *
			 * @return array{mime: string, filename: string, bytes: string}
			 */
			public function generate(array $template, ReportPeriod $period, string $format): array {
				if ($format === 'csv') {
					return ['mime' => 'text/csv', 'filename' => 'ai-literacy.csv', 'bytes' => "title,key,value\n"];
				}

				$sections = [];
				foreach ($template['sections'] as $section) {
					$sections[] = ['title' => $section['title'], 'type' => $section['type'], 'groups' => $this->groups(template: $template, section: $section, period: $period)];
				}

				return ['mime' => 'application/json', 'filename' => 'ai-literacy.json', 'bytes' => json_encode(['version' => 1, 'sections' => $sections])];
			}//end generate()

			/**
			 * The groups of one section.
			 *
			 * @param array<string, mixed> $template The template.
			 * @param array<string, mixed> $section  The section.
			 * @param ReportPeriod         $period   The period.
			 *
			 * @return array<int, array{key: string, value: int}>
			 */
			private function groups(array $template, array $section, ReportPeriod $period): array {
				$source = ($section['schema'] ?? $template['dataSource']['schema']);
				$filters = ($section['filters'] ?? $template['dataSource']['filters']);
				$buckets = [];
				foreach ($this->objects->setSchema($source)->findAll(config: ['filters' => $filters]) as $entity) {
					$data = $entity->getObject();
					$when = $entity->getUpdated();
					if (isset($section['dateField']) === true && ($when === null || $when->format('Y-m-d') < $period->from || $when->format('Y-m-d') > $period->to)) {
						continue;
					}

					$key = 'Total';
					if (($section['type'] ?? '') === 'grouped') {
						$key = (string)($data[$section['groupBy']] ?? '');
					}

					$buckets[$key][(string)($data[$section['field'] ?? $section['groupBy']] ?? '')] = true;
				}

				$groups = [];
				foreach ($buckets as $key => $distinct) {
					$groups[] = ['key' => (string)$key, 'value' => count($distinct)];
				}

				return $groups;
			}//end groups()

		};

		return new EngineFigures($this->objects, $engine, new ReportParameters());

	}//end figures()

	/**
	 * Record completions of lessons.
	 *
	 * @param string $uid          The person.
	 * @param string $organisation The organisation.
	 * @param string $locale       The language.
	 * @param string ...$slugs     The lessons.
	 *
	 * @return void
	 */
	private function complete(string $uid, string $organisation, string $locale, string ...$slugs): void {
		foreach ($slugs as $slug) {
			$this->objects->put('literacycompletion', ['userId' => $uid, 'lessonSlug' => $slug, 'lessonVersion' => 1, 'locale' => $locale, 'current' => true], $organisation);
		}

	}//end complete()

	/**
	 * A session of a person, some days ago.
	 *
	 * @param string $uid          The person.
	 * @param string $organisation The organisation.
	 * @param string $updated      Relative time.
	 *
	 * @return void
	 */
	private function session(string $uid, string $organisation, string $updated = '-1 day'): void {
		$this->objects->put('agentsession', ['userId' => $uid], $organisation, null, new DateTime($updated));

	}//end session()

	/**
	 * Each person with a completion is a row, by user id, with the old figures; another organisation and an
	 * outdated version do not count, and a lesson answered in both languages counts once.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/literacy-report-on-engine/specs/compliance-control-packs/spec.md
	 */
	public function testOverviewPerPersonSortedAndCountedOncePerLesson(): void {
		$this->complete('bob', 'org-a', 'en', 'one');
		$this->complete('alice', 'org-a', 'en', 'one', 'two');
		$this->complete('alice', 'org-a', 'nl', 'one');
		$this->complete('carol', 'org-b', 'en', 'one', 'two');
		$this->objects->put('literacycompletion', ['userId' => 'dave', 'lessonSlug' => 'one', 'lessonVersion' => 1, 'locale' => 'en', 'current' => false], 'org-a');

		$this->assertSame(
			[
				['userId' => 'alice', 'done' => 2, 'total' => 2, 'complete' => true],
				['userId' => 'bob', 'done' => 1, 'total' => 2, 'complete' => false],
			],
			$this->figures()->overview(organisation: 'org-a')
		);

	}//end testOverviewPerPersonSortedAndCountedOncePerLesson()

	/**
	 * Without any lesson nobody is complete.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/literacy-report-on-engine/specs/compliance-control-packs/spec.md
	 */
	public function testOverviewWithoutLessonsIsNeverComplete(): void {
		$this->objects->bySchema['literacylesson'] = [];
		$this->complete('alice', 'org-a', 'en', 'one');

		$this->assertSame([['userId' => 'alice', 'done' => 1, 'total' => 0, 'complete' => false]], $this->figures()->overview(organisation: 'org-a'));

	}//end testOverviewWithoutLessonsIsNeverComplete()

	/**
	 * The CSV is what the engine writes.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/literacy-report-on-engine/specs/compliance-control-packs/spec.md
	 */
	public function testCsvIsTheEnginesOutput(): void {
		$this->assertSame("title,key,value\n", $this->figures()->csv(organisation: 'org-a'));

	}//end testCsvIsTheEnginesOutput()

	/**
	 * Article 4: no recent use is unevidenced; all recent users complete is satisfied; some is partial with the
	 * counts; people whose last session is older than 90 days do not count.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-the-ai-act-article-4-control-reads-its-status-from-completions-req-ailit-003
	 */
	public function testEvidenceFollowsRecentAgentUsers(): void {
		$report = $this->figures();
		$this->assertSame('unevidenced', $report->evidence(organisation: 'org-a')['status']);

		foreach (['alice', 'bob', 'carol', 'dave'] as $uid) {
			$this->session($uid, 'org-a');
		}

		$this->session('erin', 'org-a', '-120 days');
		$this->session('frank', 'org-b');
		foreach (['alice', 'bob', 'carol'] as $uid) {
			$this->complete($uid, 'org-a', 'en', 'one', 'two');
		}

		$partial = $report->evidence(organisation: 'org-a');
		$this->assertSame('partial', $partial['status']);
		$this->assertSame('3 of 4 people who used an agent in the last 90 days completed the course.', $partial['detail']);

		$this->complete('dave', 'org-a', 'nl', 'one', 'two');
		$this->assertSame('satisfied', $report->evidence(organisation: 'org-a')['status']);

	}//end testEvidenceFollowsRecentAgentUsers()

	/**
	 * Recent users and nobody finished is unevidenced, with the counts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-the-ai-act-article-4-control-reads-its-status-from-completions-req-ailit-003
	 */
	public function testEvidenceNoneCompleted(): void {
		$this->session('alice', 'org-a');

		$evidence = $this->figures()->evidence(organisation: 'org-a');
		$this->assertSame('unevidenced', $evidence['status']);
		$this->assertSame('0 of 1 people who used an agent in the last 90 days completed the course.', $evidence['detail']);

	}//end testEvidenceNoneCompleted()

	/**
	 * A missing template is an error, never a silent empty report.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/literacy-report-on-engine/specs/compliance-control-packs/spec.md
	 */
	public function testAMissingTemplateIsAnError(): void {
		$this->objects->bySchema['report-templates'] = [];
		$this->expectException(RuntimeException::class);

		$this->figures()->overview(organisation: 'org-a');

	}//end testAMissingTemplateIsAnError()

}//end class
