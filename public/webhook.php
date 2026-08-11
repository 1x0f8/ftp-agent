<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\AuditLogger;
use TinyAgent\Factory;
use TinyAgent\Http;

Http::securityHeaders();
Http::requireMethod('GET', 'POST');
Http::requireBearer('WEBHOOK_TOKEN');

$queue = Factory::queue();
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $input = Http::jsonBody();
        if (array_key_exists('approval_required', $input) && $input['approval_required'] !== true) {
            Http::json(['error' => 'Webhook tasks require administrator approval.'], 403);
        }
        $input['approval_required'] = true;
        $task = $queue->create($input);
        (new AuditLogger())->log('task_created', ['task_id' => $task['id'], 'request' => ['type' => $task['type'], 'instruction_bytes' => strlen((string) $task['instruction']), 'instruction_sha256' => hash('sha256', (string) $task['instruction']), 'target' => $task['target'], 'approval_required' => $task['approval_required']], 'source' => 'webhook']);
        Http::json(['task' => $task], 202);
    }
    $id = (string) ($_GET['id'] ?? '');
    if ($id === '') { Http::json(['error' => 'id is required.'], 400); }
    $task = $queue->get($id);
    Http::json($task ? ['task' => $task] : ['error' => 'Task not found.'], $task ? 200 : 404);
} catch (Throwable $e) {
    try { (new AuditLogger())->log('webhook_failed', ['error_type' => $e::class, 'error' => $e->getMessage()]); } catch (Throwable) { }
    Http::json(['error' => 'Request could not be processed.'], 400);
}
