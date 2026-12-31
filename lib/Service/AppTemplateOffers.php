<?php

/**
 * Hermiq AppTemplateOffers.
 *
 * Asks every installed app for the agent templates it offers for itself
 * (CollectAgentTemplatesEvent) and imports each offer quarantined and scanned,
 * with the offering app in `offeredBy`. An offer whose package has not changed
 * since the last collect is skipped by its hash; a changed one replaces the
 * template and sends it back to review.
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
 *
 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-installed-app-can-offer-an-agent-template-for-itself-req-appag-005
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Event\CollectAgentTemplatesEvent;
use OCA\Hermiq\Kernel\Contracts\AppTemplateOffersInterface;
use OCA\Hermiq\Service\AppTemplate\OfferSave;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ContentScanService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Collects and imports the agent templates installed apps offer.
 *
 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-installed-app-can-offer-an-agent-template-for-itself-req-appag-005
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Its steps take small parameter objects,
 *   which count as dependencies but carry no behaviour.
 */
class AppTemplateOffers implements AppTemplateOffersInterface {
	use SanitizesForSaveTrait;

	/**
	 * What a Nextcloud app id looks like.
	 *
	 * @var string
	 */
	private const APP_ID_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $dispatcher Carries the collect event to the offering apps.
	 * @param ObjectService $objectService Reads and writes the AgentTemplate objects.
	 * @param AgentTemplateSerializer $serializer Parses an offered package.
	 * @param ContentScanService $contentScanService Scans an offered system prompt.
	 * @param IAppManager $appManager Tells whether the offering app is installed.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly IEventDispatcher $dispatcher,
		private readonly ObjectService $objectService,
		private readonly AgentTemplateSerializer $serializer,
		private readonly ContentScanService $contentScanService,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Ask the installed apps for their templates and import what they offer.
	 *
	 * A listener that throws ends the dispatch, but the offers made before it are
	 * still imported; a refused offer is counted and logged, never fatal.
	 *
	 * @return array{imported: int, updated: int, unchanged: int, refused: int} What happened to the offers.
	 *
	 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-installed-app-can-offer-an-agent-template-for-itself-req-appag-005
	 */
	public function collect(): array {
		$event = new CollectAgentTemplatesEvent();
		try {
			$this->dispatcher->dispatchTyped(event: $event);
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] An app failed while offering agent templates: ' . $e->getMessage());
		}

		$counts = ['imported' => 0, 'updated' => 0, 'unchanged' => 0, 'refused' => 0];
		$known = $this->knownOffers();
		foreach ($event->getOffers() as $offer) {
			$outcome = $this->importOne(appId: $offer['appId'], package: $offer['package'], known: $known);
			$counts[$outcome]++;
		}

		return $counts;
	}//end collect()

	/**
	 * Import one offer.
	 *
	 * @param string $appId The offering app.
	 * @param string $package The offered package.
	 * @param array<string, array{uuid: string, hash: string}> $known The earlier offers by "app/name", updated in place.
	 *
	 * @return string One of imported, updated, unchanged, refused.
	 */
	private function importOne(string $appId, string $package, array &$known): string {
		$parsed = $this->acceptable(appId: $appId, package: $package);
		if ($parsed === null) {
			return 'refused';
		}

		$hash = hash('sha256', $package);
		$key = $appId . '/' . $parsed['name'];
		$earlier = ($known[$key] ?? null);
		if ($earlier !== null && $earlier['hash'] === $hash) {
			return 'unchanged';
		}

		try {
			$saved = $this->save(
				parsed: $parsed,
				target: new OfferSave(
					appId: $appId,
					offerHash: $hash,
					replaceUuid: ($earlier['uuid'] ?? null)
				)
			);
		} catch (Throwable $e) {
			$this->logger->error('[hermiq] Could not import the agent template "' . $key . '": ' . $e->getMessage());
			return 'refused';
		}

		$known[$key] = ['uuid' => (string)$saved->getUuid(), 'hash' => $hash];

		if ($earlier !== null) {
			return 'updated';
		}

		return 'imported';
	}//end importOne()

	/**
	 * The parsed package when the offer can be imported, else null (logged).
	 *
	 * @param string $appId The offering app.
	 * @param string $package The offered package.
	 *
	 * @return array<string, mixed>|null The parsed package, or null.
	 */
	private function acceptable(string $appId, string $package): ?array {
		if (preg_match(self::APP_ID_PATTERN, $appId) !== 1 || $this->appManager->isInstalled($appId) === false) {
			$this->logger->warning('[hermiq] Refused an agent template offered for an app that is not installed: ' . $appId);
			return null;
		}

		$decoded = json_decode($package, true);
		if (is_array($decoded) === false) {
			$this->logger->warning('[hermiq] Refused an agent template from ' . $appId . ': the package is not a JSON object.');
			return null;
		}

		return $this->namedPackage(appId: $appId, package: $package);
	}//end acceptable()

	/**
	 * The parsed package when it carries a name, or null (logged) when it has none.
	 *
	 * @param string $appId   The offering app.
	 * @param string $package The offered package, a JSON object.
	 *
	 * @return array<string, mixed>|null The parsed package, or null.
	 */
	private function namedPackage(string $appId, string $package): ?array {
		$parsed = $this->serializer->fromPackage(package: $package);
		if (trim((string)$parsed['name']) === '') {
			$this->logger->warning('[hermiq] Refused an agent template from ' . $appId . ': the package has no name.');
			return null;
		}

		return $parsed;
	}//end namedPackage()

	/**
	 * The templates earlier collects imported, by "app/name".
	 *
	 * @return array<string, array{uuid: string, hash: string}>
	 */
	private function knownOffers(): array {
		$known = [];
		foreach ($this->appOffers() as $template) {
			$data = $template->getObject();
			$key = (string)($data['offeredBy'] ?? '') . '/' . (string)($data['name'] ?? '');
			$known[$key] = ['uuid' => (string)$template->getUuid(), 'hash' => (string)($data['offerHash'] ?? '')];
		}

		return $known;
	}//end knownOffers()

	/**
	 * Every template an installed app offered for itself, across organisations.
	 *
	 * Offered templates are written instance-wide by the collect (like the seeded
	 * starters), so the lookup that keeps a second collect from duplicating them
	 * must not be narrowed to the caller's organisation.
	 *
	 * @return array<int, ObjectEntity> The templates with an `offeredBy`.
	 *
	 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-installed-app-can-offer-an-agent-template-for-itself-req-appag-005
	 */
	private function appOffers(): array {
		$objects = $this->objectService
			->setRegister(AgentTemplateService::REGISTER_SLUG)
			->setSchema(AgentTemplateService::TEMPLATE_SCHEMA)
			->findAll(config: ['limit' => 1000], _rbac: false, _multitenancy: false);

		$out = [];
		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity && (string)($object->getObject()['offeredBy'] ?? '') !== '') {
				$out[] = $object;
			}
		}

		return $out;
	}//end appOffers()

	/**
	 * Import a package an installed app offered for itself: always quarantined and
	 * scanned, with the offering app in `offeredBy` and the package's hash in
	 * `offerHash`. With `$replaceUuid` the earlier template of that offer is
	 * overwritten and goes back to review, because its content changed.
	 *
	 * @param array<string, mixed> $parsed The package, parsed by AgentTemplateSerializer::fromPackage().
	 * @param OfferSave $target Which app offered a template, and which stored offer it replaces.
	 *
	 * @return ObjectEntity The persisted template.
	 *
	 * @spec openspec/specs/agent-template-gallery/spec.md#requirement-an-installed-app-can-offer-an-agent-template-for-itself-req-appag-005
	 */
	private function save(array $parsed, OfferSave $target): ObjectEntity {
		$scan = $this->scan(systemPrompt: (string)$parsed['systemPrompt']);
		$data = self::templateData(
			parsed: $parsed,
			offer: ['appId' => $target->appId, 'offerHash' => $target->offerHash, 'scan' => $scan]
		);

		return $this->persist(data: $data, uuid: $target->replaceUuid);

	}//end save()

	/**
	 * The quarantined template object of an offer: the template's own fields, who
	 * offered it, and why it waits for review.
	 *
	 * @param array<string, mixed> $parsed The parsed template.
	 * @param array<string, mixed> $offer  The offering app, the offer hash and the content scan.
	 *
	 * @return array<string, mixed> The object data.
	 */
	private static function templateData(array $parsed, array $offer): array {
		$data = self::templateFields(parsed: $parsed) + [
			'source' => 'app',
			'offeredBy' => $offer['appId'],
			'offerHash' => $offer['offerHash'],
			'createdBy' => '',
			'state' => 'quarantined',
			'quarantineReason' => self::quarantineReason(appId: $offer['appId'], scan: $offer['scan']),
			'scanReport' => $offer['scan'],
		];
		if ($parsed['suggestedSchedule'] !== []) {
			$data['suggestedSchedule'] = $parsed['suggestedSchedule'];
		}

		return $data;
	}//end templateData()

	/**
	 * The template's own fields, as parsed from the offer.
	 *
	 * @param array<string, mixed> $parsed The parsed template.
	 *
	 * @return array<string, mixed> The fields.
	 */
	private static function templateFields(array $parsed): array {
		return [
			'name' => (string)$parsed['name'],
			'description' => (string)$parsed['description'],
			'category' => (string)$parsed['category'],
			'systemPrompt' => (string)$parsed['systemPrompt'],
			'suggestedProvider' => (string)$parsed['suggestedProvider'],
			'suggestedModel' => (string)$parsed['suggestedModel'],
			'tools' => $parsed['tools'],
			'skillRefs' => $parsed['skillRefs'],
			'version' => (string)$parsed['version'],
		];
	}//end templateFields()

	/**
	 * Why an offered template is quarantined, with the content scan's count when it flagged anything.
	 *
	 * @param string               $appId The offering app.
	 * @param array<string, mixed> $scan  The content scan report.
	 *
	 * @return string The reason.
	 */
	private static function quarantineReason(string $appId, array $scan): string {
		$reason = 'Offered by the app ' . $appId . '. Review before use.';
		$flagged = count($scan['findings'] ?? []);
		if ($flagged > 0) {
			$reason .= ' The content scan flagged ' . $flagged . ' pattern(s).';
		}

		return $reason;
	}//end quarantineReason()

	/**
	 * Save the template object, replacing the given uuid when there is one; app offers bypass RBAC.
	 *
	 * @param array<string, mixed> $data The object data.
	 * @param string|null          $uuid The template to replace, or null for a new one.
	 *
	 * @return ObjectEntity The saved template.
	 */
	private function persist(array $data, ?string $uuid): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
						register: AgentTemplateService::REGISTER_SLUG,
						schema: AgentTemplateService::TEMPLATE_SCHEMA
					),
				uuid: $uuid
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end persist()

	/**
	 * Scan an offered system prompt with OpenRegister's content scanner, as every
	 * outside template import is scanned.
	 *
	 * @param string $systemPrompt The prompt.
	 *
	 * @return array<string, mixed> The scan report, with `scannedAt`.
	 */
	private function scan(string $systemPrompt): array {
		$report = $this->contentScanService->scan(content: $systemPrompt, metadata: []);
		$report['scannedAt'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c');

		return $report;
	}//end scan()
}//end class
