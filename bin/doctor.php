<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\Config;

$errors = 0;
$warnings = 0;

$report = static function (string $level, string $message) use (&$errors, &$warnings): void {
    if ($level === 'ERROR') { $errors++; }
    if ($level === 'WARN') { $warnings++; }
    fwrite(STDOUT, sprintf("[%-5s] %s%s", $level, $message, PHP_EOL));
};

$pass = static fn(string $message) => $report('OK', $message);
$fail = static fn(string $message) => $report('ERROR', $message);
$warn = static fn(string $message) => $report('WARN', $message);

fwrite(STDOUT, 'FTP Agent preflight' . PHP_EOL . PHP_EOL);

version_compare(PHP_VERSION, '8.2.0', '>=')
    ? $pass('PHP ' . PHP_VERSION . ' satisfies the PHP 8.2+ requirement.')
    : $fail('PHP 8.2 or newer is required; found ' . PHP_VERSION . '.');

foreach (['json', 'PDO'] as $extension) {
    extension_loaded($extension) ? $pass($extension . ' extension is available.') : $fail($extension . ' extension is required.');
}
foreach (['pdo_sqlite', 'curl', 'dom'] as $extension) {
    extension_loaded($extension) ? $pass($extension . ' extension is available.') : $warn($extension . ' is recommended but unavailable.');
}

$envPath = AGENT_ROOT . '/.env';
if (!is_file($envPath) || !is_readable($envPath)) {
    $fail('.env is missing or unreadable; copy .env.example and configure it.');
} else {
    $pass('.env exists and is readable.');
}

$appEnv = (string) Config::env('APP_ENV', 'production');
$appUrl = (string) Config::env('APP_URL', '');
$url = parse_url($appUrl);
$urlHost = is_array($url) ? strtolower((string) ($url['host'] ?? '')) : '';
$localHttp = $appEnv === 'local'
    && is_array($url)
    && ($url['scheme'] ?? '') === 'http'
    && in_array($urlHost, ['127.0.0.1', 'localhost', '::1'], true);
if (!is_array($url) || $urlHost === '' || ((($url['scheme'] ?? '') !== 'https') && !$localHttp)) {
    $fail('APP_URL must use HTTPS, except for a loopback URL when APP_ENV=local.');
} else {
    $pass('APP_URL has an acceptable scheme and host.');
}

$secrets = [
    'APP_KEY' => (string) Config::env('APP_KEY', ''),
    'WEBHOOK_TOKEN' => (string) Config::env('WEBHOOK_TOKEN', ''),
    'WORKER_TOKEN' => (string) Config::env('WORKER_TOKEN', ''),
];
foreach ($secrets as $name => $value) {
    strlen($value) >= 32 ? $pass($name . ' is configured.') : $fail($name . ' must contain at least 32 characters.');
}
if (count(array_unique(array_values($secrets))) !== count($secrets)) {
    $fail('APP_KEY, WEBHOOK_TOKEN, and WORKER_TOKEN must be different values.');
} else {
    $pass('Application secrets are independent.');
}

$passwordHash = (string) Config::env('ADMIN_PASSWORD_HASH', '');
$passwordInfo = password_get_info($passwordHash);
($passwordInfo['algoName'] ?? 'unknown') !== 'unknown'
    ? $pass('ADMIN_PASSWORD_HASH is a recognized password hash.')
    : $fail('ADMIN_PASSWORD_HASH is missing or invalid.');

trim((string) Config::env('LLM_API_KEY', '')) !== ''
    ? $pass('LLM_API_KEY is configured.')
    : $fail('LLM_API_KEY is not configured.');

$llmBase = (string) Config::env('LLM_BASE_URL', 'https://api.openai.com/v1');
$llmUrl = parse_url($llmBase);
$llmHost = is_array($llmUrl) ? strtolower((string) ($llmUrl['host'] ?? '')) : '';
$localLlm = $appEnv === 'local'
    && is_array($llmUrl)
    && ($llmUrl['scheme'] ?? '') === 'http'
    && in_array($llmHost, ['127.0.0.1', 'localhost', '::1'], true);
if (!is_array($llmUrl) || $llmHost === '' || isset($llmUrl['user']) || isset($llmUrl['pass']) || ((($llmUrl['scheme'] ?? '') !== 'https') && !$localLlm)) {
    $fail('LLM_BASE_URL must use HTTPS without embedded credentials, except for loopback testing.');
} else {
    $pass('LLM_BASE_URL is acceptable.');
}

trim((string) Config::env('LLM_MODEL', '')) !== ''
    ? $pass('LLM_MODEL is configured.')
    : $fail('LLM_MODEL is not configured.');

$maxLlmResponseBytes = Config::int('MAX_LLM_RESPONSE_BYTES', 1048576);
($maxLlmResponseBytes >= 1024 && $maxLlmResponseBytes <= 8388608)
    ? $pass('MAX_LLM_RESPONSE_BYTES is within the supported range.')
    : $fail('MAX_LLM_RESPONSE_BYTES must be between 1024 and 8388608 bytes.');

if ($appEnv === 'production' && !Config::bool('SESSION_COOKIE_SECURE', true)) {
    $fail('SESSION_COOKIE_SECURE must be true in production.');
} else {
    $pass('Session cookie security setting matches the environment.');
}

$cookiePath = (string) Config::env('SESSION_COOKIE_PATH', '/');
str_starts_with($cookiePath, '/') && !preg_match('/[\x00-\x20\x7f]/', $cookiePath)
    ? $pass('SESSION_COOKIE_PATH is valid.')
    : $fail('SESSION_COOKIE_PATH must be an absolute URL path without whitespace.');

foreach (['storage', 'storage/backups', 'storage/logs', 'storage/queue', 'storage/rate-limits', 'storage/sessions', 'storage/uploads'] as $directory) {
    $path = AGENT_ROOT . '/' . $directory;
    if (!is_dir($path)) {
        $fail($directory . ' is missing.');
    } elseif (!is_writable($path)) {
        $fail($directory . ' is not writable by PHP.');
    } else {
        $pass($directory . ' is writable.');
    }
}

try {
    $sites = Config::sites();
    if ($sites === []) {
        $fail('No editable targets are configured.');
    }
    foreach ($sites as $name => $site) {
        $root = rtrim(str_replace('\\', '/', (string) ($site['root'] ?? '')), '/');
        if ($root === '' || !is_dir($root)) {
            $fail('Target "' . $name . '" does not resolve to an existing directory.');
        } elseif (!is_writable($root)) {
            $fail('Target "' . $name . '" is not writable by PHP.');
        } else {
            $pass('Target "' . $name . '" is available and writable.');
        }
    }
} catch (Throwable $exception) {
    $fail('Target configuration could not be loaded: ' . $exception->getMessage());
}

fwrite(STDOUT, PHP_EOL . sprintf('Result: %d error(s), %d warning(s).%s', $errors, $warnings, PHP_EOL));
exit($errors === 0 ? 0 : 1);
