<?php
/**
 * Question A, one repetition: N parallel delegated parts against an organisation budget whose
 * remaining headroom is C tokens. Prints one JSON line.
 *   php measure-a.php <nextcloud root> <N> <C> [failopen]
 * Workers (`php cron.php` loops) must be running, see run-a.sh.
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */
declare(strict_types=1);
register_shutdown_function(static function (): void {
	$e = error_get_last();
	if ($e !== null && in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
		fwrite(STDERR, 'fatal: ' . $e['message'] . "\n");
	}
});
require $argv[1] . '/lib/base.php';
$n = (int) $argv[2];
$headroom = (int) $argv[3];
$failOpen = ($argv[4] ?? '') === 'failopen';
$c = \OC::$server;
$c->get(\OCP\IUserSession::class)->setUser($c->get(\OCP\IUserManager::class)->get('admin'));
$os = $c->get(\OCA\OpenRegister\Service\ObjectService::class);
$save = static function (string $schema, array $data) use ($os) {
	return $os->setRegister('hermiq')->setSchema($schema)->saveObject(object: $data);
};
$tag = substr(bin2hex(random_bytes(4)), 0, 8);
$targets = [];
for ($i = 0; $i < $n; $i++) {
	$targets[] = $save('agent', ['name' => "target $tag $i", 'prompt' => 'You answer.', 'active' => true])->getUuid();
}
$parent = $save('agent', ['name' => "parent $tag", 'prompt' => 'You delegate.', 'active' => true, 'delegationAllowlist' => $targets]);
$org = (string) ($parent->getOrganisation() ?? '');
$schedule = $save('schedule', ['name' => "anchor $tag", 'agentId' => $parent->getUuid(), 'kind' => 'once', 'deliver' => 'none', 'enabled' => false]);

$budgets = $c->get(\OCA\Hermiq\Service\BudgetService::class);
// One organisation budget per run of the harness; its limit is moved to current usage + C.
$budget = null;
foreach ($os->setRegister('hermiq')->setSchema('agentbudget')->findAll(config: ['limit' => 100], _rbac: false, _multitenancy: false) as $b) {
	if (($b->getObject()['scope'] ?? '') === 'organisation' && str_starts_with((string)($b->getObject()['name'] ?? 'measure'), 'measure')) {
		$budget = $b;
	}
}
if ($budget === null) {
	$budget = $save('agentbudget', ['scope' => 'organisation', 'period' => 'daily', 'tokenLimit' => 1000000000, 'enabled' => true]);
}
$before = (int) ($budgets->status(budget: $budget)['tokens']['used'] ?? 0);
$data = $budget->getObject();
$data['tokenLimit'] = $before + $headroom;
$data['enabled'] = true;
$budget->setObject($data);
$budget = $os->setRegister('hermiq')->setSchema('agentbudget')->saveObject(object: $budget);
$blockedBefore = $budgets->isBlocked(organisation: $org);

$c->get(\OCP\IAppConfig::class)->setValueString('hermiq', 'delegation.maxParallel', (string) max(2, $n));
$c->get(\OCP\IAppConfig::class)->setValueString('hermiq', 'delegation.maxFanOut', (string) max(3, $n));
if ($failOpen === true) {
	// Fail-open probe: hide the budget schema for this process so the budget read throws.
	$c->get(\OCP\IAppConfig::class)->setValueString('hermiq', 'measure.failopen', '1');
}

if (($argv[4] ?? '') === 'control') {
	// Positive control: a scheduled run's own audit entry, the shape ScheduleService::writeRunAudit() writes.
	$c->get(\OCA\OpenRegister\Db\AuditTrailMapper::class)->recordObjectEvent(
		event: new \OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent(object: $schedule, action: 'run', context: ['status' => 'ok', 'usage' => ['promptTokens' => 100, 'completionTokens' => 50]])
	);
	$mid = (int) ($budgets->status(budget: $budget)['tokens']['used'] ?? 0);
	echo json_encode(['control' => true, 'ceiling' => $headroom, 'recordedSpend' => $mid - $before, 'blockedAfter' => $budgets->isBlocked(organisation: $org)]), "\n";
	exit(0);
}
$stubLog = getenv('STUB_LOG') ?: '/tmp/stub-ollama.log';
$callsBefore = is_file($stubLog) ? count(file($stubLog)) : 0;
$ctx = $c->get(\OCA\Hermiq\Service\Engine\DelegationContext::class);
$ctx->push(runId: 'measure-' . $tag, agentId: $parent->getUuid(), organisation: $org, anchor: $schedule);
$parts = array_map(static fn (string $t): array => ['targetAgentId' => $t, 'task' => 'answer'], $targets);
$t0 = microtime(true);
$result = $c->get(\OCA\Hermiq\Service\DelegationService::class)->delegateMany(callerAgentId: $parent->getUuid(), parts: $parts);
$elapsed = microtime(true) - $t0;
$ctx->pop();
$callsAfter = is_file($stubLog) ? count(file($stubLog)) : 0;
$after = (int) ($budgets->status(budget: $budget)['tokens']['used'] ?? 0);
$codes = array_map(static fn (array $r): string => (string) ($r['error']['code'] ?? (isset($r['result']) ? 'ok' : 'other')), $result['results'] ?? []);
$per = (int) (getenv('STUB_PROMPT_TOKENS') ?: 100) + (int) (getenv('STUB_COMPLETION_TOKENS') ?: 50);
fwrite(STDOUT, json_encode([
	'n' => $n, 'ceiling' => $headroom, 'blockedBefore' => $blockedBefore,
	'modelCalls' => $callsAfter - $callsBefore, 'actualSpend' => ($callsAfter - $callsBefore) * $per,
	'recordedSpend' => $after - $before, 'blockedAfter' => $budgets->isBlocked(organisation: $org),
	'outcomes' => array_count_values($codes), 'seconds' => round($elapsed, 1), 'org' => $org,
]) . "\n");
