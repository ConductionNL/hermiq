<?php

/**
 * Hermiq figures of Working with AI, read from the report engine.
 *
 * Completion per person, the CSV and the evidence for the EU AI Act article 4
 * control all come from rendering the `ai-literacy` report template of
 * OpenRegister's report engine. This class only binds the organisation, picks
 * the figures out of the rendered sections and applies the evidence rule.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Literacy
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

namespace OCA\Hermiq\Service\Literacy;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\LiteracyReportInterface;
use OCA\OpenRegister\Search\Service\Reporting\ReportParameters;
use OCA\OpenRegister\Search\Service\Reporting\ReportPeriod;
use OCA\OpenRegister\Search\Service\Reporting\ReportTemplateGenerator;
use OCA\OpenRegister\Service\ObjectService;
use RuntimeException;

/**
 * Completion per person and the article 4 evidence, from the engine.
 *
 * @spec openspec/changes/literacy-report-on-engine/specs/compliance-control-packs/spec.md
 *
 * @psalm-api Reached through LiteracyReportInterface, so psalm sees no caller of its public methods.
 */
class EngineFigures implements LiteracyReportInterface {

	/**
	 * The slug of the report template, and of the register that holds it.
	 */
	private const TEMPLATE_SLUG = 'ai-literacy';

	private const TEMPLATE_REGISTER = 'report-templates';

	/**
	 * How far back "recently used an agent" reaches.
	 */
	private const RECENT_DAYS = 90;

	/**
	 * Constructor.
	 *
	 * @param ObjectService           $objects    OpenRegister's object service, to read the template.
	 * @param ReportTemplateGenerator $generator  The report engine.
	 * @param ReportParameters        $parameters Binds the organisation into the template.
	 */
	public function __construct(
		private readonly ObjectService $objects,
		private readonly ReportTemplateGenerator $generator,
		private readonly ReportParameters $parameters,
	) {
	}//end __construct()

	/**
	 * Completion per person who did at least one lesson in the organisation.
	 *
	 * @param string $organisation The organisation.
	 *
	 * @return array<int, array{userId: string, done: int, total: int, complete: bool}> The rows, by user id.
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-an-organisation-admin-sees-completion-and-may-require-the-course-req-ailit-002
	 */
	public function overview(string $organisation): array {
		$figures = $this->figures(organisation: $organisation);
		$rows    = [];
		foreach ($figures['perPerson'] as $uid => $done) {
			$complete = $figures['total'] > 0 && $done === $figures['total'];
			$rows[]   = ['userId' => (string)$uid, 'done' => $done, 'total' => $figures['total'], 'complete' => $complete];
		}

		usort($rows, static fn (array $a, array $b): int => strcmp($a['userId'], $b['userId']));

		return $rows;
	}//end overview()

	/**
	 * The report as CSV, written by the engine.
	 *
	 * @param string $organisation The organisation.
	 *
	 * @return string The CSV text.
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-an-organisation-admin-sees-completion-and-may-require-the-course-req-ailit-002
	 */
	public function csv(string $organisation): string {
		return $this->render(organisation: $organisation, format: 'csv')['bytes'];
	}//end csv()

	/**
	 * The article 4 status: satisfied when every recent agent user is complete,
	 * partial when some are, unevidenced when none are or nobody used an agent.
	 *
	 * @param string $organisation The organisation.
	 *
	 * @return array{status: string, detail: string} The status and the counts.
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-the-ai-act-article-4-control-reads-its-status-from-completions-req-ailit-003
	 */
	public function evidence(string $organisation): array {
		$figures = $this->figures(organisation: $organisation);
		if ($figures['recent'] === []) {
			return ['status' => 'unevidenced', 'detail' => 'Nobody in this organisation used an agent in the last 90 days.'];
		}

		$complete = $this->completeAmongRecent(figures: $figures);
		$recent   = count($figures['recent']);
		$detail   = sprintf('%d of %d people who used an agent in the last 90 days completed the course.', $complete, $recent);

		return ['status' => $this->statusOf(complete: $complete, recent: $recent), 'detail' => $detail];
	}//end evidence()

	/**
	 * How many of the recent agent users finished every lesson.
	 *
	 * @param array{perPerson: array<string, int>, total: int, recent: list<string>} $figures The rendered figures.
	 *
	 * @return int
	 */
	private function completeAmongRecent(array $figures): int {
		$complete = 0;
		foreach ($figures['recent'] as $uid) {
			if ($figures['total'] > 0 && ($figures['perPerson'][$uid] ?? 0) === $figures['total']) {
				$complete++;
			}
		}

		return $complete;
	}//end completeAmongRecent()

	/**
	 * The evidence status for a count of finished people out of the recent users (never 0 here).
	 *
	 * @param int $complete People who finished the course.
	 * @param int $recent   People who used an agent recently.
	 *
	 * @return string
	 */
	private function statusOf(int $complete, int $recent): string {
		if ($complete === $recent) {
			return 'satisfied';
		}

		if ($complete > 0) {
			return 'partial';
		}

		return 'unevidenced';
	}//end statusOf()

	/**
	 * The figures of the rendered template.
	 *
	 * @param string $organisation The organisation.
	 *
	 * @return array{perPerson: array<string, int>, total: int, recent: list<string>}
	 */
	private function figures(string $organisation): array {
		$document = json_decode($this->render(organisation: $organisation, format: 'json')['bytes'], true, 512, JSON_THROW_ON_ERROR);
		$groups   = array_column($document['sections'], 'groups', 'title');

		return [
			'perPerson' => $this->valuesByKey(groups: ($groups['Lessons completed per person'] ?? [])),
			'total'     => (int)($groups['Number of lessons'][0]['value'] ?? 0),
			'recent'    => array_keys($this->valuesByKey(groups: ($groups['People who used an agent in the period'] ?? []))),
		];
	}//end figures()

	/**
	 * The value of each named group, leaving out the group with no name.
	 *
	 * @param array<int, array{key: string, value: int|float}> $groups The groups of a section.
	 *
	 * @return array<string, int>
	 */
	private function valuesByKey(array $groups): array {
		$values = [];
		foreach ($groups as $group) {
			if ((string)$group['key'] !== '') {
				$values[(string)$group['key']] = (int)$group['value'];
			}
		}

		return $values;
	}//end valuesByKey()

	/**
	 * Render the template for the organisation over the last 90 days.
	 *
	 * @param string $organisation The organisation.
	 * @param string $format       The engine format.
	 *
	 * @return array{mime: string, filename: string, bytes: string}
	 *
	 * @throws RuntimeException When the template is not installed.
	 */
	private function render(string $organisation, string $format): array {
		$template = $this->template();
		$bound    = $this->parameters->bind(template: $template, values: ['organisation' => $organisation]);
		$today    = new DateTimeImmutable('today');
		$period   = new ReportPeriod(from: $today->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d'), to: $today->format('Y-m-d'));

		return $this->generator->generate(template: $bound, period: $period, format: $format);
	}//end render()

	/**
	 * The `ai-literacy` template's data.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When the template is not installed.
	 */
	private function template(): array {
		$found = $this->objects->setRegister(self::TEMPLATE_REGISTER)->setSchema(self::TEMPLATE_REGISTER)
			->findAll(config: ['limit' => 1, 'filters' => ['slug' => self::TEMPLATE_SLUG]], _rbac: false, _multitenancy: false);
		foreach ($found as $object) {
			return $object->getObject();
		}

		throw new RuntimeException('The ai-literacy report template is not installed.');
	}//end template()

}//end class
