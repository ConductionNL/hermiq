<?php

/**
 * Unit tests for the run and request value objects the services pass between their helpers: each keeps what it was given and starts from the documented defaults.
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

use DateTimeImmutable;
use OCA\Hermiq\Service\Agent\PullRequester;
use OCA\Hermiq\Service\AgentRun\AgentRunOutcome;
use OCA\Hermiq\Service\AgentRun\FlowRunInput;
use OCA\Hermiq\Service\AgentRun\ResultFieldWrite;
use OCA\Hermiq\Service\AgentRun\WebhookRunOutcome;
use OCA\Hermiq\Service\AppTemplate\OfferSave;
use OCA\Hermiq\Service\Approval\ApprovalInboxReader;
use OCA\Hermiq\Service\Approval\MirrorTaskRef;
use OCA\Hermiq\Service\ArchiveWorkspace;
use OCA\Hermiq\Service\Assistant\AgentProvisioning;
use OCA\Hermiq\Service\Assistant\ConversationOwner;
use OCA\Hermiq\Service\Chat\AttachmentRef;
use OCA\Hermiq\Service\Chat\SessionSchemas;
use OCA\Hermiq\Service\Engine\PlaceholderRequest;
use OCA\Hermiq\Service\Engine\TitleRequest;
use OCA\Hermiq\Service\Engine\ToolSurfaceRun;
use OCA\Hermiq\Service\Eval\L5EvidenceContext;
use OCA\Hermiq\Service\GoalCandidates;
use OCA\Hermiq\Service\Graph\GraphExtractionRun;
use OCA\Hermiq\Service\LessonAuthoring\AuthoringRequest;
use OCA\Hermiq\Service\LessonDraftRequest;
use OCA\Hermiq\Service\Schedule\OnceTimerHold;
use OCA\Hermiq\Service\ScheduleAlert;
use OCA\Hermiq\Service\SkillConsolidation\DraftEvalSubject;
use OCA\Hermiq\Service\SkillDraftOverride;
use OCA\Hermiq\Service\Talk\ApprovalRoom;
use OCA\Hermiq\Service\Talk\BotFailure;
use OCA\Hermiq\Service\TalkPost;
use OCA\Hermiq\Service\WebResearch\EgressRequest;
use OCA\Hermiq\Service\WebResearch\WebFetchRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Value objects under OCA\Hermiq\Service.
 */
class ServiceValueObjectsTest extends TestCase {

	/**
	 * Run outcomes keep status, summary and context; the start time is optional.
	 *
	 * @return void
	 */
	public function testRunOutcomesKeepWhatTheyWereGiven(): void {
		$at = new DateTimeImmutable('2026-12-20T02:00:00Z');

		$agent = new AgentRunOutcome(status: 'completed', summary: 'done', payload: ['a' => 1], startedAt: $at);
		self::assertSame(['completed', 'done', ['a' => 1], $at], [$agent->status, $agent->summary, $agent->payload, $agent->startedAt]);
		self::assertNull((new AgentRunOutcome(status: 'failed', summary: '', payload: []))->startedAt);

		$hook = new WebhookRunOutcome(status: 'failed', summary: 'boom', context: ['x' => 'y'], startedAt: $at);
		self::assertSame(['failed', 'boom', ['x' => 'y'], $at], [$hook->status, $hook->summary, $hook->context, $hook->startedAt]);
		self::assertNull((new WebhookRunOutcome(status: 's', summary: 's', context: []))->startedAt);

		$flow = new FlowRunInput(payload: ['k' => 'v']);
		self::assertSame(['k' => 'v'], $flow->payload);
		self::assertSame('', $flow->organisation);
		self::assertSame('org-1', (new FlowRunInput(payload: [], organisation: 'org-1'))->organisation);

		$write = new ResultFieldWrite(resultField: 'summary', value: 'text', subjectUuid: 'u-1', subjectRegister: 'r', subjectSchema: 's');
		self::assertSame(['summary', 'text', 'u-1', 'r', 's'], [$write->resultField, $write->value, $write->subjectUuid, $write->subjectRegister, $write->subjectSchema]);
	}//end testRunOutcomesKeepWhatTheyWereGiven()

	/**
	 * Requests start with empty optional parts that a caller fills in.
	 *
	 * @return void
	 */
	public function testRequestsStartFromEmptyOptionalParts(): void {
		$placeholder = new PlaceholderRequest(userId: 'alice', agentData: ['name' => 'A']);
		self::assertSame(['alice', ['name' => 'A'], '', [], []], [$placeholder->userId, $placeholder->agentData, $placeholder->organisation, $placeholder->appContext, $placeholder->startValues]);

		$lesson = new LessonDraftRequest(lessonText: 'Les', language: 'nl');
		self::assertSame(['Les', 'nl', [], ''], [$lesson->lessonText, $lesson->language, $lesson->goals, $lesson->userId]);

		$egress = new EgressRequest(url: 'https://example.org', adminEndpoint: true);
		self::assertSame(['https://example.org', true, [], [], false], [$egress->url, $egress->adminEndpoint, $egress->allowlist, $egress->denylist, $egress->allowInsecureHttp]);

		$graph = new GraphExtractionRun(sourceType: 'file', sourceRef: ['id' => 7]);
		self::assertSame(['file', ['id' => 7], []], [$graph->sourceType, $graph->sourceRef, $graph->byLabel]);

		$failure = new BotFailure(message: 'no room');
		self::assertSame(['no room', []], [$failure->message, $failure->context]);

		$surface = new ToolSurfaceRun();
		self::assertSame([[], null, null, null, null, false, '', '', null], [$surface->functions, $surface->channel, $surface->trace, $surface->agent, $surface->organisation, $surface->dryRun, $surface->conversationId, $surface->runId, $surface->projectKey]);

		$title = new TitleRequest(userMessage: 'hi', userId: 'bob');
		self::assertSame(['hi', 'bob'], [$title->userMessage, $title->userId]);

		$fetch = new WebFetchRun(url: 'https://a.test', config: ['timeout' => 5]);
		self::assertSame(['https://a.test', ['timeout' => 5]], [$fetch->url, $fetch->config]);

		$authoring = new AuthoringRequest(userId: 'u', prompt: 'p', sizes: [1, 2]);
		self::assertSame(['u', 'p', [1, 2]], [$authoring->userId, $authoring->prompt, $authoring->sizes]);

		$offer = new OfferSave(appId: 'app', offerHash: 'h');
		self::assertSame(['app', 'h', null], [$offer->appId, $offer->offerHash, $offer->replaceUuid]);
		self::assertSame('uuid-1', (new OfferSave(appId: 'a', offerHash: 'h', replaceUuid: 'uuid-1'))->replaceUuid);
	}//end testRequestsStartFromEmptyOptionalParts()

	/**
	 * Small references and pairs keep their fields.
	 *
	 * @return void
	 */
	public function testReferencesKeepTheirFields(): void {
		$ended = new DateTimeImmutable('2026-12-19T10:00:00Z');
		$evidence = new L5EvidenceContext(datasetId: 'ds', attributionMode: 'strict', endedAt: $ended);
		self::assertSame(['ds', 'strict', $ended], [$evidence->datasetId, $evidence->attributionMode, $evidence->endedAt]);

		$pairs = [
			[new ArchiveWorkspace(archivePath: '/a.zip', extractDir: '/x'), ['archivePath', 'extractDir'], ['/a.zip', '/x']],
			[new ApprovalRoom(agentId: 'ag', roomToken: 'tok'), ['agentId', 'roomToken'], ['ag', 'tok']],
			[new MirrorTaskRef(uuid: 'm', actor: 'alice'), ['uuid', 'actor'], ['m', 'alice']],
			[new GoalCandidates(original: ['a'], goals: ['b']), ['original', 'goals'], [['a'], ['b']]],
			[new TalkPost(owner: 'o', message: 'msg'), ['owner', 'message'], ['o', 'msg']],
			[new AgentProvisioning(name: 'n', description: 'd', prompt: 'p'), ['name', 'description', 'prompt'], ['n', 'd', 'p']],
			[new ConversationOwner(userId: 'u', app: 'files'), ['userId', 'app'], ['u', 'files']],
			[new SkillDraftOverride(skillId: 's', content: ['c' => 1]), ['skillId', 'content'], ['s', ['c' => 1]]],
			[new PullRequester(uid: 'u', credentialId: 'cred'), ['uid', 'credentialId'], ['u', 'cred']],
			[new OnceTimerHold(timerId: 't', runAs: null), ['timerId', 'runAs'], ['t', null]],
			[new AttachmentRef(fileId: 42, name: 'f.pdf', speaker: 'user'), ['fileId', 'name', 'speaker'], [42, 'f.pdf', 'user']],
			[new ApprovalInboxReader(uid: 'u', previews: null), ['uid', 'previews'], ['u', null]],
		];
		foreach ($pairs as [$object, $fields, $expected]) {
			self::assertSame($expected, array_map(static fn (string $field): mixed => $object->$field, $fields), $object::class);
		}

		$skill = new ObjectEntity();
		$subject = new DraftEvalSubject(skill: $skill, data: ['name' => 'x']);
		self::assertSame([$skill, ['name' => 'x']], [$subject->skill, $subject->data]);

		$calls = [];
		$alert = new ScheduleAlert(logChannel: 'hermiq', notice: static function (string $line) use (&$calls): void {
			$calls[] = $line;
		});
		($alert->notice)('late');
		self::assertSame(['hermiq', ['late']], [$alert->logChannel, $calls]);
	}//end testReferencesKeepTheirFields()

	/**
	 * The chat store's register and schema slugs are the ones the register file declares.
	 *
	 * @return void
	 */
	public function testSessionSchemasNameTheRegisterSchemas(): void {
		self::assertSame('hermiq', SessionSchemas::REGISTER_SLUG);
		self::assertSame('agentsession', SessionSchemas::CONVERSATION_SCHEMA);
		self::assertSame('agentsessionturn', SessionSchemas::MESSAGE_SCHEMA);
		self::assertSame('feedback', SessionSchemas::FEEDBACK_SCHEMA);
		self::assertSame(1000, SessionSchemas::MAX_CONVERSATION_SCAN);

		$register = (string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json');
		foreach ([SessionSchemas::CONVERSATION_SCHEMA, SessionSchemas::MESSAGE_SCHEMA, SessionSchemas::FEEDBACK_SCHEMA] as $slug) {
			self::assertStringContainsString('"' . $slug . '"', $register, $slug);
		}
	}//end testSessionSchemasNameTheRegisterSchemas()
}//end class
