<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

$directory = AGENT_ROOT . '/storage/logs';
$files = 0;
$entries = 0;
foreach (glob($directory . '/*.jsonl') ?: [] as $path) {
    if (!is_file($path) || is_link($path)) { continue; }
    $output = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        try { $entry = TinyAgent\Json::decode($line); }
        catch (Throwable) { continue; }
        if (is_array($entry['request'] ?? null)) {
            $request = $entry['request'];
            if (is_string($request['instruction'] ?? null)) {
                $request['instruction_bytes'] = strlen($request['instruction']);
                $request['instruction_sha256'] = hash('sha256', $request['instruction']);
                unset($request['instruction']);
            }
            if (isset($request['attachment'])) {
                $request['has_attachment'] = $request['attachment'] !== null;
                unset($request['attachment']);
            }
            $entry['request'] = $request;
        }
        if (is_array($entry['plan'] ?? null)) {
            $operations = is_array($entry['plan']['operations'] ?? null) ? $entry['plan']['operations'] : [];
            $entry['operation_count'] = count($operations);
            $entry['operations'] = array_map(static fn(array $operation): array => [
                'tool' => (string) ($operation['tool'] ?? ''),
                'path' => (string) ($operation['path'] ?? ''),
            ], array_filter($operations, 'is_array'));
            unset($entry['plan']);
        }
        if (is_array($entry['result'] ?? null)) {
            $entry['result'] = [
                'change_count' => is_array($entry['result']['changes'] ?? null) ? count($entry['result']['changes']) : 0,
                'backup_count' => is_array($entry['result']['backups'] ?? null) ? count($entry['result']['backups']) : 0,
                'completed_at' => $entry['result']['completed_at'] ?? null,
            ];
        }
        $output[] = TinyAgent\Json::encode($entry);
        $entries++;
    }
    $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($temporary, implode("\n", $output) . ($output === [] ? '' : "\n"), LOCK_EX) === false || !rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('Could not scrub audit log.');
    }
    $files++;
}

fwrite(STDOUT, TinyAgent\Json::encode(['files' => $files, 'entries' => $entries], true) . PHP_EOL);
