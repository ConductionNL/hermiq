<?php
// SPDX-FileCopyrightText: 2026 Conduction B.V.
// SPDX-License-Identifier: EUPL-1.2
// Fail-open probe: an organisation budget whose cap is already reached (headroom 0), then N parts delegated
// twice: once as is (the gate should refuse every part), once with the budget schema's slug renamed in the
// database so BudgetService's budget read throws. The slug is restored at the end, also on failure.
//   php measure-failopen.php <nextcloud root> <N>
declare(strict_types=1);
require $argv[1] . '/lib/base.php';
$n = (int) ($argv[2] ?? 2);
$c = \OC::$server;
$c->get(\OCP\IUserSession::class)->setUser($c->get(\OCP\IUserManager::class)->get('admin'));
$os = $c->get(\OCA\OpenRegister\Service\ObjectService::class);
$db = $c->get(\OCP\IDBConnection::class);
$save = static fn (string $s, array $d) => $os->setRegister('hermiq')->setSchema($s)->saveObject(object: $d);
$budgets = $c->get(\OCA\Hermiq\Service\BudgetService::class);
$tag = bin2hex(random_bytes(3));
$targets = [];
for ($i = 0; $i < $n; $i++) {
	$targets[] = $save('agent', ['name' => "fo-target $tag $i", 'prompt' => 'You answer.', 'active' => true])->getUuid();
}
$parent = $save('agent', ['name' => "fo-parent $tag", 'prompt' => 'You delegate.', 'active' => true, 'delegationAllowlist' => $targets]);
$org = (string) ($parent->getOrganisation() ?? '');
$schedule = $save('schedule', ['name' => "fo-anchor $tag", 'agentId' => $parent->getUuid(), 'kind' => 'once', 'deliver' => 'none', 'enabled' => false]);
$budget = $save('agentbudget', ['name' => "measure fo $tag", 'scope' => 'organisation', 'period' => 'daily', 'tokenLimit' => 1, 'enabled' => true]);
// Headroom 0: put one run's usage on the anchor so the cap is reached.
$c->get(\OCA\OpenRegister\Db\AuditTrailMapper::class)->recordObjectEvent(
	event: new \OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent(object: $schedule, action: 'run', context: ['status' => 'ok', 'usage' => ['promptTokens' => 100, 'completionTokens' => 50]])
);
$cfg = $c->get(\OCP\IAppConfig::class);
$cfg->setValueString('hermiq', 'delegation.maxParallel', '1');
$cfg->setValueString('hermiq', 'delegation.maxFanOut', (string) max(3, $n));
$ctx = $c->get(\OCA\Hermiq\Service\Engine\DelegationContext::class);
$stubLog = getenv('STUB_LOG') ?: '/tmp/stub-ollama.log';
$run = static function () use ($c, $ctx, $parent, $org, $schedule, $targets, $stubLog, $budgets): array {
	$before = is_file($stubLog) ? count(file($stubLog)) : 0;
	$blocked = $budgets->isBlocked(organisation: $org);
	$ctx->push(runId: 'fo-' . bin2hex(random_bytes(3)), agentId: $parent->getUuid(), organisation: $org, anchor: $schedule);
	$r = $c->get(\OCA\Hermiq\Service\DelegationService::class)->delegateMany(callerAgentId: $parent->getUuid(), parts: array_map(static fn ($t) => ['targetAgentId' => $t, 'task' => 'answer'], $targets));
	$ctx->pop();
	$codes = array_map(static fn (array $x): string => (string) ($x['error']['code'] ?? (isset($x['result']) ? 'ok' : 'other')), $r['results'] ?? []);
	return ['isBlocked' => $blocked, 'outcomes' => array_count_values($codes), 'modelCalls' => (is_file($stubLog) ? count(file($stubLog)) : 0) - $before];
};
$status = $budgets->status(budget: $budget);
$out = ['n' => $n, 'budgetUsed' => $status['tokens']['used'] ?? null, 'hardCapReached' => $status['hardCapReached'] ?? null];
$out['readWorks'] = $run();
$schemaTable = '*PREFIX*openregister_schemas';
$renamed = 'agentbudget-hidden-' . $tag;
$db->executeStatement("UPDATE $schemaTable SET slug = ? WHERE slug = ?", [$renamed, 'agentbudget']);
try {
	// Fresh service instances would cache nothing, but the schema mapper may: drop OpenRegister caches.
	$c->get(\OCP\ICacheFactory::class)->createDistributed('openregister')->clear();
	$out['readFails'] = $run();
} catch (Throwable $e) {
	$out['readFails'] = ['exception' => get_class($e) . ': ' . $e->getMessage()];
} finally {
	$db->executeStatement("UPDATE $schemaTable SET slug = ? WHERE slug = ?", ['agentbudget', $renamed]);
}
echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
