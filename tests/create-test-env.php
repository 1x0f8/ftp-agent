<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$root = dirname(__DIR__);
$path = $root . '/.env';
if (is_file($path)) {
    fwrite(STDERR, ".env already exists; refusing to overwrite it.\n");
    exit(1);
}

$password = 'integration-test-password';
$lines = [
    'APP_ENV=local',
    'APP_URL=http://127.0.0.1:8765',
    'APP_KEY=' . str_repeat('a', 64),
    'ADMIN_PASSWORD_HASH=' . password_hash($password, PASSWORD_DEFAULT),
    'WEBHOOK_TOKEN=' . str_repeat('b', 64),
    'WORKER_TOKEN=' . str_repeat('c', 64),
    'SESSION_COOKIE_SECURE=false',
    'SESSION_COOKIE_PATH=/',
    'SESSION_LIFETIME=3600',
    'SESSION_RETENTION_HOURS=24',
    'RETENTION_DAYS=30',
    'TRUST_PROXY=false',
    'TRUSTED_PROXIES=',
    'LLM_API_KEY=local-integration-test-key',
    'LLM_BASE_URL=http://127.0.0.1:9876',
    'LLM_MODEL=test-model',
    'LLM_TIMEOUT=5',
    'MAX_LLM_RESPONSE_BYTES=1048576',
    'QUEUE_DRIVER=json',
    'SITE_ROOT=sites/website',
    'MAX_TASK_BYTES=10000',
    'MAX_FILE_BYTES=524288',
    'MAX_FILES_CONTEXT=80',
    'MAX_CONTEXT_BYTES=100000',
    'MAX_UPLOAD_BYTES=262144',
];

if (file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL, LOCK_EX) === false) {
    fwrite(STDERR, "Could not write the disposable test configuration.\n");
    exit(1);
}
@chmod($path, 0600);
fwrite(STDOUT, "Disposable test configuration created.\n");
