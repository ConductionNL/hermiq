<?php

/**
 * Unit tests for AgentModelPolicyGuardListener.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-create-and-configure-an-agent-mvp
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Kernel\Contracts\AgentObjectMatcherInterface;
use OCA\Hermiq\Listener\AgentFieldChanges;
use OCA\Hermiq\Listener\AgentModelPolicyGuardListener;
use OCA\Hermiq\Service\Agent\ReferenceModelSettings;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An agent save naming a provider and model outside the policy is refused and the stored
 * configuration is left as it was; in-policy, unchanged and unrelated writes pass.
 */
#[CoversClass(AgentModelPolicyGuardListener::class)]
#[UsesClass(ReferenceModelSettings::class)]
#[UsesClass(AgentFieldChanges::class)]
final class AgentModelPolicyGuardListenerTest extends TestCase {

	/**
	 * The (organisation, provider, model) triples the policy was asked about, in order.
	 *
	 * @var array<int, array<int, string>>
	 */
	private array $asked = [];

	/**
	 * The guard over a policy allowing only ollama; alice's active organisation is org-1.
	 *
	 * @return AgentModelPolicyGuardListener
	 */
	private function guard(): AgentModelPolicyGuardListener {
		$agents = $this->createMock(originalClassName: AgentObjectMatcherInterface::class);
		$agents->method('isAgent')->willReturnCallback(static fn (ObjectEntity $o): bool => (string)$o->getSchema() === 'agent');

		$policies = $this->createMock(originalClassName: EffectiveModelPolicy::class);
		$policies->method('isAllowed')->willReturnCallback(
			function (string $organisation, string $provider, string $model): bool {
				$this->asked[] = [$organisation, $provider, $model];
				return $provider === 'ollama';
			}
		);
		$organisations = $this->createMock(originalClassName: OrganisationMapper::class);
		$organisations->method('getActiveOrganisationWithFallback')->willReturnCallback(
			static fn (string $userId): ?string => $userId === 'alice' ? 'org-1' : null
		);

		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new AgentModelPolicyGuardListener(
			changes: new AgentFieldChanges(agents: $agents),
			policies: $policies,
			references: new ReferenceModelSettings(policies: $policies, organisations: $organisations),
			userSession: $session,
			logger: new NullLogger(),
		);
	}//end guard()

	/**
	 * An object of a schema with this data.
	 *
	 * @param array<string, mixed> $data         The data.
	 * @param string               $organisation The object's organisation.
	 * @param string               $schema       The schema.
	 *
	 * @return ObjectEntity
	 */
	private static function object(array $data, string $organisation = '', string $schema = 'agent'): ObjectEntity {
		$object = new ObjectEntity();
		$object->setSchema($schema);
		$object->setObject($data);
		if ($organisation !== '') {
			$object->setOrganisation($organisation);
		}

		return $object;
	}//end object()

	/**
	 * A new agent inside the policy is written, checked against the writer's organisation.
	 *
	 * @return void
	 */
	public function testANewAgentInsideThePolicyIsWritten(): void {
		$event = new ObjectCreatingEvent(self::object(data: ['provider' => 'ollama', 'model' => 'llama3']));

		$this->guard()->handle($event);

		self::assertSame([], $event->getErrors());
		self::assertFalse($event->isPropagationStopped());
		self::assertSame([['org-1', 'ollama', 'llama3']], $this->asked);
	}//end testANewAgentInsideThePolicyIsWritten()

	/**
	 * A new agent outside the policy is refused with an error naming the provider and model.
	 *
	 * @return void
	 */
	public function testANewAgentOutsideThePolicyIsRefusedNamingTheModel(): void {
		$event = new ObjectCreatingEvent(self::object(data: ['provider' => 'openai', 'model' => 'gpt-x']));

		$this->guard()->handle($event);

		$errors = $event->getErrors();
		self::assertSame(['model'], array_keys($errors));
		self::assertStringContainsString('"gpt-x"', $errors['model']);
		self::assertStringContainsString('"openai"', $errors['model']);
		self::assertTrue($event->isPropagationStopped());
	}//end testANewAgentOutsideThePolicyIsRefusedNamingTheModel()

	/**
	 * A changed model on an update is refused and checked against the agent's own organisation.
	 *
	 * @return void
	 */
	public function testAChangedModelOnAnUpdateIsCheckedAgainstTheAgentsOrganisation(): void {
		$event = new ObjectUpdatingEvent(
			self::object(data: ['provider' => 'openai', 'model' => 'gpt-x'], organisation: 'org-9'),
			self::object(data: ['provider' => 'ollama', 'model' => 'llama3'], organisation: 'org-9')
		);

		$this->guard()->handle($event);

		self::assertArrayHasKey('model', $event->getErrors());
		self::assertTrue($event->isPropagationStopped());
		self::assertSame([['org-9', 'openai', 'gpt-x']], $this->asked);
	}//end testAChangedModelOnAnUpdateIsCheckedAgainstTheAgentsOrganisation()

	/**
	 * A pair that does not change is not checked again, so a narrowed policy does not block other edits.
	 *
	 * @return void
	 */
	public function testAnUnchangedPairIsNotCheckedAgain(): void {
		$event = new ObjectUpdatingEvent(
			self::object(data: ['name' => 'Nieuw', 'provider' => 'openai', 'model' => 'gpt-x'], organisation: 'org-9'),
			self::object(data: ['name' => 'Oud', 'provider' => 'openai', 'model' => 'gpt-x'], organisation: 'org-9')
		);

		$this->guard()->handle($event);

		self::assertSame([], $event->getErrors());
		self::assertFalse($event->isPropagationStopped());
		self::assertSame([], $this->asked);
	}//end testAnUnchangedPairIsNotCheckedAgain()

	/**
	 * Changing only the model of a stored provider counts as a change and is checked.
	 *
	 * @return void
	 */
	public function testChangingOnlyTheModelIsChecked(): void {
		$event = new ObjectUpdatingEvent(
			self::object(data: ['provider' => 'ollama', 'model' => 'llama4'], organisation: 'org-9'),
			self::object(data: ['provider' => 'ollama', 'model' => 'llama3'], organisation: 'org-9')
		);

		$this->guard()->handle($event);

		self::assertSame([], $event->getErrors());
		self::assertSame([['org-9', 'ollama', 'llama4']], $this->asked);
	}//end testChangingOnlyTheModelIsChecked()

	/**
	 * An agent that names no provider or no model, other schemas, earlier refusals and other events are left alone.
	 *
	 * @return void
	 */
	public function testOtherWritesAreLeftAlone(): void {
		$guard = $this->guard();

		$noModel = new ObjectCreatingEvent(self::object(data: ['provider' => 'openai', 'model' => '  ']));
		$guard->handle($noModel);

		$noProvider = new ObjectCreatingEvent(self::object(data: ['model' => 'gpt-x']));
		$guard->handle($noProvider);

		$otherSchema = new ObjectCreatingEvent(self::object(data: ['provider' => 'openai', 'model' => 'gpt-x'], schema: 'skill'));
		$guard->handle($otherSchema);

		$stopped = new ObjectCreatingEvent(self::object(data: ['provider' => 'openai', 'model' => 'gpt-x']));
		$stopped->stopPropagation();
		$guard->handle($stopped);

		$guard->handle(new ObjectCreatedEvent(self::object(data: ['provider' => 'openai', 'model' => 'gpt-x'])));

		self::assertSame([], $noModel->getErrors());
		self::assertSame([], $noProvider->getErrors());
		self::assertSame([], $otherSchema->getErrors());
		self::assertSame([], $stopped->getErrors());
		self::assertSame([], $this->asked);
	}//end testOtherWritesAreLeftAlone()
}//end class
