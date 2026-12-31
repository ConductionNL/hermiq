<?php

/**
 * Unit tests for the parameter objects the Nextcloud-native tools, repair steps and commands pass to their helpers, plus the shared constants and the tool error envelope.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\ValueObject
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

namespace OCA\Hermiq\Tests\Unit\ValueObject;


use OCA\Hermiq\Command\MirrorRollbackRun;
use OCA\Hermiq\Controller\SubjectListing;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\BudgetServiceInterface;
use OCA\Hermiq\Kernel\Contracts\OrganisationModelPolicyServiceInterface;
use OCA\Hermiq\Mcp\ReadOnlyToolHints;
use OCA\Hermiq\Repair\BudgetSeedRun;
use OCA\Hermiq\Repair\FlowSeedRun;
use OCA\Hermiq\Repair\ModelPolicySeedRun;
use OCA\Hermiq\Repair\Seed\IncidentSeed;
use OCA\Hermiq\Repair\Support\OrganisationSeed;
use OCA\Hermiq\Service\NcNative\CalendarEvent;
use OCA\Hermiq\Service\NcNative\ContactWrite;
use OCA\Hermiq\Service\NcNative\ErrorEnvelopeTrait;
use OCA\Hermiq\Service\NcNative\MailListing;
use OCA\Hermiq\Service\NcNative\MailMessageRead;
use OCA\Hermiq\Service\NcNative\TaskCompletion;
use OCA\Hermiq\Service\NcNative\TaskCreation;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Calendar\ICalendar;
use OCP\Calendar\ICreateFromString;
use OCP\IAddressBook;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Helper parameter objects, constants and the NcNative error envelope.
 */
class HelperValueObjectsTest extends TestCase {

	/**
	 * A subject listing is complete only with both an origin app and a subject id.
	 *
	 * @return void
	 */
	public function testSubjectListingIsCompleteOnlyWithAppAndSubject(): void {
		$listing = new SubjectListing(originApp: 'dossiq', subjectId: 'case-1');
		self::assertTrue($listing->isComplete());
		self::assertSame(['', 25, 0], [$listing->subjectType, $listing->limit, $listing->offset]);

		self::assertFalse((new SubjectListing(originApp: '', subjectId: 'case-1'))->isComplete());
		self::assertFalse((new SubjectListing(originApp: 'dossiq', subjectId: ''))->isComplete());
	}//end testSubjectListingIsCompleteOnlyWithAppAndSubject()

	/**
	 * Paging returns a new listing for the same subject and leaves the original alone.
	 *
	 * @return void
	 */
	public function testSubjectListingAtPageKeepsTheSubject(): void {
		$listing = new SubjectListing(originApp: 'dossiq', subjectId: 'case-1', subjectType: 'zaak', limit: 10, offset: 0);
		$page    = $listing->atPage(offset: 20, limit: 5);

		self::assertNotSame($listing, $page);
		self::assertSame(['dossiq', 'case-1', 'zaak', 5, 20], [$page->originApp, $page->subjectId, $page->subjectType, $page->limit, $page->offset]);
		self::assertSame([10, 0], [$listing->limit, $listing->offset]);
	}//end testSubjectListingAtPageKeepsTheSubject()

	/**
	 * The NcNative tools report a failure as {error: {code, message}}.
	 *
	 * @return void
	 */
	public function testErrorEnvelopeShape(): void {
		$tool = new class {
			use ErrorEnvelopeTrait;

			/**
			 * Expose the trait's private helper.
			 *
			 * @param string $code    The error code.
			 * @param string $message The message.
			 *
			 * @return array
			 */
			public function envelope(string $code, string $message): array {
				return $this->err($code, $message);
			}
		};

		self::assertSame(['error' => ['code' => 'not_found', 'message' => 'No such task']], $tool->envelope('not_found', 'No such task'));
	}//end testErrorEnvelopeShape()

	/**
	 * NcNative parameter objects keep their targets and start from their defaults.
	 *
	 * @return void
	 */
	public function testNcNativeParameterObjects(): void {
		$book    = $this->createMock(IAddressBook::class);
		$contact = new ContactWrite(book: $book, name: 'Jan');
		self::assertSame([$book, 'Jan', [], ''], [$contact->book, $contact->name, $contact->arguments, $contact->agentId]);

		$manager  = new stdClass();
		$messages = new stdClass();
		$listing  = new MailListing(manager: $manager, messages: $messages);
		self::assertSame([$manager, $messages, 0, 1, 1], [$listing->manager, $listing->messages, $listing->mailboxId, $listing->page, $listing->pageSize]);

		$read = new MailMessageRead(manager: $manager, id: 9);
		self::assertSame([$manager, 9, null, null, false, null], [$read->manager, $read->id, $read->accounts, $read->clients, $read->includeHtml, $read->message]);

		$calendar = $this->createMock(ICreateFromString::class);
		$event    = new CalendarEvent(calendar: $calendar, arguments: ['title' => 'Overleg']);
		self::assertSame([$calendar, ['title' => 'Overleg'], [], ''], [$event->calendar, $event->arguments, $event->attendees, $event->agentId]);

		$creation = new TaskCreation(target: $calendar, taskUid: 'uid-1');
		self::assertSame([$calendar, 'uid-1', []], [$creation->target, $creation->taskUid, $creation->fields]);

		$backend    = new stdClass();
		$completion = new TaskCompletion(backend: $backend, taskUid: 'uid-2');
		self::assertSame([$backend, 'uid-2', '', null, 0, ''], [$completion->backend, $completion->taskUid, $completion->agentId, $completion->list, $completion->calendarId, $completion->objectUri]);
		$completion->list = $this->createMock(ICalendar::class);
		self::assertInstanceOf(ICalendar::class, $completion->list);
	}//end testNcNativeParameterObjects()

	/**
	 * Repair and command run objects keep their output and collaborators.
	 *
	 * @return void
	 */
	public function testRepairAndCommandRunObjects(): void {
		$output = $this->createMock(IOutput::class);
		$mapper = $this->createMock(FlowMapper::class);

		$flow = new FlowSeedRun(mapper: $mapper, output: $output);
		self::assertSame([$mapper, $output], [$flow->mapper, $flow->output]);

		$budget                     = new BudgetSeedRun(output: $output);
		$budget->objectService      = $this->createMock(ObjectService::class);
		$budget->organisationMapper = $this->createMock(OrganisationMapper::class);
		$budget->budgetService      = $this->createMock(BudgetServiceInterface::class);
		self::assertSame($output, $budget->output);

		$policy                     = new ModelPolicySeedRun(output: $output);
		$policy->policyService      = $this->createMock(OrganisationModelPolicyServiceInterface::class);
		$policy->organisationMapper = $budget->organisationMapper;
		self::assertSame([$output, $budget->organisationMapper], [$policy->output, $policy->organisationMapper]);

		$incident = new IncidentSeed(output: $output, row: ['title' => 'Storing']);
		self::assertSame([$output, ['title' => 'Storing']], [$incident->output, $incident->row]);

		$org = new OrganisationSeed(organisation: 'org-1', payload: ['k' => 'v']);
		self::assertSame(['org-1', ['k' => 'v']], [$org->organisation, $org->payload]);

		$console  = $this->createMock(OutputInterface::class);
		$rollback = new MirrorRollbackRun(output: $console, dryRun: true);
		self::assertSame([$console, true, '', '', 0, []], [$rollback->output, $rollback->dryRun, $rollback->scheduleUuid, $rollback->flowId, $rollback->rolledBack, $rollback->failed]);
	}//end testRepairAndCommandRunObjects()

	/**
	 * The app id constant and the read-only MCP hints carry the expected values.
	 *
	 * @return void
	 */
	public function testSharedConstants(): void {
		self::assertSame('hermiq', AppIdentity::APP_ID);
		self::assertSame(
			['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'scope' => 'read'],
			ReadOnlyToolHints::HINTS
		);
	}//end testSharedConstants()
}//end class
