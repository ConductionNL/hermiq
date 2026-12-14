<?php
/**
 * Probe: one agent run through hermiq's engine against the stub provider.
 *   php probe-run.php <nextcloud root>
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */
declare(strict_types=1);
require $argv[1] . '/lib/base.php';
$c = \OC::$server;
$user = $c->get(\OCP\IUserManager::class)->get('admin');
$c->get(\OCP\IUserSession::class)->setUser($user);
/** @var \OCA\OpenRegister\Service\ObjectService $os */
$os = $c->get(\OCA\OpenRegister\Service\ObjectService::class);
$os->setRegister('hermiq')->setSchema('agent');
$agent = $os->saveObject(object: ['name' => 'probe agent', 'prompt' => 'You answer.', 'active' => true]);
$agentId = $agent->getUuid();
echo "agent $agentId\n";
$ss = $c->get(\OCA\Hermiq\Service\ScheduleService::class);
$out = $ss->runAgentAsOwner(owner: 'admin', agentId: $agentId, prompt: 'hello', organisation: '', forceOwner: true);
echo 'output: ', substr((string)$out, 0, 200), "\n";
echo 'runId: ', $ss->getLastRunId(), "\n";
