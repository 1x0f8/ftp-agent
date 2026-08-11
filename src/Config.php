<?php
declare(strict_types=1);

namespace TinyAgent;

final class Config
{
    public static function loadEnv(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key) || getenv($key) !== false) {
                continue;
            }
            $value = trim($value);
            if (strlen($value) >= 2 && (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))) {
                $value = substr($value, 1, -1);
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    public static function env(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        return $value === false ? $default : $value;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::env($key);
        return $value !== null && preg_match('/^\d+$/', $value) ? (int) $value : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::env($key);
        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    public static function path(string $key, string $default): string
    {
        $value = trim((string) self::env($key, $default));
        $normalized = str_replace('\\', '/', $value);
        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:\//', $normalized)) {
            return $normalized;
        }
        return AGENT_ROOT . '/' . ltrim($normalized, '/');
    }

    /** @return array<string,array<string,mixed>> */
    public static function sites(): array
    {
        /** @var array<string,array<string,mixed>> $sites */
        $sites = require AGENT_ROOT . '/config/sites.php';
        return $sites;
    }
}
