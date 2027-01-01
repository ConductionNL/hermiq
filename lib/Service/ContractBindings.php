<?php

/**
 * Bindings of the Kernel contracts to their Service implementations
 *
 * @category  Service
 * @package   OCA\Hermiq\Service
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/hermiq
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#task-1-2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\Contracts\ActingUserScopeInterface;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ActionMatrixInterface;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentArtefactMarkerInterface;
use OCA\Hermiq\Kernel\Contracts\AgentAvailabilityServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentCatalogInterface;
use OCA\Hermiq\Kernel\Contracts\AgentContextBuilderInterface;
use OCA\Hermiq\Kernel\Contracts\AgentDraftServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentGitServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentObjectMatcherInterface;
use OCA\Hermiq\Kernel\Contracts\AgentTemplateServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentVersionServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AiFeatureBindingServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AiFeatureServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AiLabelStatsServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AiOversightAccessInterface;
use OCA\Hermiq\Kernel\Contracts\AiOversightServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AlgoritmekaderMapperInterface;
use OCA\Hermiq\Kernel\Contracts\AnalyticsServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AnswerProvenanceWriterInterface;
use OCA\Hermiq\Kernel\Contracts\AppAssistantServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ApprovalServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ApprovalTaskBridgeInterface;
use OCA\Hermiq\Kernel\Contracts\ApprovalVerdictServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AppTemplateOffersInterface;
use OCA\Hermiq\Kernel\Contracts\AssistantPromptLibraryInterface;
use OCA\Hermiq\Kernel\Contracts\AssistantServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AsyncStageDispatchServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AttachmentStoreInterface;
use OCA\Hermiq\Kernel\Contracts\BudgetHardCapInterface;
use OCA\Hermiq\Kernel\Contracts\BudgetServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ComplianceServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ComputerUseServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ConnectionReporterInterface;
use OCA\Hermiq\Kernel\Contracts\ContextAgentInteractionServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ConversationTitleWriterInterface;
use OCA\Hermiq\Kernel\Contracts\SessionForkServiceInterface;
use OCA\Hermiq\Kernel\Contracts\TraceExportDeliveryInterface;
use OCA\Hermiq\Kernel\Contracts\CourseRecommendationEngineInterface;
use OCA\Hermiq\Kernel\Contracts\DelegationServiceInterface;
use OCA\Hermiq\Kernel\Contracts\DemoDataServiceInterface;
use OCA\Hermiq\Kernel\Contracts\DocumentFeatureRunInterface;
use OCA\Hermiq\Kernel\Contracts\EffectiveModelPolicyInterface;
use OCA\Hermiq\Kernel\Contracts\EngineInterface;
use OCA\Hermiq\Kernel\Contracts\EvalRunServiceInterface;
use OCA\Hermiq\Kernel\Contracts\FlowAgentRunServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ForgeEgressPolicyInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplateCatalogServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GitHubTemplatePushServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GoalServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GovernedMcpEndpointInterface;
use OCA\Hermiq\Kernel\Contracts\GrantWaiverAuditInterface;
use OCA\Hermiq\Kernel\Contracts\GraphExtractionServiceInterface;
use OCA\Hermiq\Kernel\Contracts\GraphToolsInterface;
use OCA\Hermiq\Kernel\Contracts\GuardrailPolicyServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ImageGenerationServiceInterface;
use OCA\Hermiq\Kernel\Contracts\InstructionVariablesServiceInterface;
use OCA\Hermiq\Kernel\Contracts\IntakeServiceInterface;
use OCA\Hermiq\Kernel\Contracts\IntakeSettingsInterface;
use OCA\Hermiq\Kernel\Contracts\FormFillEngineInterface;
use OCA\Hermiq\Kernel\Contracts\LessonAuthoringEngineInterface;
use OCA\Hermiq\Kernel\Contracts\LiteracyCourseInterface;
use OCA\Hermiq\Kernel\Contracts\LiteracyReportInterface;
use OCA\Hermiq\Kernel\Contracts\LiteracyRequirementInterface;
use OCA\Hermiq\Kernel\Contracts\LlmSettingsHandlerInterface;
use OCA\Hermiq\Kernel\Contracts\MailReadServiceInterface;
use OCA\Hermiq\Kernel\Contracts\MemoryServiceInterface;
use OCA\Hermiq\Kernel\Contracts\MessageHistoryHandlerInterface;
use OCA\Hermiq\Kernel\Contracts\MessageTranslationEngineInterface;
use OCA\Hermiq\Kernel\Contracts\ModelCapabilityRegistryInterface;
use OCA\Hermiq\Kernel\Contracts\NcNativeWriteServiceInterface;
use OCA\Hermiq\Kernel\Contracts\OrganisationControlServiceInterface;
use OCA\Hermiq\Kernel\Contracts\OrganisationModelPolicyServiceInterface;
use OCA\Hermiq\Kernel\Contracts\OrganisationOpsServiceInterface;
use OCA\Hermiq\Kernel\Contracts\OutsideAgentGatewayInterface;
use OCA\Hermiq\Kernel\Contracts\OutsideToolSurfaceInterface;
use OCA\Hermiq\Kernel\Contracts\ProviderDataUseRegistryInterface;
use OCA\Hermiq\Kernel\Contracts\ProviderFactoryInterface;
use OCA\Hermiq\Kernel\Contracts\ProviderResidencyRegistryInterface;
use OCA\Hermiq\Kernel\Contracts\PublicationGatewayInterface;
use OCA\Hermiq\Kernel\Contracts\RecordSummaryServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ReportSimilarityServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ReportSimilaritySettingsInterface;
use OCA\Hermiq\Kernel\Contracts\ValidatedTagSettingsInterface;
use OCA\Hermiq\Kernel\Contracts\RunHistoryServiceInterface;
use OCA\Hermiq\Kernel\Contracts\RunRetentionCleanerInterface;
use OCA\Hermiq\Kernel\Contracts\RunRetentionPolicyInterface;
use OCA\Hermiq\Kernel\Contracts\RunStepBusInterface;
use OCA\Hermiq\Kernel\Contracts\RunTokenServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleFlowBridgeInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleWebhookSecretServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SeedFreshnessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ServerSideWorkspaceProviderInterface;
use OCA\Hermiq\Kernel\Contracts\SessionParticipantServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SessionPendingApprovalsInterface;
use OCA\Hermiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillBundleInstallerInterface;
use OCA\Hermiq\Kernel\Contracts\SkillBundleSerializerInterface;
use OCA\Hermiq\Kernel\Contracts\SkillConsolidationServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillLearningsCaptureServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillLearningsPromotionServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMarketplaceServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMergeServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMaturityServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillVersionServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SpeechClientInterface;
use OCA\Hermiq\Kernel\Contracts\StageDispatchServiceInterface;
use OCA\Hermiq\Kernel\Contracts\TalkAgentBindingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkApprovalBindingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkBotInstallerInterface;
use OCA\Hermiq\Kernel\Contracts\TalkBridgeStatusInterface;
use OCA\Hermiq\Kernel\Contracts\TalkMentionMatcherInterface;
use OCA\Hermiq\Kernel\Contracts\TalkRoomBindingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkRoomGroupingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkSessionRoomInterface;
use OCA\Hermiq\Kernel\Contracts\TalkTurnDispatcherInterface;
use OCA\Hermiq\Kernel\Contracts\TalkTurnMirrorInterface;
use OCA\Hermiq\Kernel\Contracts\TalkTurnServiceInterface;
use OCA\Hermiq\Kernel\Contracts\TaskWriteServiceInterface;
use OCA\Hermiq\Kernel\Contracts\TalkMessageToolInterface;
use OCA\Hermiq\Service\Engine\AnswerProvenanceWriter;
use OCA\Hermiq\Service\NcNative\AgentArtefactMarker;
use OCA\Hermiq\Service\NcNative\TalkMessageTool;
use OCA\Hermiq\Kernel\Contracts\ToolAccessRequestServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ToolLoopInterface;
use OCA\Hermiq\Kernel\Contracts\ToolSearchServiceInterface;
use OCA\Hermiq\Kernel\Contracts\WebFetchServiceInterface;
use OCA\Hermiq\Kernel\Contracts\WebhookAgentRunServiceInterface;
use OCA\Hermiq\Kernel\Contracts\WebhookSecretServiceInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchEgressGuardInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchSettingsHandlerInterface;
use OCA\Hermiq\Kernel\Contracts\WebSearchClientInterface;
use OCA\Hermiq\Service\Agent\AgentAvailabilityService;
use OCA\Hermiq\Service\Agent\AgentContextBuilder;
use OCA\Hermiq\Service\Agent\AgentDraftService;
use OCA\Hermiq\Service\Agent\AgentGitService;
use OCA\Hermiq\Service\Agent\AgentObjectMatcher;
use OCA\Hermiq\Service\Agent\AppAssistantService;
use OCA\Hermiq\Service\Agent\GrantWaiverAudit;
use OCA\Hermiq\Service\Agent\InstructionVariablesService;
use OCA\Hermiq\Service\Agent\PreferredAgentsFirst;
use OCA\Hermiq\Service\AiFeature\AiFeatureBindingService;
use OCA\Hermiq\Service\AiFeature\DocumentFeatureRun;
use OCA\Hermiq\Service\AiFeature\ProviderDataUseRegistry;
use OCA\Hermiq\Service\AiFeature\ProviderResidencyRegistry;
use OCA\Hermiq\Service\AiFeature\RunRetentionCleaner;
use OCA\Hermiq\Service\AiFeature\RunRetentionPolicy;
use OCA\Hermiq\Service\Approval\ApprovalTaskBridge;
use OCA\Hermiq\Service\Approval\ApprovalVerdictService;
use OCA\Hermiq\Service\Assistant\AssistantPromptLibrary;
use OCA\Hermiq\Service\Assistant\AssistantService;
use OCA\Hermiq\Service\Assistant\RecordSummaryService;
use OCA\Hermiq\Service\Chat\AttachmentStore;
use OCA\Hermiq\Service\Chat\ImageGenerationService;
use OCA\Hermiq\Service\Chat\SessionPendingApprovals;
use OCA\Hermiq\Service\ComputerUse\ComputerUseService;
use OCA\Hermiq\Service\Connection\ConnectionReporter;
use OCA\Hermiq\Service\Engine\ConversationTitleWriter;
use OCA\Hermiq\Service\TraceExport\TraceExportDelivery;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Engine\MessageHistoryHandler;
use OCA\Hermiq\Service\Engine\RunStepBus;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Graph\ActingUserScope;
use OCA\Hermiq\Service\Graph\GraphExtractionService;
use OCA\Hermiq\Service\Graph\GraphTools;
use OCA\Hermiq\Service\Intake\IntakeService;
use OCA\Hermiq\Service\Intake\IntakeSettings;
use OCA\Hermiq\Service\Literacy\LiteracyCourse;
use OCA\Hermiq\Service\Literacy\EngineFigures;
use OCA\Hermiq\Service\Literacy\LiteracyRequirement;
use OCA\Hermiq\Service\Llm\GovernedMcpEndpoint;
use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use OCA\Hermiq\Service\Llm\ModelCapabilityRegistry;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\Llm\RunTokenService;
use OCA\Hermiq\Service\NcNative\MailReadService;
use OCA\Hermiq\Service\NcNative\NcNativeWriteService;
use OCA\Hermiq\Service\NcNative\TaskWriteService;
use OCA\Hermiq\Service\OutsideAgent\OutsideAgentGateway;
use OCA\Hermiq\Service\OutsideAgent\OutsideToolSurface;
use OCA\Hermiq\Service\ReportSimilarity\ReportSimilarityService;
use OCA\Hermiq\Service\ReportSimilarity\ReportSimilaritySettings;
use OCA\Hermiq\Service\RetrievalScope\ValidatedTagSettings;
use OCA\Hermiq\Service\Schedule\ScheduleFlowBridge;
use OCA\Hermiq\Service\Speech\SpeechClient;
use OCA\Hermiq\Service\Talk\TalkAgentBinding;
use OCA\Hermiq\Service\Talk\TalkApprovalBinding;
use OCA\Hermiq\Service\Talk\TalkBotInstaller;
use OCA\Hermiq\Service\Talk\TalkBridgeStatus;
use OCA\Hermiq\Service\Talk\TalkMentionMatcher;
use OCA\Hermiq\Service\Talk\TalkRoomBinding;
use OCA\Hermiq\Service\Talk\TalkRoomGrouping;
use OCA\Hermiq\Service\Talk\TalkSessionRoom;
use OCA\Hermiq\Service\Talk\TalkTurnDispatcher;
use OCA\Hermiq\Service\Talk\TalkTurnMirror;
use OCA\Hermiq\Service\Talk\TalkTurnService;
use OCA\Hermiq\Service\WebResearch\WebFetchService;
use OCA\Hermiq\Service\WebResearch\WebResearchEgressGuard;
use OCA\Hermiq\Service\WebResearch\WebResearchSettingsHandler;
use OCA\Hermiq\Service\WebResearch\WebSearchClient;
use OCA\Hermiq\Service\Workspace\ForgeEgressPolicy;
use OCA\Hermiq\Service\Workspace\ServerSideWorkspaceProvider;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCA\Hermiq\Kernel\Contracts\KnowledgeBaseServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SourceSharingInspectorInterface;
use OCA\Hermiq\Service\KnowledgeBase\KnowledgeBaseService;
use OCA\Hermiq\Service\KnowledgeBase\SourceSharingInspector;

/**
 * Nextcloud autowires concrete classes but not interfaces, so every contract
 * in OCA\Hermiq\Kernel\Contracts that a caller type-hints needs an alias to
 * the class that implements it. An alias resolves to the same shared instance
 * as the implementation itself.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/hermiq
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#task-1-2
 */
final class ContractBindings {

	/**
	 * Every contract and the implementation it is aliased to, in registration order.
	 *
	 * @var array<class-string, class-string>
	 */
	private const ALIASES = [
		ActingUserScopeInterface::class => ActingUserScope::class,
		ActionAuthServiceInterface::class => ActionAuthService::class,
		ActionMatrixInterface::class => ActionMatrix::class,
		AgentAccessServiceInterface::class => AgentAccessService::class,
		AgentAvailabilityServiceInterface::class => AgentAvailabilityService::class,
		AgentCatalogInterface::class => PreferredAgentsFirst::class,
		AgentContextBuilderInterface::class => AgentContextBuilder::class,
		AgentDraftServiceInterface::class => AgentDraftService::class,
		KnowledgeBaseServiceInterface::class => KnowledgeBaseService::class,
		SourceSharingInspectorInterface::class => SourceSharingInspector::class,
		AgentGitServiceInterface::class => AgentGitService::class,
		AgentObjectMatcherInterface::class => AgentObjectMatcher::class,
		AgentTemplateServiceInterface::class => AgentTemplateService::class,
		AgentVersionServiceInterface::class => AgentVersionService::class,
		AiFeatureBindingServiceInterface::class => AiFeatureBindingService::class,
		AiFeatureServiceInterface::class => AiFeatureService::class,
		AiOversightAccessInterface::class => AiOversightAccess::class,
		AiOversightServiceInterface::class => AiOversightService::class,
		AlgoritmekaderMapperInterface::class => AlgoritmekaderMapper::class,
		AnalyticsServiceInterface::class => AnalyticsService::class,
		AppAssistantServiceInterface::class => AppAssistantService::class,
		AppTemplateOffersInterface::class => AppTemplateOffers::class,
		ApprovalServiceInterface::class => ApprovalService::class,
		ApprovalTaskBridgeInterface::class => ApprovalTaskBridge::class,
		ApprovalVerdictServiceInterface::class => ApprovalVerdictService::class,
		AssistantPromptLibraryInterface::class => AssistantPromptLibrary::class,
		AssistantServiceInterface::class => AssistantService::class,
		AsyncStageDispatchServiceInterface::class => AsyncStageDispatchService::class,
		AttachmentStoreInterface::class => AttachmentStore::class,
		BudgetServiceInterface::class => BudgetService::class,
		ComplianceServiceInterface::class => ComplianceService::class,
		ComputerUseServiceInterface::class => ComputerUseService::class,
		ConnectionReporterInterface::class => ConnectionReporter::class,
		ContextAgentInteractionServiceInterface::class => ContextAgentInteractionService::class,
		ConversationTitleWriterInterface::class => ConversationTitleWriter::class,
		TraceExportDeliveryInterface::class => TraceExportDelivery::class,
		CourseRecommendationEngineInterface::class => CourseRecommendationEngine::class,
		DelegationServiceInterface::class => DelegationService::class,
		DemoDataServiceInterface::class => DemoDataService::class,
		DocumentFeatureRunInterface::class => DocumentFeatureRun::class,
		EffectiveModelPolicyInterface::class => EffectiveModelPolicy::class,
		EngineInterface::class => Engine::class,
		EvalRunServiceInterface::class => EvalRunService::class,
		FlowAgentRunServiceInterface::class => FlowAgentRunService::class,
		ForgeEgressPolicyInterface::class => ForgeEgressPolicy::class,
		GitHubTemplateCatalogServiceInterface::class => FederatedStoreCatalog::class,
		GitHubTemplatePushServiceInterface::class => FederatedStorePublisher::class,
		GoalServiceInterface::class => GoalService::class,
		GovernedMcpEndpointInterface::class => GovernedMcpEndpoint::class,
		GrantWaiverAuditInterface::class => GrantWaiverAudit::class,
		GraphExtractionServiceInterface::class => GraphExtractionService::class,
		GraphToolsInterface::class => GraphTools::class,
		GuardrailPolicyServiceInterface::class => GuardrailPolicyService::class,
		ImageGenerationServiceInterface::class => ImageGenerationService::class,
		InstructionVariablesServiceInterface::class => InstructionVariablesService::class,
		IntakeServiceInterface::class => IntakeService::class,
		IntakeSettingsInterface::class => IntakeSettings::class,
		FormFillEngineInterface::class => FormFillEngine::class,
		LessonAuthoringEngineInterface::class => LessonAuthoringEngine::class,
		LiteracyCourseInterface::class => LiteracyCourse::class,
		LiteracyReportInterface::class => EngineFigures::class,
		LiteracyRequirementInterface::class => LiteracyRequirement::class,
		LlmSettingsHandlerInterface::class => LlmSettingsHandler::class,
		MailReadServiceInterface::class => MailReadService::class,
		MemoryServiceInterface::class => MemoryService::class,
		MessageHistoryHandlerInterface::class => MessageHistoryHandler::class,
		MessageTranslationEngineInterface::class => MessageTranslationEngine::class,
		ModelCapabilityRegistryInterface::class => ModelCapabilityRegistry::class,
		NcNativeWriteServiceInterface::class => NcNativeWriteService::class,
		OrganisationControlServiceInterface::class => OrganisationControlService::class,
		OrganisationModelPolicyServiceInterface::class => OrganisationModelPolicyService::class,
		OrganisationOpsServiceInterface::class => OrganisationOpsService::class,
		OutsideAgentGatewayInterface::class => OutsideAgentGateway::class,
		OutsideToolSurfaceInterface::class => OutsideToolSurface::class,
		ProviderDataUseRegistryInterface::class => ProviderDataUseRegistry::class,
		ProviderFactoryInterface::class => ProviderFactory::class,
		ProviderResidencyRegistryInterface::class => ProviderResidencyRegistry::class,
		PublicationGatewayInterface::class => PublicationGateway::class,
		RecordSummaryServiceInterface::class => RecordSummaryService::class,
		ReportSimilarityServiceInterface::class => ReportSimilarityService::class,
		ReportSimilaritySettingsInterface::class => ReportSimilaritySettings::class,
		RunHistoryServiceInterface::class => RunHistoryService::class,
		RunRetentionCleanerInterface::class => RunRetentionCleaner::class,
		RunRetentionPolicyInterface::class => RunRetentionPolicy::class,
		RunStepBusInterface::class => RunStepBus::class,
		RunTokenServiceInterface::class => RunTokenService::class,
		ScheduleFlowBridgeInterface::class => ScheduleFlowBridge::class,
		ScheduleServiceInterface::class => ScheduleService::class,
		ScheduleWebhookSecretServiceInterface::class => ScheduleWebhookSecretService::class,
		SeedCustodyServiceInterface::class => SeedCustodyService::class,
		SeedFreshnessServiceInterface::class => SeedFreshnessService::class,
		ServerSideWorkspaceProviderInterface::class => ServerSideWorkspaceProvider::class,
		SessionParticipantServiceInterface::class => SessionParticipantService::class,
		SessionShareServiceInterface::class => SessionShareService::class,
		SessionPendingApprovalsInterface::class => SessionPendingApprovals::class,
		SettingsServiceInterface::class => SettingsService::class,
		SkillBundleInstallerInterface::class => SkillBundleInstaller::class,
		SkillBundleSerializerInterface::class => SkillBundleSerializer::class,
		SkillConsolidationServiceInterface::class => SkillConsolidationService::class,
		SkillLearningsCaptureServiceInterface::class => SkillLearningsCaptureService::class,
		SkillLearningsPromotionServiceInterface::class => SkillLearningsPromotionService::class,
		SkillMarketplaceServiceInterface::class => SkillMarketplaceService::class,
		SkillMergeServiceInterface::class => SkillMergeService::class,
		SkillMaturityServiceInterface::class => SkillMaturityService::class,
		SkillServiceInterface::class => SkillService::class,
		SkillVersionServiceInterface::class => SkillVersionService::class,
		SpeechClientInterface::class => SpeechClient::class,
		StageDispatchServiceInterface::class => StageDispatchService::class,
		TalkAgentBindingInterface::class => TalkAgentBinding::class,
		TalkApprovalBindingInterface::class => TalkApprovalBinding::class,
		TalkBotInstallerInterface::class => TalkBotInstaller::class,
		TalkBridgeStatusInterface::class => TalkBridgeStatus::class,
		TalkMentionMatcherInterface::class => TalkMentionMatcher::class,
		TalkRoomBindingInterface::class => TalkRoomBinding::class,
		TalkRoomGroupingInterface::class => TalkRoomGrouping::class,
		TalkSessionRoomInterface::class => TalkSessionRoom::class,
		TalkTurnDispatcherInterface::class => TalkTurnDispatcher::class,
		TalkTurnMirrorInterface::class => TalkTurnMirror::class,
		TalkTurnServiceInterface::class => TalkTurnService::class,
		TaskWriteServiceInterface::class => TaskWriteService::class,
		TalkMessageToolInterface::class => TalkMessageTool::class,
		ToolAccessRequestServiceInterface::class => ToolAccessRequestService::class,
		ToolLoopInterface::class => ToolLoop::class,
		ToolSearchServiceInterface::class => ToolSearchService::class,
		ValidatedTagSettingsInterface::class => ValidatedTagSettings::class,
		WebFetchServiceInterface::class => WebFetchService::class,
		WebResearchEgressGuardInterface::class => WebResearchEgressGuard::class,
		WebResearchSettingsHandlerInterface::class => WebResearchSettingsHandler::class,
		WebSearchClientInterface::class => WebSearchClient::class,
		WebhookAgentRunServiceInterface::class => WebhookAgentRunService::class,
		WebhookSecretServiceInterface::class => WebhookSecretService::class,
		BudgetHardCapInterface::class => BudgetService::class,
		AnswerProvenanceWriterInterface::class => AnswerProvenanceWriter::class,
		SessionForkServiceInterface::class => SessionForkService::class,
		AgentArtefactMarkerInterface::class => AgentArtefactMarker::class,
		AiLabelStatsServiceInterface::class => AiLabelStatsService::class,
	];

	/**
	 * Alias every contract to its implementation.
	 *
	 * @param IRegistrationContext $context Registration context
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#task-1-2
	 */
	public function register(IRegistrationContext $context): void {
		foreach (self::ALIASES as $contract => $implementation) {
			$context->registerServiceAlias($contract, $implementation);
		}
	}//end register()
}//end class
