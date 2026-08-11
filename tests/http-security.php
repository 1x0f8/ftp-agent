<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\Http;

$base = rtrim((string) getenv('TEST_BASE_URL'), '/');
$password = (string) getenv('TEST_ADMIN_PASSWORD');
if ($base === '' || $password === '' || !function_exists('curl_init')) {
    throw new RuntimeException('TEST_BASE_URL, TEST_ADMIN_PASSWORD, and curl are required.');
}

$cookieFile = tempnam(sys_get_temp_dir(), 'ftp-agent-security-');
if ($cookieFile === false) { throw new RuntimeException('Could not create a temporary cookie jar.'); }

$request = static function (string $path, ?array $form = null) use ($base, $cookieFile): array {
    $handle = curl_init($base . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_TIMEOUT => 5,
    ]);
    if ($form !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $response = curl_exec($handle);
    if (!is_string($response)) {
        $error = curl_error($handle);
        curl_close($handle);
        throw new RuntimeException('HTTP test request failed: ' . $error);
    }
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    curl_close($handle);
    return ['status' => $status, 'headers' => substr($response, 0, $headerSize), 'body' => substr($response, $headerSize)];
};

$assert = static function (bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
};

try {
    $home = $request('/');
    $assert($home['status'] === 200, 'Dashboard did not return 200.');
    foreach (['X-Content-Type-Options: nosniff', 'X-Frame-Options: DENY', 'Permissions-Policy:', 'Cross-Origin-Opener-Policy: same-origin', 'Content-Security-Policy:', 'Cache-Control: no-store'] as $header) {
        $assert(stripos($home['headers'], $header) !== false, 'Missing security header: ' . $header);
    }
    $assert(preg_match('/Set-Cookie:\s*tiny_agent_admin_v3=.*HttpOnly.*SameSite=Strict/i', $home['headers']) === 1, 'Hardened session cookie was not issued.');
    $assert(preg_match('/name="csrf" value="([a-f0-9]{48})"/', $home['body'], $csrfMatch) === 1, 'Login CSRF token was not rendered.');
    $csrf = $csrfMatch[1];

    foreach (['/.env', '/storage/tasks.sqlite', '/.git/config', '/src/Http.php', '/tests/http-security.php'] as $path) {
        $response = $request($path);
        $assert($response['status'] === 404 && str_contains($response['body'], 'Not found'), 'Sensitive path did not return a real 404: ' . $path);
    }
    $assert($request('/webhook.php')['status'] === 401, 'Webhook did not reject a missing bearer token.');
    $assert($request('/worker.php')['status'] === 405, 'Worker did not reject GET.');
    $assert($request('/worker.php', [])['status'] === 401, 'Worker did not reject a missing bearer token.');

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $failed = $request('/action.php', ['action' => 'login', 'csrf' => $csrf, 'password' => 'definitely-wrong-' . $attempt]);
        $assert($failed['status'] === 303, 'Failed login did not return the expected redirect.');
    }
    $limited = $request('/action.php', ['action' => 'login', 'csrf' => $csrf, 'password' => 'still-wrong']);
    $assert($limited['status'] === 429 && stripos($limited['headers'], 'Retry-After:') !== false, 'Login rate limit did not activate.');

    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    Http::clearRateLimit('admin-login');
    $login = $request('/action.php', ['action' => 'login', 'csrf' => $csrf, 'password' => $password]);
    $assert($login['status'] === 303, 'Valid login did not return a redirect.');
    $dashboard = $request('/');
    $assert($dashboard['status'] === 200 && str_contains($dashboard['body'], 'Content operations'), 'Valid login did not establish an admin session.');

    fwrite(STDOUT, "HTTP security tests passed\n");
} finally {
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    try { Http::clearRateLimit('admin-login'); } catch (Throwable) { }
    try { Http::clearRateLimit('bearer-webhook_token'); } catch (Throwable) { }
    try { Http::clearRateLimit('bearer-worker_token'); } catch (Throwable) { }
    @unlink($cookieFile);
}
