<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\Factory;
use TinyAgent\Json;

try {
    $task = Factory::agent()->runOnce();
    fwrite(STDOUT, Json::encode($task ? ['processed' => true, 'task' => $task] : ['processed' => false, 'message' => 'Queue is empty.'], true) . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, Json::encode(['error' => $e->getMessage()], true) . PHP_EOL);
    exit(1);
}
