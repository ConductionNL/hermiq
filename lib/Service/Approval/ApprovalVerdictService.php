<?php

/**
 * Hermiq ApprovalVerdictService.
 *
 * Answers another app's question "did a person approve this exact staged batch for
 * this agent?" with a signed verdict (hermiq#1045). The verdict echoes the request,
 * so it cannot be replayed for another batch or request, and names the first check
 * that failed.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Approval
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
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Approval;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Hermiq\Kernel\Contracts\ApprovalVerdictServiceInterface;
use OCA\Hermiq\Service\ApprovalService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use Throwable;

/**
 * Builds and signs the verdict on a staged-batch toolcall approval.
 *
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
 *
 * @psalm-api Reached through ApprovalVerdictServiceInterface, so psalm sees no caller of its public methods.
 */
class ApprovalVerdictService implements ApprovalVerdictServiceInterface
{

    /**
     * Constructor.
     *
     * @param ApprovalService       $approvals     Loads the approval.
     * @param ObjectService         $objectService Loads the acting agent (its principal).
     * @param ApprovalVerdictSigner $signer        Signs the verdict.
     * @param ITimeFactory          $timeFactory   The clock (issuedAt, expiry).
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly ObjectService $objectService,
        private readonly ApprovalVerdictSigner $signer,
        private readonly ITimeFactory $timeFactory,
    ) {
    }//end __construct()

    /**
     * Answer a verify request with {verdict, signature}.
     *
     * @param array<string, mixed> $request The five request fields.
     *
     * @return array{verdict: array<string, mixed>, signature: string}
     *
     * @throws InvalidArgumentException When a field is missing, empty or not a string.
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    public function verify(array $request): array
    {
        $verdict  = $this->requestFields(request: $request);
        $now      = $this->timeFactory->getTime();
        $verdict += $this->decisionFields(request: $verdict, now: $now);
        $verdict['issuedAt'] = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('UTC'))->format('c');

        return [
            'verdict'   => $verdict,
            'signature' => $this->signer->sign(verdict: $verdict),
        ];

    }//end verify()

    /**
     * Whether the approval holds for the request, why (or why not), and the decision
     * behind it.
     *
     * The route is public: when the approval is not the caller's own toolcall
     * approval, an approval id alone must not reveal who decided it, or when.
     *
     * @param array<string, string> $request The validated request fields.
     * @param int                   $now     The current unix time.
     *
     * @return array<string, mixed> The approved, reason, decidedBy, decidedAt and expiresAt fields.
     */
    private function decisionFields(array $request, int $now): array
    {
        $approval = $this->approvals->loadApproval(uuid: $request['approvalId']);
        $data     = $this->approvalData(approval: $approval);
        $reason   = $this->reason(approval: $approval, data: $data, request: $request, expiresAt: $this->expiryOf(data: $data), now: $now);
        $outcome  = ['approved' => ($reason === 'approved'), 'reason' => $reason];
        if ($reason === 'unknown' || $reason === 'binding-mismatch') {
            return $outcome + ['decidedBy' => null, 'decidedAt' => null, 'expiresAt' => null];
        }

        return $outcome + $this->disclosedDecision(data: $data);

    }//end decisionFields()

    /**
     * An approval's fields, or none when there is no approval.
     *
     * @param ObjectEntity|null $approval The approval, or null when absent.
     *
     * @return array<string, mixed>
     */
    private function approvalData(?ObjectEntity $approval): array
    {
        if ($approval === null) {
            return [];
        }

        return $approval->getObject();

    }//end approvalData()

    /**
     * When an approval stops holding: its decision time plus the toolcall approval TTL.
     *
     * @param array<string, mixed> $data The approval's fields.
     *
     * @return DateTimeImmutable|null The expiry, or null without a readable decision time.
     */
    private function expiryOf(array $data): ?DateTimeImmutable
    {
        $decidedAt = $this->instant(value: ($data['decidedAt'] ?? null));
        if ($decidedAt === null) {
            return null;
        }

        return $decidedAt->modify('+'.ApprovalService::TOOLCALL_APPROVAL_TTL_SECONDS.' seconds');

    }//end expiryOf()

    /**
     * Who decided the approval and when, and when it stops holding.
     *
     * @param array<string, mixed> $data The approval's fields.
     *
     * @return array{decidedBy: ?string, decidedAt: ?string, expiresAt: ?string}
     */
    private function disclosedDecision(array $data): array
    {
        $decidedBy = null;
        if (is_string($data['decidedBy'] ?? null) === true && $data['decidedBy'] !== '') {
            $decidedBy = $data['decidedBy'];
        }

        return [
            'decidedBy' => $decidedBy,
            'decidedAt' => $this->instant(value: ($data['decidedAt'] ?? null))?->format('c'),
            'expiresAt' => $this->expiryOf(data: $data)?->format('c'),
        ];

    }//end disclosedDecision()

    /**
     * The five request fields, each a non-empty string.
     *
     * @param array<string, mixed> $request The raw request.
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException When a field is missing, empty or not a string.
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    private function requestFields(array $request): array
    {
        $fields = [];
        foreach (self::REQUEST_FIELDS as $field) {
            $value = ($request[$field] ?? null);
            if (is_string($value) === false || $value === '') {
                throw new InvalidArgumentException($field.' is missing or not a string.');
            }

            $fields[$field] = $value;
        }

        return $fields;

    }//end requestFields()

    /**
     * The first check that fails, in the contract's order, or 'approved'.
     *
     * @param ObjectEntity|null      $approval  The approval, or null when absent.
     * @param array<string, mixed>   $data      The approval's fields.
     * @param array<string, string>  $request   The validated request fields.
     * @param DateTimeImmutable|null $expiresAt When the approval stops holding.
     * @param int                    $now       The current unix time.
     *
     * @return string
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    private function reason(ObjectEntity|null $approval, array $data, array $request, DateTimeImmutable|null $expiresAt, int $now): string
    {
        $refusal = $this->identityRefusal(approval: $approval, data: $data, request: $request);
        $refusal ??= $this->decisionRefusal(data: $data, expiresAt: $expiresAt, now: $now);
        if ($refusal !== null) {
            return $refusal;
        }

        $decidedBy = (string) ($data['decidedBy'] ?? '');
        if ($decidedBy === '' || in_array($decidedBy, $this->agentIdentities(agentId: $request['actingAgent']), true) === true) {
            return 'approver-is-agent';
        }

        return 'approved';

    }//end reason()

    /**
     * 'unknown' when there is no staged-batch toolcall approval, 'binding-mismatch'
     * when it is for another tool, batch or agent, else null.
     *
     * @param ObjectEntity|null     $approval The approval, or null when absent.
     * @param array<string, mixed>  $data     The approval's fields.
     * @param array<string, string> $request  The validated request fields.
     *
     * @return string|null
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    private function identityRefusal(?ObjectEntity $approval, array $data, array $request): ?string
    {
        $binding = ($data['binding'] ?? null);
        if ($approval === null || ($data['sourceType'] ?? null) !== 'toolcall' || is_string($binding) === false || $binding === '') {
            return 'unknown';
        }

        if ($this->bindingMatches(data: $data, request: $request) === false) {
            return 'binding-mismatch';
        }

        return null;

    }//end identityRefusal()

    /**
     * Whether the request names the approval's tool, binding and acting agent.
     *
     * @param array<string, mixed>  $data    The approval's fields.
     * @param array<string, string> $request The validated request fields.
     *
     * @return bool
     */
    private function bindingMatches(array $data, array $request): bool
    {
        return ($data['toolId'] ?? null) === $request['toolId']
            && hash_equals((string) $data['binding'], $request['binding']) === true
            && ($data['agentId'] ?? null) === $request['actingAgent'];
    }//end bindingMatches()

    /**
     * 'pending', 'rejected' or 'expired' when the decision does not hold now, else null.
     *
     * @param array<string, mixed>   $data      The approval's fields.
     * @param DateTimeImmutable|null $expiresAt When the approval stops holding.
     * @param int                    $now       The current unix time.
     *
     * @return string|null
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    private function decisionRefusal(array $data, DateTimeImmutable|null $expiresAt, int $now): string|null
    {
        $status = (string) ($data['status'] ?? '');
        if ($status === 'pending') {
            return 'pending';
        }

        if ($status !== 'approved') {
            return 'rejected';
        }

        if ($expiresAt === null || $expiresAt->getTimestamp() < $now) {
            return 'expired';
        }

        return null;

    }//end decisionRefusal()

    /**
     * The identities an agent acts as: its id and its principal (actingUser, or the
     * legacy user). An agent that cannot be read yields only its id, and an approval
     * the agent itself decided is still refused by that.
     *
     * @param string $agentId The acting agent.
     *
     * @return array<int, string>
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    private function agentIdentities(string $agentId): array
    {
        $agent = $this->readAgent(agentId: $agentId);
        if ($agent === null) {
            return [$agentId];
        }

        return array_merge([$agentId], self::principals(data: $agent->getObject()));

    }//end agentIdentities()

    /**
     * The stored agent object, or null when it cannot be read.
     *
     * @param string $agentId The agent.
     *
     * @return ObjectEntity|null The agent, or null.
     */
    private function readAgent(string $agentId): ?ObjectEntity
    {
        try {
            $options = new ObjectFindOptions(register: 'hermiq', schema: 'agent');
            $agent   = $this->objectService->find(id: $agentId, options: $options, _rbac: false, _multitenancy: false);
        } catch (Throwable) {
            return null;
        }

        if (($agent instanceof ObjectEntity) === false) {
            return null;
        }

        return $agent;

    }//end readAgent()

    /**
     * The non-empty principals an agent object names: actingUser, then the legacy user.
     *
     * @param array<string, mixed> $data The agent object.
     *
     * @return array<int, string> The principals.
     */
    private static function principals(array $data): array
    {
        $principals = [];
        foreach (['actingUser', 'user'] as $field) {
            if (is_string($data[$field] ?? null) === true && $data[$field] !== '') {
                $principals[] = $data[$field];
            }
        }

        return $principals;

    }//end principals()

    /**
     * Parse a stored ISO 8601 instant into UTC, or null.
     *
     * @param mixed $value The stored value.
     *
     * @return DateTimeImmutable|null
     *
     * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-answers-a-signed-verdict-on-a-toolcall-approval-req-apver-001
     */
    private function instant(mixed $value): ?DateTimeImmutable
    {
        if (is_string($value) === false || $value === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }

    }//end instant()
}//end class
