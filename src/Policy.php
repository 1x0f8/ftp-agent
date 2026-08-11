<?php
declare(strict_types=1);

namespace TinyAgent;

use RuntimeException;

final class Policy
{
    /** @var array<string,array<string,mixed>> */
    private array $sites;

    public function __construct(?array $sites = null)
    {
        $this->sites = $sites ?? Config::sites();
    }

    /** @return array<string,mixed> */
    public function site(string $target): array
    {
        if (!isset($this->sites[$target])) {
            throw new RuntimeException('Unknown target: ' . $target);
        }
        return $this->sites[$target];
    }

    public function root(string $target): string
    {
        $site = $this->site($target);
        $root = rtrim(str_replace('\\', '/', (string) $site['root']), '/');
        if (!is_dir($root) && !mkdir($root, 0770, true) && !is_dir($root)) {
            throw new RuntimeException('Target root is unavailable.');
        }
        $real = realpath($root);
        if ($real === false) {
            throw new RuntimeException('Target root cannot be resolved.');
        }
        return str_replace('\\', '/', $real);
    }

    public function resolve(string $target, string $relativePath, bool $mustExist = true): string
    {
        $relativePath = str_replace('\\', '/', trim($relativePath));
        if ($relativePath === '' || str_starts_with($relativePath, '/') || preg_match('/^[A-Za-z]:/', $relativePath)) {
            throw new RuntimeException('Path must be relative.');
        }
        $segments = explode('/', $relativePath);
        if (in_array('..', $segments, true) || in_array('', $segments, true)) {
            throw new RuntimeException('Path traversal is not allowed.');
        }
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        $allowed = $this->site($target)['allowed_extensions'] ?? [];
        if (!in_array($extension, $allowed, true)) {
            throw new RuntimeException('File type is not allowed: ' . $extension);
        }

        $root = $this->root($target);
        $path = $root . '/' . implode('/', $segments);
        if (is_link($path)) {
            throw new RuntimeException('Symbolic links are not editable.');
        }
        if ($mustExist) {
            $real = realpath($path);
            if ($real === false || !is_file($real)) {
                throw new RuntimeException('File does not exist: ' . $relativePath);
            }
            $path = str_replace('\\', '/', $real);
        } else {
            $parent = realpath(dirname($path));
            if ($parent === false) {
                throw new RuntimeException('Parent directory does not exist.');
            }
            $path = str_replace('\\', '/', $parent) . '/' . basename($path);
        }
        if ($path !== $root && !str_starts_with($path, $root . '/')) {
            throw new RuntimeException('Path escapes the configured target root.');
        }
        return $path;
    }

    public function relative(string $target, string $absolutePath): string
    {
        $root = $this->root($target);
        $path = str_replace('\\', '/', $absolutePath);
        if (!str_starts_with($path, $root . '/')) {
            throw new RuntimeException('Path is outside the target root.');
        }
        return substr($path, strlen($root) + 1);
    }

    public function assertSize(string $target, string $content): void
    {
        $max = (int) ($this->site($target)['max_file_bytes'] ?? 524288);
        if (strlen($content) > $max) {
            throw new RuntimeException('File exceeds the configured size limit.');
        }
    }
}
