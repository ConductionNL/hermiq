<?php

/**
 * Hermiq HermiqToolProvider (nc-native-tools).
 *
 * The class name follows OpenRegister's per-app MCP discovery convention
 * (`OCA\{Namespace}\Mcp\{Namespace}ToolProvider`) so McpToolsService autowires it as the
 * hermiq provider (the FQCN candidate OR falls back to when the service alias is not
 * resolvable from OR's container).
 *
 * Exposes Nextcloud-native capabilities — Files, Contacts, Calendar, Deck and outbound
 * email — as agent tools through OpenRegister's MCP IMcpToolProvider interface, so Hermiq
 * agents act inside the host Nextcloud with no second tool-registration mechanism
 * (nc-native-tools, ADR-001 Option C+). Every tool enforces a per-object IDOR guard by
 * scoping strictly to the acting user's own resources (their user folder, addressbooks,
 * calendars, email) — the runtime passes the user session through unchanged, never
 * impersonating. invokeTool() never throws: every failure returns a structured error.
 *
 * Remote / non-Nextcloud systems are out of scope here and route through OpenConnector's
 * CallService — no provider opens a direct HTTP client.
 *
 * An agent turn reaches these tools through Hermiq's own engine (`Engine\FacadeToolInvoker`),
 * which applies the agent's grants before it dispatches here; each tool is also directly
 * invocable through OpenRegister's tool registry.
 * hermiq-domain-mcp-tools additionally registers four read tools over Hermiq's own
 * domain objects (`DomainToolDescriptors`): listAgents, getAgentStatus,
 * listPendingApprovals and searchSkills. They run in `Service\Mcp\DomainTools`, which
 * delegates to the read path each page already uses, under the same guard. No tool
 * starts an agent run (hermiq-mcp-adoption).
 *
 * agent-tool-governance-and-disclosure additionally registers `hermiq.searchTools`
 * here (design.md §2) — Hermiq's progressive-disclosure meta-tool. It flows through
 * the SAME registration mechanism as the six tools above (so it enumerates in
 * `ToolRegistryFacade::listTools()` and is subject to the SAME grant/whitelist
 * rules as any other tool), but its INVOCATION never reaches `invokeTool()` below:
 * `Engine\FacadeToolInvoker::__call()` short-circuits it directly against
 * `ToolSearchService` (Hermiq-internal, no facade round-trip — see that class).
 * The `unknown_tool` branch here is a defensive fallback only, for the
 * (non-Hermiq-engine) case where something else calls the facade directly.
 *
 * agent-memory-tools additionally registers `hermiq.rememberMemory`/
 * `hermiq.recallMemory`/`hermiq.forgetMemory` here — the MemGPT/Letta
 * "self-editing memory" tools that let an agent decide, mid-run, to write/search/
 * retract its own durable memory (`MemoryService`'s `Memory`/`UserProfile` objects),
 * instead of memory only ever being written by operator/app-driven code. These three
 * flow through the exact same `invokeTool()`/governance path as every other tool
 * here (tracing, tenant scoping, `Agent.tools` allowlist) — no new mechanism.
 *
 * web-research-tool additionally registers `hermiq.webSearch`/`hermiq.webFetch` here
 * — the ONE explicit, narrowly-scoped exception to this class's own "remote systems
 * route through OpenConnector's CallService" rule stated above (see the
 * `nc-native-tools` MODIFIED requirement and `discovery.md`): `CallService` is built
 * around an admin-pre-registered `Source.location`, structurally incapable of
 * fetching a URL an LLM only learns of at call time (typically from a `web.search`
 * result). Both tools instead call out directly via `OCP\Http\Client\IClientService`,
 * behind their own dedicated SSRF/allowlist/denylist egress guard
 * (`Service\WebResearch\WebResearchEgressGuard`) that runs before every request —
 * see that class's docblock for the full security rationale. Both are `scope: 'read'`
 * / `readOnlyHint: true`, so they classify as read-only under
 * `ToolGrantResolver::isWriteOrDestructive()` (auto-allowed under default-deny,
 * invoked for real — not neutralised — under `run-replay-and-dry-run`'s dry-run
 * preview) exactly like every other read tool here; an org's `agent-guardrails`
 * policy MAY still classify either tool id `confirm`/`deny` explicitly, which
 * `FacadeToolInvoker` enforces before either ever dispatches.
 *
 * sub-agent-delegation additionally registers `hermiq.delegateAgent` here — lets one
 * Hermiq agent invoke another, in the same organisation and on its own explicit
 * `Agent.delegationAllowlist`, as a bounded sequential sub-task in an isolated
 * conversation. `scope: 'create'` / `destructiveHint: true` classifies it as
 * write/destructive under `ToolGrantResolver::isWriteOrDestructive()` (so it is
 * default-denied like any other write tool — an agent needs it BOTH in its `tools`
 * grant AND its `delegationAllowlist`) and as side-effecting under
 * `ToolClassificationService::isSideEffecting()` (so a dry-run neutralises it like
 * any other side-effecting tool, never actually delegating). All governance —
 * self/cycle refusal, the allowlist, depth/fan-out bounds, cross-organisation
 * refusal, tenant-model-policy, the kill-switch, the budget hard cap, and the
 * target-requires-approval refusal — lives in `DelegationService::delegate()`; this
 * method only validates the tool's own input shape and forwards to it.
 *
 * @category Mcp
 * @package  OCA\Hermiq\Mcp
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
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ComputerUseServiceInterface;
use OCA\Hermiq\Kernel\Contracts\CourseRecommendationEngineInterface;
use OCA\Hermiq\Kernel\Contracts\DelegationServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GraphToolsInterface;
use OCA\Hermiq\Kernel\Contracts\ImageGenerationServiceInterface;
use OCA\Hermiq\Kernel\Contracts\MailReadServiceInterface;
use OCA\Hermiq\Kernel\Contracts\MemoryServiceInterface;
use OCA\Hermiq\Kernel\Contracts\NcNativeWriteServiceInterface;
use OCA\Hermiq\Kernel\Contracts\TaskWriteServiceInterface;
use OCA\Hermiq\Kernel\Contracts\TalkMessageToolInterface;
use OCA\Hermiq\Kernel\Contracts\ToolAccessRequestServiceInterface;
use OCA\Hermiq\Kernel\Contracts\WebFetchServiceInterface;
use OCA\Hermiq\Kernel\Contracts\WebSearchClientInterface;
use OCA\Hermiq\Service\Browser\BrowserTool;
use OCA\Hermiq\Service\CustomTool\CustomToolInvoker;
use OCA\Hermiq\Service\CustomTool\CustomToolService;
use OCA\Hermiq\Service\CodeSandbox\CodeSandboxSettings;
use OCA\Hermiq\Service\CodeSandbox\InstallToolService;
use OCA\Hermiq\Service\CodeSandbox\RunCodeTool;
use OCA\Hermiq\Service\CodeSandbox\RunInstalledToolService;
use OCA\Hermiq\Service\Mcp\DomainTools;
use OCA\Hermiq\Service\Research\ResearchTool;
use OCA\Hermiq\Service\Workspace\WorkspaceToolset;
use OCA\Hermiq\Service\Workspace\WorkspaceWrites;
use OCA\OpenRegister\Mcp\IMcpToolProvider;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;
use OCP\App\IAppManager;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Contacts\IManager as IContactsManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserSession;
use OCP\Mail\IMailer;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * MCP tool provider exposing Files/Contacts/Calendar/Deck/email as agent tools.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)   One provider aggregates six distinct
 *   Nextcloud/Hermiq capabilities; each needs its own collaborator.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Complexity is the sum of one
 *   dispatch branch + one small, single-responsibility handler per registered tool
 *   (agent-memory-tools added three) — each handler stays independently simple and
 *   testable; the total tracks the catalogue size, not incidental complexity.
 *
 * 🔴 Implements IMcpToolProvider DIRECTLY. This class used to also extend
 * `OCA\OpenRegister\Mcp\AbstractToolHandler`, which OpenRegister has since
 * removed — leaving a parent that could not be autoloaded. Every request then
 * failed to resolve this provider ("[Application] Resolve failed … Class
 * OCA\OpenRegister\Mcp\AbstractToolHandler not found"), so hermiq contributed
 * ZERO tools to the catalogue: agent tool grants resolved to nothing and
 * scheduled runs died with "This agent's tool grants resolve to no tools".
 *
 * The inheritance was vestigial — no `parent::` call anywhere — and all three
 * interface methods (getAppId/getTools/invokeTool) are implemented here. Do
 * not reintroduce a base class from OpenRegister without checking it still
 * exists there: a missing parent fails at autoload, not at compile, so the
 * damage shows up as an empty tool catalogue rather than a fatal.
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassLength) Measured, not waved through: of this
 *   class's lines, `TOOL_DESCRIPTORS` alone is ~346 — a declarative table of tool
 *   metadata (id, reach, description, inputSchema, hints) with no control flow in it
 *   at all. The rule is counting a data literal. The table is deliberately adjacent to
 *   the `invokeTool()` lookups that dispatch it, because a descriptor whose id no
 *   longer matches a handler is a tool that advertises itself and then fails to run;
 *   keeping the two in one file is what makes that mismatch visible in review.
 */
class HermiqToolProvider implements IMcpToolProvider {

	/**
	 * Maximum bytes returned by readFile (avoid dumping large binaries into a prompt).
	 *
	 * @var int
	 */
	private const MAX_READ_BYTES = 20000;

	/**
	 * The tool catalogue this provider exposes (each id namespaced `hermiq.`).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private const TOOL_DESCRIPTORS = [
		[
			'id' => AppIdentity::APP_ID . '.listFiles',
			'subject' => 'file',
			'action' => 'list',
			// The acting user's own files — nothing they could not already list.
			'reach' => ToolReachResolver::REACH_USER,
			'name' => 'List files',
			'description' => 'List the files and folders in the acting user\'s Nextcloud folder at an optional path.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['path' => ['type' => 'string', 'description' => 'Folder path relative to the user root (default: root).']],
				'required' => [],
			],
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.readFile',
			'subject' => 'file',
			'action' => 'get',
			'reach' => ToolReachResolver::REACH_USER,
			'name' => 'Read file',
			'description' => 'Read the text content of a file in the acting user\'s Nextcloud folder (size-capped).',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['path' => ['type' => 'string', 'description' => 'File path relative to the user root.']],
				'required' => ['path'],
			],
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.searchContacts',
			'subject' => 'contact',
			'action' => 'search',
			// 🔴 `user`, NOT `instance`, even though the system addressbook
			// surfaces other users' cards. Reach measures blast radius of EFFECT
			// and DISCLOSURE, not the provenance of bytes read — a lookup here
			// changes nothing and tells nobody. This is the rule that keeps the
			// entire OpenRegister read catalogue out of the gate; classify it
			// `instance` and every empty-`tools` agent loses its reads.
			'reach' => ToolReachResolver::REACH_USER,
			'name' => 'Search contacts',
			'description' => 'Search the acting user\'s address books by name or email.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['query' => ['type' => 'string', 'description' => 'The search term.']],
				'required' => ['query'],
			],
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.listCalendarEvents',
			'subject' => 'calendarEvent',
			'action' => 'list',
			'reach' => ToolReachResolver::REACH_USER,
			'name' => 'List calendar events',
			'description' => 'List upcoming events from the acting user\'s calendars within the next N days.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['days' => ['type' => 'integer', 'description' => 'Look-ahead window in days (default 7).']],
				'required' => [],
			],
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.sendMail',
			// `send`, not `create`. Sending is not creating a record someone can
			// review before it leaves — it is irreversible and reaches a third
			// party, and a matrix that files it under `create` invites granting
			// it alongside "create a note".
			'subject' => 'mail',
			'action' => 'send',
			// 🔴 The tool this whole axis exists for. Its `scope` is `create`,
			// which reads as harmless — "makes a thing" — while the effect is
			// irreversible and lands in a third party's inbox. `external` is the
			// honest label; scope alone was actively misleading here.
			'reach' => ToolReachResolver::REACH_EXTERNAL,
			'name' => 'Send email',
			'description' => 'Send an email from the acting user to a recipient.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'to' => ['type' => 'string', 'description' => 'Recipient email address.'],
					'subject' => ['type' => 'string', 'description' => 'Email subject.'],
					'body' => ['type' => 'string', 'description' => 'Plain-text email body.'],
				],
				'required' => ['to', 'subject', 'body'],
			],
			// Sends externally-visible email as the acting user; the send cannot be
			// recalled once accepted by the mail transport — irreversible + externally
			// visible, so destructiveHint is true even though nothing is deleted.
			'readOnlyHint' => false,
			'destructiveHint' => true,
			'idempotentHint' => false,
			'scope' => 'create',
		],
		[
			'id' => AppIdentity::APP_ID . '.listDeckBoards',
			'subject' => 'deckBoard',
			'action' => 'list',
			'reach' => ToolReachResolver::REACH_USER,
			'name' => 'List Deck boards',
			'description' => 'List the acting user\'s Deck boards (requires the Deck app).',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [],
				'required' => [],
			],
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.searchTools',
			'subject' => 'tool',
			'action' => 'search',
			// Reads the agent's own catalogue; touches nothing outside itself.
			'reach' => ToolReachResolver::REACH_SELF,
			'name' => 'Search tools',
			'description' => 'Search this agent\'s available tool catalogue by keyword when the full list was not '
				. 'shown (progressive disclosure); returns matching tool descriptors you can then call directly.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['query' => ['type' => 'string', 'description' => 'Keyword(s) describing the capability you need.']],
				'required' => ['query'],
			],
			// In-memory substring match over this run's already-resolved descriptor
			// set (ToolSearchService) — no I/O, no writes.
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.askPerson',
			'subject' => 'question',
			'action' => 'ask',
			// Asks the person in the conversation; touches nothing outside the run.
			'reach' => ToolReachResolver::REACH_SELF,
			'name' => 'Ask a person',
			'description' => 'Ask the person a question when you cannot go on without their answer, with up to four '
				. 'suggested answers. This ends your turn: after calling it, end your answer and wait. The person\'s '
				. 'answer arrives as their next message.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'question' => ['type' => 'string', 'maxLength' => 500, 'description' => 'The question, in one or two sentences.'],
					'options' => [
						'type' => 'array',
						'maxItems' => 4,
						'items' => ['type' => 'string', 'maxLength' => 80],
						'description' => 'Up to four suggested answers, each shown as a button.',
					],
					'allowOther' => ['type' => 'boolean', 'description' => 'Whether the person may also answer in their own words.'],
				],
				'required' => ['question'],
			],
			// Handled inside the Hermiq engine: it records the question and ends the turn.
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.listAvailableTools',
			'subject' => 'tool',
			'action' => 'list',
			// Reads the instance catalogue and the agent's own grants; writes nothing.
			'reach' => ToolReachResolver::REACH_SELF,
			'name' => 'List available tools',
			'description' => 'Discover capabilities that exist on this instance but are NOT granted to you, so you '
				. 'can ask for one instead of telling the user it does not exist. Returns metadata only — id, what '
				. 'it does, which app provides it, whether it reads or writes, and whether you already hold it. '
				. 'A tool listed here but not held CANNOT be called until an access request is granted; use '
				. 'requestToolAccess for that. Unlike searchTools, which only sees what you already have.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['query' => ['type' => 'string', 'description' => 'Keyword(s) describing the capability you need.']],
				'required' => [],
			],
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.requestToolAccess',
			// `request`, deliberately not a CRUD verb. This tool asks a HUMAN
			// for a grant; forcing it into `create` would put the thing that
			// escalates privilege in the same bucket as the things it escalates
			// privilege to.
			'subject' => 'toolAccess',
			'action' => 'request',
			// Writes an AccessRequest object and notifies the agent's owner.
			'reach' => ToolReachResolver::REACH_USER,
			'name' => 'Request tool access',
			'description' => 'Ask the user who owns you for permission to use a tool you do not hold. Raises a '
				. 'request they must approve — it does NOT grant anything, and the tool stays uncallable until they '
				. 'say yes. Give an honest, specific reason: it is shown to them beside the tool\'s identity and '
				. 'reach, and it is what they decide on. One pending request per tool; a refusal stands until they '
				. 'reopen it.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'toolId' => ['type' => 'string', 'description' => 'The tool id exactly as listAvailableTools returned it.'],
					'reason' => ['type' => 'string', 'description' => 'Why you need it, for the human deciding.'],
				],
				'required' => ['toolId', 'reason'],
			],
			'readOnlyHint' => false,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'write',
		],
		[
			'id' => AppIdentity::APP_ID . '.recommendCourses',
			'subject' => 'course',
			'action' => 'recommend',
			'reach' => ToolReachResolver::REACH_USER,
			'name' => 'Recommend courses',
			'description' => 'Get the acting learner\'s current ranked, explained next-best-course recommendations '
				. '(ai-course-recommendations). Advisory only, self-scoped to the caller; ranking is a deterministic '
				. 'weighted-signal score, not an LLM judgement — the explanation text may be LLM-phrased.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [],
				'required' => [],
			],
			// NOT read-only: CourseRecommendationEngine::getOrRegenerate() persists a
			// fresh CourseRecommendation object via ObjectService::saveObject() (create
			// or update) whenever the cached set is absent or past its 24h staleAt TTL
			// — only an unexpired cache hit avoids the write. Re-running after
			// staleness can also change output (LLM-phrased explanation text, a new
			// staleAt timestamp), so it is not idempotent either.
			'readOnlyHint' => false,
			'destructiveHint' => false,
			'idempotentHint' => false,
			'scope' => 'update',
		],
		[
			'id' => AppIdentity::APP_ID . '.rememberMemory',
			'subject' => 'memory',
			'action' => 'create',
			'reach' => ToolReachResolver::REACH_SELF,
			'name' => 'Remember a fact',
			'description' => 'Append a durable fact to your own memory (scope: agent) or to what you know about the '
				. 'person you are talking with (scope: user), so you can recall it in a future turn or session. '
				. 'In a project session scope agent stores it in that project\'s memory. Use shared only for a fact '
				. 'that holds for every project, such as a naming convention of the organisation.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'content' => ['type' => 'string', 'description' => 'The fact to remember.'],
					'scope' => [
						'type' => 'string',
						'enum' => ['agent', 'user', 'shared'],
						'description' => 'Whose memory to append to: your own (agent; the project\'s memory in a project '
							. 'session), your memory shared by every project (shared), or the acting user\'s profile (user).',
					],
				],
				'required' => ['content', 'scope'],
			],
			// Appends a new entry every call — never idempotent, never destructive
			// (soft-delete-only forgetting lives in forgetMemory, not here); content
			// is redacted before persist (MemoryService::appendEntry()).
			'readOnlyHint' => false,
			'destructiveHint' => false,
			'idempotentHint' => false,
			'scope' => 'create',
		],
		[
			'id' => AppIdentity::APP_ID . '.recallMemory',
			'subject' => 'memory',
			'action' => 'search',
			'reach' => ToolReachResolver::REACH_SELF,
			'name' => 'Recall memory',
			'description' => 'Search your own remembered facts, what you know about the acting user, and past '
				. 'conversation turns for a query — so you can decide what is relevant to this turn instead of '
				. 'everything being silently injected.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'query' => [
						'type' => 'string',
						'description' => 'Keyword(s) or a natural-language query to search memory and history for.',
					],
				],
				'required' => ['query'],
			],
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.forgetMemory',
			'subject' => 'memory',
			'action' => 'delete',
			// `delete` scope but `self` reach — reversible and private to the
			// agent. It stays gated regardless, because gating is a UNION:
			// reach only ever ADDS tools to the gate, it never removes one.
			'reach' => ToolReachResolver::REACH_SELF,
			'name' => 'Forget a fact',
			'description' => 'Retract one previously-remembered fact you no longer believe, by its entry id (from a '
				. 'prior rememberMemory or recallMemory result). This is a soft delete — the fact stops being recalled '
				. 'but is never erased from the audit history.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['id' => ['type' => 'string', 'description' => 'The entry id to forget (from rememberMemory or recallMemory).']],
				'required' => ['id'],
			],
			// A soft delete: excludes the entry from future recall/budget counting.
			// Never a hard delete (the entry stays in the stored array and AuditTrail),
			// but the effect is real and irreversible via this tool — destructiveHint
			// true, mirroring sendMail's "irreversible effect, nothing physically
			// erased" reasoning. Repeating the same id is a no-op (idempotent).
			'readOnlyHint' => false,
			'destructiveHint' => true,
			'idempotentHint' => true,
			'scope' => 'delete',
		],
		[
			'id' => AppIdentity::APP_ID . '.webSearch',
			'subject' => 'web',
			'action' => 'search',
			// Egress. `scope: read` made this look inert; the query itself leaves
			// the instance, so the model's wording reaches a third party.
			'reach' => ToolReachResolver::REACH_EXTERNAL,
			'name' => 'Web search',
			'description' => 'Search the open web via the admin-configured search backend and return ranked '
				. 'title/url/snippet results. Reports itself unavailable (never a fabricated result) if no backend '
				. 'is configured.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['query' => ['type' => 'string', 'description' => 'The search query.']],
				'required' => ['query'],
			],
			// GET-only against an admin-configured backend; no write, no side effect.
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.webFetch',
			'subject' => 'web',
			'action' => 'get',
			// Fetches a CALLER-SUPPLIED url — the model chooses where the
			// request goes, which is egress under model control.
			'reach' => ToolReachResolver::REACH_EXTERNAL,
			'name' => 'Web fetch',
			'description' => 'Fetch a URL via HTTP GET and return extracted readable text (text/html, '
				. 'text/plain, or text/markdown only; size-capped; delimited as untrusted external content). '
				. 'Blocks private/loopback/link-local/cloud-metadata addresses (checked against the resolved IP) '
				. 'and never follows redirects automatically.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => ['url' => ['type' => 'string', 'description' => 'The URL to fetch (https:// by default).']],
				'required' => ['url'],
			],
			// GET-only, read-only by construction — see WebResearchEgressGuard for the
			// egress governance that makes an agent-chosen target safe to invoke.
			'readOnlyHint' => true,
			'destructiveHint' => false,
			'idempotentHint' => true,
			'scope' => 'read',
		],
		[
			'id' => AppIdentity::APP_ID . '.delegateAgent',
			// `delegate` is its own verb because the thing it does is hand the
			// caller's authority to another agent. No CRUD verb describes that,
			// and picking the nearest one would understate it.
			'subject' => 'agent',
			'action' => 'delegate',
			// `instance` as its OWN reach — but a delegation composes: the
			// effective reach of a delegated run is the MAX of this and the
			// delegate's, so handing work to an agent that can send mail is an
			// external act. A delegation cannot launder reach.
			'reach' => ToolReachResolver::REACH_INSTANCE,
			'name' => 'Delegate to another agent',
			'description' => 'Delegate a bounded sub-task to another agent explicitly named on your delegation '
				. 'allowlist, in the same organisation. Runs the target agent in a fresh, isolated conversation and '
				. 'returns its final text result. Sequential only — this call blocks until the sub-agent finishes.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'targetAgentId' => [
						'type' => 'string',
						'format' => 'uuid',
						'description' => 'UUID of the agent to delegate to (must be on your delegation allowlist).',
					],
					'task' => [
						'type' => 'string',
						'description' => 'The bounded task/prompt to hand to the target agent.',
					],
				],
				'required' => ['targetAgentId', 'task'],
			],
			// A real, irreversible sub-agent run (its own budget/audit entry,
			// possibly its own side effects) — never read-only, never idempotent
			// (each call is a fresh sub-run), destructiveHint true so it is
			// default-denied like any other write tool and neutralised under a
			// dry-run preview (see class docblock).
			'readOnlyHint' => false,
			'destructiveHint' => true,
			'idempotentHint' => false,
			'scope' => 'create',
		],
		[
			'id' => AppIdentity::APP_ID . '.delegateAgents',
			// The same act as `delegateAgent`, for several independent parts at
			// once: each part passes every gate a single delegation passes.
			'subject' => 'agent',
			'action' => 'delegate',
			'reach' => ToolReachResolver::REACH_INSTANCE,
			'name' => 'Delegate parts to several agents',
			'description' => 'Hand several independent parts of one task to agents on your delegation allowlist, '
				. 'in the same organisation, in one call. Use this instead of several delegateAgent calls when the '
				. 'parts do not depend on each other. Each part runs the target agent in its own isolated '
				. 'conversation. Returns one result per part, in the order of the parts: its final text, or why '
				. 'it was refused or failed. A refused part does not stop the others.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'parts' => [
						'type' => 'array',
						'minItems' => 1,
						'description' => 'The parts, each with the agent to hand it to and its bounded task.',
						'items' => [
							'type' => 'object',
							'properties' => [
								'targetAgentId' => [
									'type' => 'string',
									'format' => 'uuid',
									'description' => 'UUID of the agent for this part (must be on your delegation allowlist).',
								],
								'task' => [
									'type' => 'string',
									'description' => 'The bounded task/prompt for this part.',
								],
							],
							'required' => ['targetAgentId', 'task'],
						],
					],
				],
				'required' => ['parts'],
			],
			// Real sub-agent runs, like delegateAgent: never read-only, never idempotent.
			'readOnlyHint' => false,
			'destructiveHint' => true,
			'idempotentHint' => false,
			'scope' => 'create',
		],
		[
			'id' => AppIdentity::APP_ID . '.askRemoteAgent',
			// Flows-hand-off-and-wait (REQ-A2A-002): a task for an agent on another
			// server, over A2A through the remote agent's integriq source. The task
			// text leaves the instance, so `external`; each call is a new remote
			// task, so never idempotent; default-denied like every write tool, and
			// a grant may name one remote agent (`?remoteAgent=kvk-assistent`).
			'subject' => 'agent',
			'action' => 'delegate',
			'reach' => ToolReachResolver::REACH_EXTERNAL,
			'name' => 'Ask a remote agent',
			'description' => 'Send a task to an agent on another server that an admin registered as a remote agent. '
				. 'Returns its answer when it answers at once; when it keeps working, its answer arrives later in this '
				. 'conversation. The task text leaves this Nextcloud.',
			'inputSchema' => [
				'type' => 'object',
				'properties' => [
					'remoteAgent' => [
						'type' => 'string',
						'description' => 'The handle of the remote agent, for example kvk-assistent.',
					],
					'task' => [
						'type' => 'string',
						'description' => 'What the remote agent should do.',
					],
				],
				'required' => ['remoteAgent', 'task'],
			],
			'readOnlyHint' => false,
			'destructiveHint' => true,
			'idempotentHint' => false,
			'scope' => 'create',
		],
	];

	/**
	 * Constructor.
	 *
	 * @param IUserSession $userSession The current user session (auth + scoping).
	 * @param IRootFolder $rootFolder Files root (scoped per user).
	 * @param IContactsManager $contactsManager Contacts search (acting user's books).
	 * @param ICalendarManager $calendarManager Calendar query (acting user's calendars).
	 * @param IMailer $mailer Outbound email.
	 * @param IAppManager $appManager App availability (Deck) + describe.
	 * @param ContainerInterface $container Lazy Deck BoardService resolution.
	 * @param CourseRecommendationEngineInterface $courseEngine Shared engine backing `recommendCourses`
	 *                                                 (ai-course-recommendations) — no
	 *                                                 duplicated gating/scoring/signal-read
	 *                                                 logic.
	 * @param MemoryServiceInterface $memoryService Shared service backing `rememberMemory`/
	 *                                     `recallMemory`/`forgetMemory`
	 *                                     (agent-memory-tools) — no duplicated
	 *                                     append/redact/recall/soft-delete logic.
	 * @param WebSearchClientInterface $webSearchClient Shared client backing `webSearch`
	 *                                         (web-research-tool) —
	 *                                         SSRF-guarded call to the
	 *                                         admin-configured search backend.
	 * @param WebFetchServiceInterface $webFetchService Shared service backing `webFetch`
	 *                                         (web-research-tool) —
	 *                                         SSRF-guarded GET + readable-text
	 *                                         extraction.
	 * @param DelegationServiceInterface $delegationService Shared governed dispatcher backing
	 *                                             `delegateAgent` (sub-agent-delegation) —
	 *                                             all self/cycle/allowlist/depth/fan-out/
	 *                                             organisation/model-policy/kill-switch/
	 *                                             budget/approval gating lives there.
	 * @param NcNativeWriteServiceInterface $writeService Facade over the Calendar/Contacts/Notes
	 *                                           write services (nc-native-write-tools) —
	 *                                           ownership guards, ADR-088 marking and the
	 *                                           lazy Notes resolution all live there.
	 * @param MailReadServiceInterface $mailReadService Read-only mail (nc-mail-read-tools) —
	 *                                         AI-feature gate and lazy Mail resolution live there.
	 * @param ToolAccessRequestServiceInterface $accessRequests Discovery past the grant and the
	 *                                                 request that can widen it
	 *                                                 (tool-discovery-and-access-requests) —
	 *                                                 backs `listAvailableTools` and
	 *                                                 `requestToolAccess`. Raising a request
	 *                                                 grants nothing; only the agent's owner
	 *                                                 can write `Agent.tools`.
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param HandoffTools|null $handoffTools Backs `askRemoteAgent` (flows-hand-off-and-wait) and `startResearch`
	 *                                       (tools-deep-research-report); a missing service answers its tool as unavailable.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) DI of thirteen distinct capabilities.
	 *
	 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
	 */
	public function __construct(
		// Promoted like every other dependency. These two were previously plain
		// params assigned onto properties DECLARED BY the removed
		// `AbstractToolHandler` base — with the base gone they silently became
		// PHP dynamic properties (deprecated in 8.2), which works at runtime and
		// is why a live tool call still succeeded, but phpstan/psalm correctly
		// flagged the reads and writes as undefined.
		private readonly IUserSession $userSession,
		private readonly IRootFolder $rootFolder,
		private readonly IContactsManager $contactsManager,
		private readonly ICalendarManager $calendarManager,
		private readonly IMailer $mailer,
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly CourseRecommendationEngineInterface $courseEngine,
		private readonly MemoryServiceInterface $memoryService,
		private readonly WebSearchClientInterface $webSearchClient,
		private readonly WebFetchServiceInterface $webFetchService,
		private readonly DelegationServiceInterface $delegationService,
		private readonly NcNativeWriteServiceInterface $writeService,
		private readonly MailReadServiceInterface $mailReadService,
		private readonly ToolAccessRequestServiceInterface $accessRequests,
		private readonly LoggerInterface $logger,
		private readonly ?HandoffTools $handoffTools = null,
	) {
	}//end __construct()

	/**
	 * The app id that namespaces every tool id.
	 *
	 * @return string The app slug (matches info.xml `<id>`).
	 *
	 * @spec openspec/changes/archive/2026-09-06-nc-native-tools/tasks.md#task-1-1
	 */
	public function getAppId(): string {
		return AppIdentity::APP_ID;
	}//end getAppId()

	/**
	 * The full tool catalogue (per-object authorisation is enforced in invokeTool()).
	 *
	 * @return array<int, array<string, mixed>> The tool descriptors.
	 *
	 * @spec openspec/changes/archive/2026-09-06-nc-native-tools/tasks.md#task-1-1
	 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
	 */
	public function getTools(): array {
		// The five nc-native-write-tools descriptors live in their own class so
		// this one stays inside its length budget. The DI alias stays singular per
		// ADR-034/035 — this remains the only IMcpToolProvider; it merely merges.
		return array_merge(
			self::TOOL_DESCRIPTORS,
			NcNativeWriteToolDescriptors::ALL,
			NcMailToolDescriptors::ALL,
			WorkspaceToolDescriptors::ALL,
			GraphToolDescriptors::ALL,
			DomainToolDescriptors::ALL,
			$this->taskDescriptors(),
			NcTalkToolDescriptors::ALL,
			$this->imageDescriptors(),
			$this->customToolDescriptors(),
			$this->codeSandboxDescriptors(),
			ComputerToolDescriptors::ALL,
			BrowserToolDescriptors::ALL,
			ResearchTool::DESCRIPTORS
		);
	}//end getTools()

	/**
	 * The enabled custom tools of the acting user's organisation, as
	 * `hermiq.custom_<slug>` (tools-custom-tools-without-code). Read lazily so a
	 * catalogue built without OpenRegister still has every built-in tool.
	 *
	 * @return array<int, array<string, mixed>> The descriptors.
	 *
	 * @spec openspec/specs/custom-tools/spec.md#requirement-a-custom-tool-is-offered-under-a-two-segment-id-and-only-by-exact-grant-req-custool-002
	 */
	private function customToolDescriptors(): array {
		try {
			$customTools = $this->container->get(CustomToolService::class);
		} catch (Throwable) {
			return [];
		}

		if ($customTools instanceof CustomToolService === false) {
			return [];
		}

		return $customTools->descriptors();
	}//end customToolDescriptors()

	/**
	 * The runCode tool, with the reach of where code runs now (tools-code-sandbox
	 * D3): `self` in the own sandbox, `external` at a hosted one. Listed whether
	 * or not a sandbox is installed; a call then says none is.
	 *
	 * @return array<int, array<string, mixed>> The descriptors.
	 *
	 * @spec openspec/specs/code-sandbox/spec.md#requirement-an-agent-runs-code-only-with-a-grant-and-an-enabled-ai-feature-req-sandbox-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `CodeSandboxToolDescriptors` is a stateless table of tool
	 *   ids and descriptors (constants and pure functions).
	 */
	private function codeSandboxDescriptors(): array {
		try {
			$settings = $this->container->get(CodeSandboxSettings::class);
		} catch (Throwable) {
			$settings = null;
		}

		if ($settings instanceof CodeSandboxSettings) {
			return CodeSandboxToolDescriptors::forReach(reach: $settings->reach());
		}

		return CodeSandboxToolDescriptors::forReach(reach: ToolReachResolver::REACH_SELF);
	}//end codeSandboxDescriptors()

	/**
	 * The task tool descriptors this instance can honour: completeTask only when a
	 * completed task can be written back (tools-nextcloud-tasks).
	 *
	 * @return array<int, array<string, mixed>> The descriptors.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-an-agent-can-complete-a-task-without-losing-what-the-user-wrote-req-nctask-003
	 */
	private function taskDescriptors(): array {
		try {
			$tasks = $this->container->get(TaskWriteServiceInterface::class);
		} catch (Throwable) {
			$tasks = null;
		}

		if ($tasks instanceof TaskWriteServiceInterface && $tasks->canComplete() === true) {
			return NcTaskToolDescriptors::ALL;
		}

		return array_values(
			array_filter(
				NcTaskToolDescriptors::ALL,
				static fn (array $tool): bool => $tool['id'] !== NcTaskToolDescriptors::COMPLETE_TASK
			)
		);
	}//end taskDescriptors()

	/**
	 * The image tool, only while a text-to-image provider is available to the
	 * session's person (chat-attachments-and-images D7).
	 *
	 * @return array<int, array<string, mixed>> The descriptors.
	 *
	 * @spec openspec/specs/image-generation/spec.md#requirement-images-are-created-through-nextcloud-taskprocessing-req-cimg-001
	 */
	private function imageDescriptors(): array {
		try {
			$images = $this->container->get(ImageGenerationServiceInterface::class);
		} catch (Throwable) {
			$images = null;
		}

		if ($images instanceof ImageGenerationServiceInterface
			&& $images->isAvailable(uid: $this->userSession->getUser()?->getUID()) === true
		) {
			return ImageToolDescriptors::ALL;
		}

		return [];
	}//end imageDescriptors()

	/**
	 * The half of the workspace surface that serves a tool id: the write-shaped
	 * tools pass the run approval in WorkspaceWrites, the rest are read-only.
	 *
	 * @param string $toolId A workspace tool id.
	 *
	 * @return class-string<WorkspaceWrites>|class-string<WorkspaceToolset>
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-workspace-tools-dispatch-through-the-single-governed-path
	 */
	private function workspaceHalf(string $toolId): string {
		if (in_array($toolId, WorkspaceToolDescriptors::WRITE_IDS, true) === true) {
			return WorkspaceWrites::class;
		}

		return WorkspaceToolset::class;
	}//end workspaceHalf()

	/**
	 * The tools served by their own class, or null for the ones invokeTool() dispatches.
	 *
	 * The governed workspace tools (hermiq-runner-git-capability) ride this same
	 * dispatch path; there is no second route to a workspace. The toolset reads the
	 * run from the scope the MCP endpoint set from the verified token and refuses
	 * every call made outside one. The knowledge-graph tools answer as the session
	 * user; GraphTools never throws.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The session user and the tool arguments.
	 *
	 * @return array<string, mixed>|null The result, or null when not routed here.
	 *
	 * @spec openspec/specs/knowledge-graph/spec.md#requirement-graph-traversal-is-exposed-as-governed-agent-tools
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CustomToolDescriptors is used through its static API (a pure
	 * helper or named constructor) with no state to inject.
	 */
	private function routed(string $toolId, NativeToolCall $call): ?array {
		// A custom tool of the acting user's organisation (tools-custom-tools-without-code).
		if (CustomToolDescriptors::slugOf(toolId: $toolId) !== null) {
			return $this->invokeCustomTool(toolId: $toolId, call: $call);
		}

		$service = $this->userScopedServiceFor(toolId: $toolId);
		if ($service !== null) {
			return $this->container->get($service)->invoke(uid: $call->uid, toolId: $toolId, arguments: $call->arguments);
		}

		if (in_array($toolId, WorkspaceToolDescriptors::IDS, true) === true) {
			return $this->container->get($this->workspaceHalf(toolId: $toolId))->invoke(toolId: $toolId, arguments: $call->arguments);
		}

		return null;
	}//end routed()

	/**
	 * Run a custom tool through its invoker; a failure becomes the `tool_failed` envelope.
	 *
	 * @param string         $toolId The `hermiq.custom_<slug>` id.
	 * @param NativeToolCall $call   The acting user and arguments.
	 *
	 * @return array<string, mixed> The answer, or an error envelope.
	 *
	 * @spec openspec/specs/custom-tools/spec.md#requirement-a-custom-tool-validates-its-input-and-calls-only-through-the-flow-tool-or-integriq-req-custool-003
	 */
	private function invokeCustomTool(string $toolId, NativeToolCall $call): array {
		try {
			$invoker = $this->container->get(CustomToolInvoker::class);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq custom tools are not available: ' . $e->getMessage());
			return $this->error(code: 'tool_failed', message: 'The tool call failed.');
		}

		if (($invoker instanceof CustomToolInvoker) === false) {
			return $this->error(code: 'tool_failed', message: 'The tool call failed.');
		}

		return $invoker->invoke(toolId: $toolId, arguments: $call->arguments);
	}//end invokeCustomTool()

	/**
	 * The service that owns a graph, domain, Nextcloud task, image, code, computer or browser tool, checked in that order.
	 *
	 * @param string $toolId The namespaced tool id.
	 *
	 * @return string|null The owning service's class, or null for any other tool.
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-computer-use-is-a-high-risk-ai-feature-that-a-grant-alone-cannot-unlock-req-computer-002
	 */
	private function userScopedServiceFor(string $toolId): ?string {
		return match (true) {
			in_array($toolId, GraphToolDescriptors::IDS, true) => GraphToolsInterface::class,
			in_array($toolId, DomainToolDescriptors::IDS, true) => DomainTools::class,
			in_array($toolId, NcTaskToolDescriptors::IDS, true) => TaskWriteServiceInterface::class,
			in_array($toolId, ImageToolDescriptors::IDS, true) => ImageGenerationServiceInterface::class,
			in_array($toolId, ComputerToolDescriptors::IDS, true) => ComputerUseServiceInterface::class,
			in_array($toolId, BrowserToolDescriptors::IDS, true) => BrowserTool::class,
			in_array($toolId, CodeSandboxToolDescriptors::IDS, true) => RunCodeTool::class,
			in_array($toolId, CodeSandboxToolDescriptors::INSTALL_IDS, true) => InstallToolService::class,
			in_array($toolId, CodeSandboxToolDescriptors::RUN_INSTALLED_IDS, true) => RunInstalledToolService::class,
			in_array($toolId, NcTalkToolDescriptors::IDS, true) => TalkMessageToolInterface::class,
			default => null,
		};

	}//end userScopedServiceFor()

	/**
	 * Invoke a tool by id — authorises (scopes to the acting user) BEFORE any data access.
	 *
	 * Never throws: every failure returns `['error' => ['code', 'message']]`.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param array<string, mixed> $arguments The tool arguments.
	 *
	 * @return array<string, mixed> The JSON-encodable result.
	 *
	 * @spec openspec/changes/archive/2026-09-06-nc-native-tools/tasks.md#task-1-7
	 */
	public function invokeTool(string $toolId, array $arguments): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->error(code: 'unauthenticated', message: 'No authenticated user.');
		}

		$call = new NativeToolCall(user: $user, arguments: $arguments);

		// The routed services (user-scoped, workspace) are resolved from the
		// container and run here, outside runNative()'s catch: a failing
		// resolution or service must still answer with the error envelope.
		try {
			$routed = $this->routed(toolId: $toolId, call: $call);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq routed tool failed: ' . $e->getMessage(), ['exception' => $e, 'tool' => $toolId]);
			return $this->error(code: 'tool_failed', message: 'The tool call failed.');
		}

		return $routed ?? $this->runNative(toolId: $toolId, call: $call);
	}//end invokeTool()

	/**
	 * Run one of this class's own tools; a failure becomes the `tool_failed` envelope.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The acting user and arguments.
	 *
	 * @return array<string, mixed> The tool's result, or an error envelope.
	 *
	 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
	 */
	private function runNative(string $toolId, NativeToolCall $call): array {
		try {
			return $this->invokeFileOrPimTool(toolId: $toolId, call: $call)
				?? $this->invokeNoteOrMailTool(toolId: $toolId, call: $call)
				?? $this->invokeAttributedWriteTool(toolId: $toolId, call: $call)
				?? (new AgentMemoryTools(memoryService: $this->memoryService))->invoke(toolId: $toolId, call: $call)
				?? $this->invokeLookupOrDelegationTool(toolId: $toolId, call: $call)
				?? $this->invokeToolAccessTool(toolId: $toolId, call: $call)
				?? (new ResearchTool(starter: $this->handoffTools?->researchStarter))->invoke(toolId: $toolId, call: $call)
				?? $this->unknownToolError(toolId: $toolId);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq nc-native tool failed: ' . $e->getMessage(), ['exception' => $e, 'tool' => $toolId]);
			return $this->error(code: 'tool_failed', message: 'The tool call failed.');
		}//end try
	}//end runNative()

	/**
	 * The error envelope for a tool id this provider does not know.
	 *
	 * @param string $toolId The namespaced tool id.
	 *
	 * @return array<string, mixed> The `unknown_tool` error envelope.
	 */
	private function unknownToolError(string $toolId): array {
		return $this->error(
			code: 'unknown_tool',
			message: "Unknown tool id '" . $toolId . "'. Available: " . implode(', ', array_column(self::TOOL_DESCRIPTORS, 'id')) . '.'
		);
	}//end unknownToolError()

	/**
	 * Files, contacts, calendar listing and outbound mail tools.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The acting user and arguments.
	 *
	 * @return array<string, mixed>|null The result, or null when $toolId is not one of these.
	 */
	private function invokeFileOrPimTool(string $toolId, NativeToolCall $call): ?array {
		return match ($toolId) {
			AppIdentity::APP_ID . '.listFiles' => $this->listFiles(uid: $call->uid, path: $call->text(name: 'path')),
			AppIdentity::APP_ID . '.readFile' => $this->readFile(uid: $call->uid, path: $call->text(name: 'path')),
			AppIdentity::APP_ID . '.searchContacts' => $this->searchContacts(query: $call->text(name: 'query')),
			AppIdentity::APP_ID . '.listCalendarEvents' => $this->listCalendarEvents(uid: $call->uid, days: (int)($call->arguments['days'] ?? 7)),
			AppIdentity::APP_ID . '.sendMail' => $this->sendMail(user: $call->user, arguments: $call->arguments),
			default => null,
		};
	}//end invokeFileOrPimTool()

	/**
	 * Note tools and mail reads.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The acting user and arguments.
	 *
	 * @return array<string, mixed>|null The result, or null when $toolId is not one of these.
	 */
	private function invokeNoteOrMailTool(string $toolId, NativeToolCall $call): ?array {
		return match ($toolId) {
			AppIdentity::APP_ID . '.listNotes' => $this->writeService->listNotes(uid: $call->uid),
			// No agentId: a note is marked with a system tag, which cannot
			// carry per-agent data — attribution lives in the run trace.
			AppIdentity::APP_ID . '.createNote' => $this->writeService->createNote(uid: $call->uid, arguments: $call->arguments),
			AppIdentity::APP_ID . '.updateNote' => $this->writeService->updateNote(uid: $call->uid, arguments: $call->arguments),
			AppIdentity::APP_ID . '.createFile' => $this->writeService->createFile(uid: $call->uid, arguments: $call->arguments),
			AppIdentity::APP_ID . '.moveFile' => $this->writeService->moveFile(uid: $call->uid, arguments: $call->arguments),
			AppIdentity::APP_ID . '.listMailAccounts' => $this->mailReadService->listAccounts(uid: $call->uid),
			AppIdentity::APP_ID . '.listMailMessages' => $this->mailReadService->listMessages(uid: $call->uid, arguments: $call->arguments),
			AppIdentity::APP_ID . '.readMailMessage' => $this->mailReadService->readMessage(uid: $call->uid, arguments: $call->arguments),
			default => null,
		};
	}//end invokeNoteOrMailTool()

	/**
	 * Calendar and contact writes that record the authoring agent.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The acting user and arguments.
	 *
	 * @return array<string, mixed>|null The result, or null when $toolId is not one of these.
	 */
	private function invokeAttributedWriteTool(string $toolId, NativeToolCall $call): ?array {
		return match ($toolId) {
			AppIdentity::APP_ID . '.createCalendarEvent' => $this->writeService->createCalendarEvent(
				uid: $call->uid,
				arguments: $call->arguments,
				agentId: $call->agentId
			),
			AppIdentity::APP_ID . '.upsertContact' => $this->writeService->upsertContact(
				uid: $call->uid,
				arguments: $call->arguments,
				agentId: $call->agentId
			),
			default => null,
		};
	}//end invokeAttributedWriteTool()

	/**
	 * Deck, course recommendation, web research, delegation and tool listing.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The acting user and arguments.
	 *
	 * @return array<string, mixed>|null The result, or null when $toolId is not one of these.
	 */
	private function invokeLookupOrDelegationTool(string $toolId, NativeToolCall $call): ?array {
		return match ($toolId) {
			AppIdentity::APP_ID . '.listDeckBoards' => $this->listDeckBoards(),
			AppIdentity::APP_ID . '.recommendCourses' => $this->courseEngine->getOrRegenerate(learnerUid: $call->uid),
			AppIdentity::APP_ID . '.webSearch' => $this->webSearch(uid: $call->uid, query: $call->text(name: 'query')),
			AppIdentity::APP_ID . '.webFetch' => $this->webFetch(url: $call->text(name: 'url')),
			AppIdentity::APP_ID . '.delegateAgent' => $this->delegateAgent(arguments: $call->arguments),
			AppIdentity::APP_ID . '.delegateAgents' => $this->delegateAgents(arguments: $call->arguments),
			AppIdentity::APP_ID . '.askRemoteAgent' => $this->askRemoteAgent(
				remoteAgent: $call->text(name: 'remoteAgent'),
				task: $call->text(name: 'task')
			),
			AppIdentity::APP_ID . '.listAvailableTools' => $this->accessRequests->listAvailable(
				uid: $call->uid,
				agentId: $call->agentId,
				query: $call->text(name: 'query')
			),
			default => null,
		};
	}//end invokeLookupOrDelegationTool()

	/**
	 * The tool-access request and the internal-only searchTools fallback.
	 *
	 * @param string $toolId The namespaced tool id.
	 * @param NativeToolCall $call The acting user and arguments.
	 *
	 * @return array<string, mixed>|null The result, or null when $toolId is not one of these.
	 */
	private function invokeToolAccessTool(string $toolId, NativeToolCall $call): ?array {
		return match ($toolId) {
			AppIdentity::APP_ID . '.requestToolAccess' => $this->accessRequests->request(
				uid: $call->uid,
				agentId: $call->agentId,
				toolId: $call->text(name: 'toolId'),
				reason: $call->text(name: 'reason')
			),
			// Defensive fallback only — the Hermiq engine short-circuits this
			// call directly to ToolSearchService before it ever reaches the
			// facade (see class docblock). A caller that bypasses the engine
			// gets a clear error instead of a silent no-op.
			AppIdentity::APP_ID . '.searchTools' => $this->error(
				code: 'internal_only',
				message: 'hermiq.searchTools is handled internally by the Hermiq engine and is not invocable via the facade.'
			),
			// Oversight-ask-and-hold: the engine handles askPerson; outside a run there is nobody to ask.
			AppIdentity::APP_ID . '.askPerson' => $this->error(
				code: 'internal_only',
				message: 'hermiq.askPerson is handled internally by the Hermiq engine and is not invocable via the facade.'
			),
			default => null,
		};
	}//end invokeToolAccessTool()

	/**
	 * List files in the acting user's folder at $path (IDOR: user folder only).
	 *
	 * @param string $uid The acting user id.
	 * @param string $path The folder path relative to the user root.
	 *
	 * @return array<string, mixed> The listing, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-005
	 */
	private function listFiles(string $uid, string $path): array {
		$target = $this->listingTarget(userFolder: $this->rootFolder->getUserFolder($uid), path: $path);
		if (($target instanceof Folder) === false) {
			return $target;
		}

		$reportedPath = '/';
		if ($path !== '') {
			$reportedPath = $path;
		}

		return ['path' => $reportedPath, 'entries' => $this->folderEntries(folder: $target)];
	}//end listFiles()

	/**
	 * The folder a listing reads: the user's root for an empty path, else the folder
	 * at the path, or the error for a missing path or one that is not a folder.
	 *
	 * @param Folder $userFolder The acting user's folder.
	 * @param string $path The requested path.
	 *
	 * @return Folder|array<string, mixed> The folder, or an error envelope.
	 */
	private function listingTarget(Folder $userFolder, string $path): Folder|array {
		if (trim($path, '/') === '') {
			return $userFolder;
		}

		if ($userFolder->nodeExists($path) === false) {
			return $this->error(code: 'not_found', message: 'Path not found in your files.');
		}

		$node = $userFolder->get($path);
		if (($node instanceof Folder) === false) {
			return $this->error(code: 'not_a_folder', message: 'Path is not a folder.');
		}

		return $node;

	}//end listingTarget()

	/**
	 * Each entry of a folder with its name, type (file or folder) and size.
	 *
	 * @param Folder $folder The folder.
	 *
	 * @return array<int, array<string, mixed>> The entries.
	 */
	private function folderEntries(Folder $folder): array {
		$entries = [];
		foreach ($folder->getDirectoryListing() as $node) {
			$type = 'file';
			if (($node instanceof Folder) === true) {
				$type = 'folder';
			}

			$entries[] = [
				'name' => $node->getName(),
				'type' => $type,
				'size' => $node->getSize(),
			];
		}

		return $entries;

	}//end folderEntries()

	/**
	 * Read a text file from the acting user's folder (IDOR: user folder only; size-capped).
	 *
	 * @param string $uid The acting user id.
	 * @param string $path The file path relative to the user root.
	 *
	 * @return array<string, mixed> The content, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-005
	 */
	private function readFile(string $uid, string $path): array {
		if (trim($path, '/') === '') {
			return $this->error(code: 'invalid_argument', message: 'A file path is required.');
		}

		$userFolder = $this->rootFolder->getUserFolder($uid);
		if ($userFolder->nodeExists($path) === false) {
			return $this->error(code: 'not_found', message: 'File not found in your files.');
		}

		$node = $userFolder->get($path);
		if (($node instanceof File) === false) {
			return $this->error(code: 'not_a_file', message: 'Path is not a file.');
		}

		$content = (string)$node->getContent();
		$truncated = false;
		if (strlen($content) > self::MAX_READ_BYTES) {
			$content = substr($content, 0, self::MAX_READ_BYTES);
			$truncated = true;
		}

		return [
			'path' => $path,
			'content' => $content,
			'truncated' => $truncated,
		];

	}//end readFile()

	/**
	 * Search the acting user's address books (IDOR: IManager uses the user context).
	 *
	 * @param string $query The search term.
	 *
	 * @return array<string, mixed> The matches, or an error envelope.
	 */
	private function searchContacts(string $query): array {
		if (trim($query) === '') {
			return $this->error(code: 'invalid_argument', message: 'A search query is required.');
		}

		$matches = $this->contactsManager->search($query, ['FN', 'EMAIL'], ['limit' => 25]);

		$results = [];
		foreach ($matches as $contact) {
			$email = ($contact['EMAIL'] ?? '');
			if (is_array($email) === true) {
				$email = reset($email);
			}

			$results[] = [
				'name' => (string)($contact['FN'] ?? ''),
				'email' => (string)$email,
			];
		}

		return ['query' => $query, 'results' => $results];
	}//end searchContacts()

	/**
	 * List upcoming events from the acting user's calendars (IDOR: user's principal).
	 *
	 * @param string $uid The acting user id.
	 * @param int $days The look-ahead window in days.
	 *
	 * @return array<string, mixed> The events, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-006
	 */
	private function listCalendarEvents(string $uid, int $days): array {
		$window = max(1, min(90, $days));
		$principal = 'principals/users/' . $uid;
		$calendars = $this->calendarManager->getCalendarsForPrincipal($principal);

		$start = new DateTimeImmutable();
		$range = ['timerange' => ['start' => $start, 'end' => $start->add(new DateInterval('P' . $window . 'D'))]];

		$events = [];
		foreach ($calendars as $calendar) {
			foreach ($calendar->search('', [], $range, 50) as $event) {
				$object = ($event['objects'][0] ?? []);
				$events[] = [
					'calendar' => $calendar->getDisplayName(),
					'summary' => (string)($object['SUMMARY'][0] ?? ''),
					'start' => $this->eventStart(value: ($object['DTSTART'][0] ?? null)),
				];
			}
		}

		return ['windowDays' => $window, 'events' => $events];
	}//end listCalendarEvents()

	/**
	 * An event's start as ISO 8601, or '' when it has none.
	 *
	 * CalDAV search returns a once-only property as ONE `[value, parameters]` pair
	 * (CalDavBackend::transformSearchData()), and a date-time value as a
	 * DateTimeInterface, so the value is index 0, not `[0][0]`.
	 *
	 * @param mixed $value The DTSTART value from the search result.
	 *
	 * @return string The start, or ''.
	 */
	private function eventStart(mixed $value): string {
		if ($value instanceof DateTimeInterface) {
			return $value->format(DateTimeInterface::ATOM);
		}

		return '';
	}//end eventStart()

	/**
	 * Send an email from the acting user (IDOR: From is the caller's own identity).
	 *
	 * @param \OCP\IUser $user The acting user.
	 * @param array<string, mixed> $arguments The tool arguments (to, subject, body).
	 *
	 * @return array<string, mixed> The send result, or an error envelope.
	 */
	private function sendMail(\OCP\IUser $user, array $arguments): array {
		$mail = $this->requestedMail(arguments: $arguments);
		$refusal = $this->mailRefusal(mail: $mail);
		if ($refusal !== null) {
			return $refusal;
		}

		$mail['from'] = (string)$user->getEMailAddress();
		if ($mail['from'] === '') {
			return $this->error(code: 'no_sender', message: 'Your account has no email address to send from.');
		}

		return $this->deliverMail(mail: $mail, senderName: $user->getDisplayName());
	}//end sendMail()

	/**
	 * The mail the tool call asks for: a trimmed recipient, the subject and the body.
	 *
	 * @param array<string, mixed> $arguments The tool arguments.
	 *
	 * @return array{to: string, subject: string, body: string} The requested mail.
	 */
	private function requestedMail(array $arguments): array {
		return [
			'to' => trim((string)($arguments['to'] ?? '')),
			'subject' => (string)($arguments['subject'] ?? ''),
			'body' => (string)($arguments['body'] ?? ''),
		];

	}//end requestedMail()

	/**
	 * Refuse a mail without a recipient, subject or body, or to an invalid address.
	 *
	 * @param array{to: string, subject: string, body: string} $mail The requested mail.
	 *
	 * @return array<string, mixed>|null The error envelope, or null when the mail may be sent.
	 */
	private function mailRefusal(array $mail): ?array {
		if (in_array('', [$mail['to'], $mail['subject'], $mail['body']], true) === true) {
			return $this->error(code: 'invalid_argument', message: 'to, subject and body are all required.');
		}

		if ($this->mailer->validateMailAddress($mail['to']) === false) {
			return $this->error(code: 'invalid_argument', message: 'The recipient address is not a valid email.');
		}

		return null;

	}//end mailRefusal()

	/**
	 * Compose and send a plain-text mail from the acting user.
	 *
	 * @param array{to: string, subject: string, body: string, from: string} $mail The mail.
	 * @param string $senderName The sender's display name.
	 *
	 * @return array{sent: bool, failedRecipients: array<int, string>} The send outcome.
	 */
	private function deliverMail(array $mail, string $senderName): array {
		$message = $this->mailer->createMessage();
		$message->setFrom([$mail['from'] => $senderName]);
		$message->setTo([$mail['to']]);
		$message->setSubject($mail['subject']);
		$message->setPlainBody($mail['body']);

		$failed = $this->mailer->send($message);

		return ['sent' => ($failed === []), 'failedRecipients' => $failed];

	}//end deliverMail()

	/**
	 * List the acting user's Deck boards (lazy dependency; error when Deck is absent).
	 *
	 * @return array<string, mixed> The boards, or an error envelope.
	 */
	private function listDeckBoards(): array {
		if ($this->appManager->isEnabledForUser('deck') === false) {
			return $this->error(code: 'deck_unavailable', message: 'The Deck app is not installed or enabled.');
		}

		try {
			// Resolve Deck's BoardService lazily so the class is never a hard dependency.
			$boardService = $this->container->get('OCA\\Deck\\Service\\BoardService');
			$boards = $boardService->findAll();
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq Deck board listing failed: ' . $e->getMessage(), ['exception' => $e]);
			return $this->error(code: 'deck_unavailable', message: 'Could not read Deck boards.');
		}

		return ['boards' => $this->boardTitles(boards: $boards)];
	}//end listDeckBoards()

	/**
	 * The scalar titles of the readable boards, in order.
	 *
	 * @param iterable<mixed> $boards The boards Deck returned.
	 *
	 * @return array<int, array{title: string}> The titles.
	 */
	private function boardTitles(iterable $boards): array {
		$results = [];
		foreach ($boards as $board) {
			$title = $this->boardTitle(board: $board);
			if ($title !== null) {
				$results[] = ['title' => $title];
			}
		}

		return $results;

	}//end boardTitles()

	/**
	 * Whether a value is a Deck board entity carrying a title.
	 *
	 * @param mixed $board One board.
	 *
	 * @return bool True for a board with a title.
	 */
	private function isDeckBoard(mixed $board): bool {
		return is_object($board) === true && property_exists($board, 'title') === true;

	}//end isDeckBoard()

	/**
	 * One board's title; a board that is not a Deck entity, cannot be read, or has a
	 * non-scalar title yields none.
	 *
	 * @param mixed $board One board.
	 *
	 * @return string|null The title, or null.
	 */
	private function boardTitle(mixed $board): ?string {
		// 🔴 Was `method_exists($board, 'getTitle')`, which is false for every getter
		// reached through `Entity::__call()`, so this listed NOTHING for its whole
		// life. `property_exists()` is what `Entity::getter()` itself consults;
		// `is_callable()` would only invert the silence. See DeckBoardMagicAccessorTest.
		if ($this->isDeckBoard(board: $board) === false) {
			return null;
		}

		try {
			// Dynamic because it IS dynamic — `__call()` materialises the method.
			$title = call_user_func([$board, 'getTitle']);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq skipped an unreadable Deck board: ' . $e->getMessage());
			return null;
		}

		if (is_scalar($title) === true) {
			return (string)$title;
		}

		return null;

	}//end boardTitle()

	/**
	 * Search the configured web-research backend (web-research-tool). The acting
	 * user id is forwarded to `WebSearchClient` for the credential broker's
	 * sessionless-caller path (scheduled/background runs have no session).
	 *
	 * @param string $uid The acting user id.
	 * @param string $query The search query.
	 *
	 * @return array<string, mixed> The result, or an error envelope.
	 *
	 * @spec openspec/specs/web-research-tool/spec.md#requirement-pluggable-admin-configured-search-backend
	 */
	private function webSearch(string $uid, string $query): array {
		if (trim($query) === '') {
			return $this->error(code: 'invalid_argument', message: 'A search query is required.');
		}

		return $this->webSearchClient->search(query: $query, actingUserId: $uid);
	}//end webSearch()

	/**
	 * Fetch a URL via `WebFetchService` (web-research-tool). The URL is untrusted by
	 * construction — the SSRF/allowlist/denylist guard runs inside the service before
	 * any request is issued.
	 *
	 * @param string $url The URL to fetch.
	 *
	 * @return array<string, mixed> The result, or an error envelope.
	 *
	 * @spec openspec/specs/web-research-tool/spec.md#requirement-webfetch-extracts-readable-text-with-a-content-type-gate
	 */
	private function webFetch(string $url): array {
		if (trim($url) === '') {
			return $this->error(code: 'invalid_argument', message: 'A URL is required.');
		}

		return $this->webFetchService->fetch(url: $url);
	}//end webFetch()

	/**
	 * Delegate a bounded sub-task to another agent (sub-agent-delegation).
	 * Validates the tool's own input shape, then forwards to
	 * `DelegationService::delegate()` — every governance gate (self/cycle,
	 * allowlist, depth/fan-out, organisation, model-policy, kill-switch,
	 * budget, approval) lives there, never here.
	 *
	 * @param array<string, mixed> $arguments The tool arguments (`targetAgentId`, `task`,
	 *                                        plus the run-injected `agentId` — see
	 *                                        `Engine\FacadeToolInvoker::withAgentId()`).
	 *
	 * @return array<string, mixed> The result, or an error envelope.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-a-delegated-sub-agent-runs-in-an-isolated-conversation
	 */
	private function delegateAgent(array $arguments): array {
		$callerAgentId = trim((string)($arguments['agentId'] ?? ''));
		if ($callerAgentId === '') {
			return (new ToolErrorEnvelope())->noAgentContext();
		}

		$targetAgentId = trim((string)($arguments['targetAgentId'] ?? ''));
		if ($targetAgentId === '') {
			return $this->error(code: 'invalid_argument', message: 'targetAgentId is required.');
		}

		$task = trim((string)($arguments['task'] ?? ''));
		if ($task === '') {
			return $this->error(code: 'invalid_argument', message: 'A non-empty task is required.');
		}

		return $this->delegationService->delegate(callerAgentId: $callerAgentId, targetAgentId: $targetAgentId, task: $task);
	}//end delegateAgent()

	/**
	 * Delegate several independent parts to sub-agents in one call
	 * (delegation-runs-in-parallel). Checks the tool's own input shape, then
	 * forwards to `DelegationService::delegateMany()`, where every gate lives.
	 *
	 * @param array<string, mixed> $arguments The tool arguments (`parts`, plus the
	 *                                        run-injected `agentId`).
	 *
	 * @return array<string, mixed> One result per part, or an error envelope.
	 *
	 * @spec openspec/changes/delegation-runs-in-parallel/specs/sub-agent-delegation/spec.md#requirement-several-parts-of-one-task-run-on-sub-agents-at-the-same-time-req-dlgpar-001
	 */
	private function delegateAgents(array $arguments): array {
		$callerAgentId = trim((string)($arguments['agentId'] ?? ''));
		if ($callerAgentId === '') {
			return (new ToolErrorEnvelope())->noAgentContext();
		}

		$parts = ($arguments['parts'] ?? null);
		if (is_array($parts) === false || $parts === [] || array_is_list($parts) === false) {
			return $this->error(code: 'invalid_argument', message: 'parts must be a non-empty list of {targetAgentId, task}.');
		}

		return $this->delegationService->delegateMany(callerAgentId: $callerAgentId, parts: $parts);
	}//end delegateAgents()

	/**
	 * Ask a remote agent (flows-hand-off-and-wait); a task still working comes back as a handoff.
	 *
	 * @param string $remoteAgent The remote agent's handle.
	 * @param string $task        The task.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-asking-a-remote-agent-is-a-default-denied-external-tool-req-a2a-002
	 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
	 */
	private function askRemoteAgent(string $remoteAgent, string $task): array {
		$remoteTasks = $this->handoffTools?->remoteTasks;
		if ($remoteTasks === null) {
			return ['error' => 'remote_agent_unavailable', 'message' => 'Remote agents are not available on this instance.'];
		}

		return $remoteTasks->ask(remoteAgent: $remoteAgent, task: $task);
	}//end askRemoteAgent()

	/**
	 * Build a structured error envelope (invokeTool never throws).
	 *
	 * @param string $code The machine error code.
	 * @param string $message The human-readable message.
	 *
	 * @return array<string, mixed> The error envelope.
	 */
	private function error(string $code, string $message): array {
		return ['error' => ['code' => $code, 'message' => $message]];
	}//end error()
}//end class
