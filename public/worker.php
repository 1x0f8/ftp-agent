<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\Factory;
use TinyAgent\Http;

Http::securityHeaders();
Http::requireMethod('POST');
Http::requireBearer('WORKER_TOKEN');

try {
    $task = Factory::agent()->runOnce();
    Http::json($task ? ['processed' => true, 'task_id' => $task['id'], 'status' => $task['status']] : ['processed' => false, 'message' => 'Queue is empty.']);
} catch (Throwable $e) {
    try { (new TinyAgent\AuditLogger())->log('worker_failed', ['error_type' => $e::class]); } catch (Throwable) { }
    Http::json(['error' => 'Worker failed. Check the private audit log.'], 500);
}
