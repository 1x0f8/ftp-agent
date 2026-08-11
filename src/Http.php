<?php
declare(strict_types=1);

namespace TinyAgent;

use RuntimeException;

final class Http
{
    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: camera=(), geolocation=(), microphone=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Cache-Control: no-store');
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (!Config::bool('TRUST_PROXY', false)) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!self::isTrustedProxy($remote)) {
            return false;
        }
        $forwarded = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        return $forwarded === 'https';
    }

    public static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (filter_var($remote, FILTER_VALIDATE_IP) === false) { $remote = 'unknown'; }
        if (!self::isTrustedProxy($remote)) { return $remote; }
        $forwarded = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        return filter_var($forwarded, FILTER_VALIDATE_IP) !== false ? $forwarded : $remote;
    }

    private static function isTrustedProxy(string $remote): bool
    {
        if (!Config::bool('TRUST_PROXY', false)) { return false; }
        $trusted = array_filter(array_map('trim', explode(',', (string) Config::env('TRUSTED_PROXIES', ''))));
        return in_array($remote, $trusted, true);
    }

    /** @param array<string,mixed> $data */
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo Json::encode($data, true);
        exit;
    }

    public static function requireMethod(string ...$allowed): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (!in_array($method, $allowed, true)) {
            header('Allow: ' . implode(', ', $allowed));
            self::json(['error' => 'Method not allowed.'], 405);
        }
    }

    public static function requireBearer(string $envKey): void
    {
        $expected = Config::env($envKey, '');
        if (strlen((string) $expected) < 32) { self::json(['error' => $envKey . ' must contain at least 32 characters.'], 503); }
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $header = is_array($headers) ? (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '') : '';
        }
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches) && hash_equals($expected, trim($matches[1]))) {
            self::clearRateLimit('bearer-' . strtolower($envKey));
            return;
        }
        self::assertRateLimit('bearer-' . strtolower($envKey), 10, 900);
        self::recordRateLimitFailure('bearer-' . strtolower($envKey), 900);
        header('WWW-Authenticate: Bearer');
        self::json(['error' => 'Unauthorized.'], 401);
    }

    /** @return array<string,mixed> */
    public static function jsonBody(): array
    {
        $max = Config::int('MAX_TASK_BYTES', 10000) + 2048;
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > $max) { self::json(['error' => 'Request body is too large.'], 413); }
        $body = file_get_contents('php://input', false, null, 0, $max + 1);
        if (!is_string($body) || strlen($body) > $max) { self::json(['error' => 'Request body is too large.'], 413); }
        try { return Json::decode($body); }
        catch (RuntimeException $e) { self::json(['error' => $e->getMessage()], 400); }
    }

    public static function isAdmin(): bool
    {
        return ($_SESSION['admin_authenticated'] ?? false) === true;
    }

    public static function csrfToken(): string
    {
        if (!is_string($_SESSION['csrf'] ?? null)) { $_SESSION['csrf'] = bin2hex(random_bytes(24)); }
        return $_SESSION['csrf'];
    }

    public static function verifyCsrf(): void
    {
        $actual = (string) ($_POST['csrf'] ?? '');
        $expected = (string) ($_SESSION['csrf'] ?? '');
        if ($expected === '' || !hash_equals($expected, $actual)) { throw new RuntimeException('Invalid CSRF token.'); }
    }

    public static function assertRateLimit(string $scope, int $limit, int $windowSeconds): void
    {
        $record = self::readRateLimit($scope, $windowSeconds);
        if ((int) ($record['count'] ?? 0) >= $limit) {
            $retry = max(1, (int) ($record['reset_at'] ?? time()) - time());
            header('Retry-After: ' . $retry);
            self::json(['error' => 'Too many attempts. Try again later.'], 429);
        }
    }

    public static function recordRateLimitFailure(string $scope, int $windowSeconds): void
    {
        self::updateRateLimit($scope, $windowSeconds, static function (array $record): array {
            $record['count'] = (int) ($record['count'] ?? 0) + 1;
            return $record;
        });
    }

    public static function clearRateLimit(string $scope): void
    {
        $path = self::rateLimitPath($scope);
        if (is_file($path)) { @unlink($path); }
    }

    /** @return array{count:int,reset_at:int} */
    private static function readRateLimit(string $scope, int $windowSeconds): array
    {
        return self::updateRateLimit($scope, $windowSeconds, static fn(array $record): array => $record);
    }

    /** @param callable(array{count:int,reset_at:int}):array{count:int,reset_at:int} $callback @return array{count:int,reset_at:int} */
    private static function updateRateLimit(string $scope, int $windowSeconds, callable $callback): array
    {
        $path = self::rateLimitPath($scope);
        $handle = fopen($path, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Authentication rate limiter is unavailable.');
        }
        try {
            rewind($handle);
            $raw = stream_get_contents($handle);
            $record = ['count' => 0, 'reset_at' => time() + $windowSeconds];
            if (is_string($raw) && $raw !== '') {
                try {
                    $decoded = Json::decode($raw);
                    if ((int) ($decoded['reset_at'] ?? 0) > time()) {
                        $record = ['count' => max(0, (int) ($decoded['count'] ?? 0)), 'reset_at' => (int) $decoded['reset_at']];
                    }
                } catch (RuntimeException) { }
            }
            $record = $callback($record);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, Json::encode($record));
            fflush($handle);
            return $record;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function rateLimitPath(string $scope): string
    {
        $directory = AGENT_ROOT . '/storage/rate-limits';
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Authentication rate limiter is unavailable.');
        }
        $client = self::clientIp();
        $key = (string) Config::env('APP_KEY', '');
        if (strlen($key) < 32) { throw new RuntimeException('APP_KEY must contain at least 32 characters.'); }
        return $directory . '/' . hash_hmac('sha256', $scope . "\n" . $client, $key) . '.json';
    }

    public static function redirect(string $location): never
    {
        header('Location: ' . $location, true, 303);
        exit;
    }
}
