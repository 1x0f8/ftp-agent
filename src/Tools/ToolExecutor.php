<?php
declare(strict_types=1);

namespace TinyAgent\Tools;

use DOMDocument;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use TinyAgent\Config;
use TinyAgent\Json;
use TinyAgent\Policy;

final class ToolExecutor
{
    public function __construct(private readonly Policy $policy)
    {
    }

    /** @return list<string> */
    public function listFiles(string $target, int $limit = 500): array
    {
        $root = $this->policy->root($target);
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) { continue; }
            try {
                $relative = $this->policy->relative($target, $file->getPathname());
                $this->policy->resolve($target, $relative);
                $files[] = str_replace('\\', '/', $relative);
                if (count($files) >= $limit) { break; }
            } catch (RuntimeException) { }
        }
        sort($files, SORT_STRING);
        return $files;
    }

    public function readFile(string $target, string $path): string
    {
        $absolute = $this->policy->resolve($target, $path);
        $size = filesize($absolute);
        $max = (int) ($this->policy->site($target)['max_file_bytes'] ?? 524288);
        if ($size === false || $size > $max) {
            throw new RuntimeException('File is unreadable or exceeds the size limit.');
        }
        $content = file_get_contents($absolute);
        if ($content === false || str_contains($content, "\0")) {
            throw new RuntimeException('File is not readable text.');
        }
        return $content;
    }

    /** @return list<array{path:string,line:int,text:string}> */
    public function searchText(string $target, string $needle, int $limit = 50): array
    {
        if ($needle === '' || strlen($needle) > 500) {
            throw new RuntimeException('Invalid search text.');
        }
        $matches = [];
        foreach ($this->listFiles($target) as $path) {
            $lines = preg_split('/\R/', $this->readFile($target, $path)) ?: [];
            foreach ($lines as $index => $line) {
                if (stripos($line, $needle) !== false) {
                    $matches[] = ['path' => $path, 'line' => $index + 1, 'text' => substr($line, 0, 500)];
                    if (count($matches) >= $limit) { return $matches; }
                }
            }
        }
        return $matches;
    }

    /** @return array{replacements:int,bytes:int} */
    public function replaceText(string $target, string $path, string $old, string $new, bool $replaceAll = false): array
    {
        if ($old === '') { throw new RuntimeException('Replacement search text cannot be empty.'); }
        $content = $this->readFile($target, $path);
        $count = substr_count($content, $old);
        if ($count === 0) { throw new RuntimeException('Expected text was not found in ' . $path); }
        if (!$replaceAll && $count !== 1) {
            throw new RuntimeException('Expected text is ambiguous in ' . $path . '; found ' . $count . ' matches.');
        }
        $updated = $replaceAll ? str_replace($old, $new, $content, $replacements) : $this->replaceOnce($content, $old, $new);
        $replacements = $replaceAll ? $replacements : 1;
        $this->policy->assertSize($target, $updated);
        $this->atomicWrite($this->policy->resolve($target, $path), $updated);
        return ['replacements' => $replacements, 'bytes' => strlen($updated)];
    }

    /** @param list<array{old:string,new:string}> $changes @return array{replacements:int,bytes:int} */
    public function applyPatch(string $target, string $path, array $changes): array
    {
        if ($changes === [] || count($changes) > 20) { throw new RuntimeException('Patch must contain 1 to 20 changes.'); }
        $content = $this->readFile($target, $path);
        foreach ($changes as $change) {
            $old = (string) ($change['old'] ?? '');
            $new = (string) ($change['new'] ?? '');
            if ($old === '' || substr_count($content, $old) !== 1) {
                throw new RuntimeException('Every patch search block must match exactly once in ' . $path);
            }
            $content = $this->replaceOnce($content, $old, $new);
        }
        $this->policy->assertSize($target, $content);
        $this->atomicWrite($this->policy->resolve($target, $path), $content);
        return ['replacements' => count($changes), 'bytes' => strlen($content)];
    }

    /** @return array{replacements:int,bytes:int} */
    public function replaceContent(string $target, string $path, string $content): array
    {
        $this->policy->assertSize($target, $content);
        $this->atomicWrite($this->policy->resolve($target, $path), $content);
        return ['replacements' => 1, 'bytes' => strlen($content)];
    }

    /** @return array{valid:bool,message:string} */
    public function validate(string $target, string $path): array
    {
        $content = $this->readFile($target, $path);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === 'json') {
            try { json_decode($content, true, 64, JSON_THROW_ON_ERROR); }
            catch (\JsonException $e) { return ['valid' => false, 'message' => $e->getMessage()]; }
        }
        if ($extension === 'csv') {
            $stream = fopen('php://temp', 'r+');
            if ($stream === false) { return ['valid' => false, 'message' => 'CSV validator is unavailable.']; }
            fwrite($stream, $content);
            rewind($stream);
            $width = null;
            while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
                if ($row === [null]) { continue; }
                $width ??= count($row);
                if (count($row) !== $width) { fclose($stream); return ['valid' => false, 'message' => 'CSV rows have inconsistent column counts.']; }
            }
            fclose($stream);
        }
        if (in_array($extension, ['html', 'htm'], true) && class_exists(DOMDocument::class)) {
            $previous = libxml_use_internal_errors(true);
            $document = new DOMDocument();
            $ok = $document->loadHTML($content, LIBXML_NONET | LIBXML_NOWARNING);
            $errors = libxml_get_errors();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $fatal = array_filter($errors, static fn(\LibXMLError $e): bool => $e->level >= LIBXML_ERR_FATAL);
            if (!$ok || $fatal !== []) {
                return ['valid' => false, 'message' => trim($fatal ? reset($fatal)->message : 'HTML could not be parsed.')];
            }
        }
        return ['valid' => true, 'message' => 'Validation passed.'];
    }

    /** @return array{id:string,task_id:string,target:string,path:string} */
    public function createBackup(string $taskId, string $target, string $path): array
    {
        $absolute = $this->policy->resolve($target, $path);
        $id = $taskId . '-' . bin2hex(random_bytes(8));
        $directory = AGENT_ROOT . '/storage/backups';
        if (!is_dir($directory)) { mkdir($directory, 0770, true); }
        $backup = $directory . '/' . $id . '.bak';
        if (!copy($absolute, $backup)) { throw new RuntimeException('Could not create backup.'); }
        $key = (string) Config::env('APP_KEY', '');
        if (strlen($key) < 32) { @unlink($backup); throw new RuntimeException('APP_KEY must contain at least 32 characters.'); }
        $meta = ['id' => $id, 'task_id' => $taskId, 'target' => $target, 'path' => $path, 'sha256' => hash_file('sha256', $backup), 'created_at' => gmdate('c')];
        $meta['signature'] = hash_hmac('sha256', Json::encode($meta), $key);
        if (file_put_contents($directory . '/' . $id . '.json', Json::encode($meta, true), LOCK_EX) === false) {
            @unlink($backup);
            throw new RuntimeException('Could not write backup metadata.');
        }
        return ['id' => $id, 'task_id' => $taskId, 'target' => $target, 'path' => $path];
    }

    public function restoreBackup(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}-[a-f0-9]{16}$/', $id)) { throw new RuntimeException('Invalid backup ID.'); }
        $directory = AGENT_ROOT . '/storage/backups';
        $metaPath = $directory . '/' . $id . '.json';
        $backup = $directory . '/' . $id . '.bak';
        if (!is_file($metaPath) || !is_file($backup)) { throw new RuntimeException('Backup not found.'); }
        $meta = Json::decode((string) file_get_contents($metaPath));
        $signature = (string) ($meta['signature'] ?? '');
        unset($meta['signature']);
        $key = (string) Config::env('APP_KEY', '');
        if (strlen($key) < 32 || !hash_equals(hash_hmac('sha256', Json::encode($meta), $key), $signature)) {
            throw new RuntimeException('Backup metadata signature mismatch.');
        }
        if (!hash_equals((string) $meta['sha256'], (string) hash_file('sha256', $backup))) {
            throw new RuntimeException('Backup checksum mismatch.');
        }
        $destination = $this->policy->resolve((string) $meta['target'], (string) $meta['path']);
        $content = file_get_contents($backup);
        if ($content === false) { throw new RuntimeException('Backup is unreadable.'); }
        $this->atomicWrite($destination, $content);
    }

    private function replaceOnce(string $content, string $old, string $new): string
    {
        $position = strpos($content, $old);
        return $position === false ? $content : substr_replace($content, $new, $position, strlen($old));
    }

    private function atomicWrite(string $path, string $content): void
    {
        $tmp = dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $content, LOCK_EX) === false) { throw new RuntimeException('Could not write temporary file.'); }
        @chmod($tmp, fileperms($path) & 0777);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Could not publish atomic file update.');
        }
    }
}
