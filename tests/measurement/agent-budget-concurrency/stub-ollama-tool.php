<?php
// SPDX-FileCopyrightText: 2026 Conduction B.V.
// SPDX-License-Identifier: EUPL-1.2
// Stub Ollama for question B: the first /api/chat of a conversation asks for STUB_TOOL; once a tool
// message is in the conversation it answers plain text. Logs each call with the tool messages it saw.
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?? [];
$tool = getenv('STUB_TOOL') ?: 'hermiq_agent_search';
$toolMsgs = array_values(array_filter($body['messages'] ?? [], static fn ($m) => ($m['role'] ?? '') === 'tool'));
$offered = array_map(static fn ($t) => $t['function']['name'] ?? null, $body['tools'] ?? []);
file_put_contents(getenv('STUB_LOG') ?: '/tmp/stub-tool.log', json_encode(['t' => microtime(true), 'pid' => getmypid(), 'path' => $path, 'offered' => $offered, 'toolMessages' => array_map(static fn ($m) => mb_substr((string) ($m['content'] ?? ''), 0, 300), $toolMsgs)]) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if ($path === '/api/tags') { echo json_encode(['models' => [['name' => 'stub', 'model' => 'stub']]]); return true; }
if ($path === '/api/generate') { echo json_encode(['model' => 'stub', 'response' => 'stub answer', 'done' => true, 'prompt_eval_count' => 100, 'eval_count' => 50]); return true; }
$message = $toolMsgs === []
	? ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => $tool, 'arguments' => new stdClass()]]]]
	: ['role' => 'assistant', 'content' => 'stub answer after tool'];
echo json_encode(['model' => 'stub', 'message' => $message, 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 100, 'eval_count' => 50]);
return true;
