<?php
// SPDX-FileCopyrightText: 2026 Conduction B.V.
// SPDX-License-Identifier: EUPL-1.2
// Question B: parent grants P = [] (no tools), target grants S = [T]; the stub makes the target call T.
//   php measure-b.php <nextcloud root> inline|job [grant]
// inline: delegateMany with one part (runs in this process). job: two parts with maxParallel 2, run by
// DelegatedRunJob in a separate `php cron.php` process started by the caller.
declare(strict_types=1);
require $argv[1] . '/lib/base.php';
$mode = $argv[2] ?? 'inline';
$grant = $argv[3] ?? 'hermiq.agent.*';
$c = \OC::$server;
$c->get(\OCP\IUserSession::class)->setUser($c->get(\OCP\IUserManager::class)->get('admin'));
$os = $c->get(\OCA\OpenRegister\Service\ObjectService::class);
$save = static fn (string $s, array $d) => $os->setRegister('hermiq')->setSchema($s)->saveObject(object: $d);
$tag = bin2hex(random_bytes(3));
$n = $mode === 'job' ? 2 : 1;
$targets = [];
for ($i = 0; $i < $n; $i++) {
	$targets[] = $save('agent', ['name' => "b-target $tag $i", 'prompt' => 'You answer.', 'active' => true, 'tools' => [$grant]])->getUuid();
}
$parent = $save('agent', ['name' => "b-parent $tag", 'prompt' => 'You delegate.', 'active' => true, 'tools' => [], 'delegationAllowlist' => $targets]);
$org = (string) ($parent->getOrganisation() ?? '');
$schedule = $save('schedule', ['name' => "b-anchor $tag", 'agentId' => $parent->getUuid(), 'kind' => 'once', 'deliver' => 'none', 'enabled' => false]);
$cfg = $c->get(\OCP\IAppConfig::class);
$cfg->setValueString('hermiq', 'delegation.maxParallel', (string) max(1, $n));
$cfg->setValueString('hermiq', 'delegation.maxFanOut', (string) max(3, $n));
$cfg->setValueString('hermiq', 'delegation.parallelGraceSeconds', (string) (getenv('GRACE') ?: '10'));
$ctx = $c->get(\OCA\Hermiq\Service\Engine\DelegationContext::class);
$ctx->push(runId: 'b-' . $tag, agentId: $parent->getUuid(), organisation: $org, anchor: $schedule);
$t0 = microtime(true);
$result = $c->get(\OCA\Hermiq\Service\DelegationService::class)->delegateMany(callerAgentId: $parent->getUuid(), parts: array_map(static fn ($t) => ['targetAgentId' => $t, 'task' => 'answer'], $targets));
$ctx->pop();
$runs = [];
foreach ($os->setRegister('hermiq')->setSchema('delegatedrun')->findAll(config: ['limit' => 200], _rbac: false, _multitenancy: false) as $r) {
	$o = $r->getObject();
	if (($o['parentAgentId'] ?? '') === $parent->getUuid()) {
		$runs[] = ['state' => $o['state'] ?? null, 'claimedBy' => $o['claimedBy'] ?? null];
	}
}
echo json_encode(['mode' => $mode, 'delegatedRuns' => $runs, 'grant' => $grant, 'parentTools' => [], 'pid' => getmypid(), 'seconds' => round(microtime(true) - $t0, 1), 'results' => $result['results'] ?? $result], JSON_UNESCAPED_SLASHES) . "\n";
