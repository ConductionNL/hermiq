<?php
/**
 * Stub Ollama endpoint for the budget-concurrency measurement. No model, no network.
 * Every /api/chat call answers a fixed text and reports a fixed token cost:
 * STUB_PROMPT_TOKENS + STUB_COMPLETION_TOKENS (environment, defaults 100 + 50).
 * Each call is appended to STUB_LOG (default /tmp/stub-ollama.log) as one JSON line.
 *
 *   STUB_PROMPT_TOKENS=100 STUB_COMPLETION_TOKENS=50 php -S 127.0.0.1:11434 stub-ollama.php
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?? [];
$prompt = (int) (getenv('STUB_PROMPT_TOKENS') ?: 100);
$completion = (int) (getenv('STUB_COMPLETION_TOKENS') ?: 50);
file_put_contents(
	(getenv('STUB_LOG') ?: '/tmp/stub-ollama.log'),
	json_encode(['t' => microtime(true), 'path' => $path, 'pid' => getmypid(), 'model' => $body['model'] ?? null]) . "\n",
	FILE_APPEND | LOCK_EX
);
header('Content-Type: application/json');
if ($path === '/api/tags') {
	echo json_encode(['models' => [['name' => 'stub', 'model' => 'stub']]]);
	return true;
}
$message = ['role' => 'assistant', 'content' => 'stub answer'];
if ($path === '/api/generate') {
	echo json_encode(['model' => 'stub', 'response' => 'stub answer', 'done' => true, 'prompt_eval_count' => $prompt, 'eval_count' => $completion]);
	return true;
}
echo json_encode(['model' => 'stub', 'message' => $message, 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => $prompt, 'eval_count' => $completion]);
return true;
