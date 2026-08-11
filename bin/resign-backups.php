<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

$key = (string) TinyAgent\Config::env('APP_KEY', '');
if (strlen($key) < 32) {
    throw new RuntimeException('APP_KEY must contain at least 32 characters.');
}

$directory = AGENT_ROOT . '/storage/backups';
$updated = 0;
foreach (glob($directory . '/*.json') ?: [] as $metadataPath) {
    $id = pathinfo($metadataPath, PATHINFO_FILENAME);
    if (!preg_match('/^[a-f0-9]{32}-[a-f0-9]{16}$/', $id)) { continue; }
    $backupPath = $directory . '/' . $id . '.bak';
    if (!is_file($backupPath) || is_link($backupPath) || is_link($metadataPath)) {
        throw new RuntimeException('Backup pair is incomplete or unsafe: ' . $id);
    }
    $metadata = TinyAgent\Json::decode((string) file_get_contents($metadataPath));
    $storedHash = (string) ($metadata['sha256'] ?? '');
    $actualHash = (string) hash_file('sha256', $backupPath);
    if ($storedHash === '' || !hash_equals($storedHash, $actualHash)) {
        throw new RuntimeException('Backup checksum mismatch: ' . $id);
    }
    unset($metadata['signature']);
    $metadata['signature'] = hash_hmac('sha256', TinyAgent\Json::encode($metadata), $key);
    $temporary = $metadataPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($temporary, TinyAgent\Json::encode($metadata, true), LOCK_EX) === false || !rename($temporary, $metadataPath)) {
        @unlink($temporary);
        throw new RuntimeException('Could not update backup metadata: ' . $id);
    }
    $updated++;
}

fwrite(STDOUT, TinyAgent\Json::encode(['resigned' => $updated], true) . PHP_EOL);
