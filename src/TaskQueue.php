<?php
declare(strict_types=1);

namespace TinyAgent;

use PDO;
use RuntimeException;
use Throwable;

final class TaskQueue
{
    private ?PDO $pdo = null;
    private string $jsonDirectory;

    public function __construct()
    {
        $storage = AGENT_ROOT . '/storage';
        $this->jsonDirectory = $storage . '/queue';
        if (!is_dir($this->jsonDirectory)) {
            mkdir($this->jsonDirectory, 0770, true);
        }

        if (Config::env('QUEUE_DRIVER', 'sqlite') === 'sqlite' && extension_loaded('pdo_sqlite')) {
            try {
                $this->pdo = new PDO('sqlite:' . $storage . '/tasks.sqlite', null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
                $this->migrate();
            } catch (Throwable) {
                $this->pdo = null;
            }
        }
    }

    private function migrate(): void
    {
        $this->pdo?->exec('CREATE TABLE IF NOT EXISTS tasks (
            id TEXT PRIMARY KEY,
            status TEXT NOT NULL,
            type TEXT NOT NULL,
            instruction TEXT NOT NULL,
            target TEXT NOT NULL,
            approval_required INTEGER NOT NULL,
            attachment TEXT,
            plan TEXT,
            result TEXT,
            error TEXT,
            attempts INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');
        $columns = $this->pdo?->query('PRAGMA table_info(tasks)')->fetchAll() ?: [];
        if (!in_array('attachment', array_column($columns, 'name'), true)) {
            $this->pdo?->exec('ALTER TABLE tasks ADD COLUMN attachment TEXT');
        }
        $this->pdo?->exec('CREATE INDEX IF NOT EXISTS idx_tasks_status_created ON tasks(status, created_at)');
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function create(array $input): array
    {
        $type = (string) ($input['type'] ?? 'update_content');
        $target = (string) ($input['target'] ?? 'website');
        if ($type !== 'update_content') {
            throw new RuntimeException('Unsupported task type.');
        }
        if (!array_key_exists($target, Config::sites())) {
            throw new RuntimeException('Unknown target.');
        }
        if (array_key_exists('approval_required', $input) && !is_bool($input['approval_required'])) {
            throw new RuntimeException('approval_required must be a boolean.');
        }
        $now = gmdate('c');
        $task = [
            'id' => bin2hex(random_bytes(16)),
            'status' => 'queued',
            'type' => $type,
            'instruction' => trim((string) ($input['instruction'] ?? '')),
            'target' => $target,
            'approval_required' => (bool) ($input['approval_required'] ?? true),
            'attachment' => is_array($input['attachment'] ?? null) ? $input['attachment'] : null,
            'plan' => null,
            'result' => null,
            'error' => null,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if ($task['instruction'] === '') {
            throw new RuntimeException('instruction is required');
        }
        if (strlen($task['instruction']) > Config::int('MAX_TASK_BYTES', 10000)) {
            throw new RuntimeException('instruction is too large');
        }

        if ($this->pdo) {
            $stmt = $this->pdo->prepare('INSERT INTO tasks (id,status,type,instruction,target,approval_required,attachment,plan,result,error,attempts,created_at,updated_at) VALUES (:id,:status,:type,:instruction,:target,:approval_required,:attachment,:plan,:result,:error,:attempts,:created_at,:updated_at)');
            $stmt->execute($this->serializeForDb($task));
        } else {
            $this->writeJson($task);
        }
        return $task;
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        if ($this->pdo) {
            $stmt = $this->pdo->prepare('SELECT * FROM tasks WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            return is_array($row) ? $this->hydrate($row) : null;
        }
        $path = $this->jsonDirectory . '/' . $id . '.json';
        return is_file($path) ? Json::decode((string) file_get_contents($path)) : null;
    }

    /** @return list<array<string,mixed>> */
    public function list(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        if ($this->pdo) {
            $stmt = $this->pdo->query('SELECT * FROM tasks ORDER BY created_at DESC LIMIT ' . $limit);
            return array_map(fn(array $row): array => $this->hydrate($row), $stmt->fetchAll());
        }
        $tasks = [];
        foreach (glob($this->jsonDirectory . '/*.json') ?: [] as $path) {
            try { $tasks[] = Json::decode((string) file_get_contents($path)); } catch (Throwable) { }
        }
        usort($tasks, fn(array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return array_slice($tasks, 0, $limit);
    }

    /** @return array<string,mixed>|null */
    public function claimNext(): ?array
    {
        if ($this->pdo) {
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                $row = $this->pdo->query("SELECT * FROM tasks WHERE status IN ('queued','approved') ORDER BY created_at LIMIT 1")->fetch();
                if (!is_array($row)) {
                    $this->pdo->exec('COMMIT');
                    return null;
                }
                $status = $row['status'] === 'approved' ? 'applying' : 'planning';
                $stmt = $this->pdo->prepare('UPDATE tasks SET status=?, attempts=attempts+1, updated_at=? WHERE id=?');
                $stmt->execute([$status, gmdate('c'), $row['id']]);
                $this->pdo->exec('COMMIT');
            } catch (Throwable $e) {
                try { $this->pdo->exec('ROLLBACK'); } catch (Throwable) { }
                throw $e;
            }
            return $this->get((string) $row['id']);
        }

        $lock = fopen($this->jsonDirectory . '/.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock JSON queue.');
        }
        try {
            $candidates = array_filter($this->list(200), fn(array $t): bool => in_array($t['status'] ?? '', ['queued', 'approved'], true));
            usort($candidates, fn(array $a, array $b): int => strcmp((string) $a['created_at'], (string) $b['created_at']));
            if ($candidates === []) { return null; }
            $task = $candidates[0];
            $task['status'] = $task['status'] === 'approved' ? 'applying' : 'planning';
            $task['attempts'] = (int) $task['attempts'] + 1;
            $task['updated_at'] = gmdate('c');
            $this->writeJson($task);
            return $task;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string,mixed> $changes @return array<string,mixed> */
    public function update(string $id, array $changes): array
    {
        $task = $this->get($id) ?? throw new RuntimeException('Task not found.');
        $allowed = ['status', 'plan', 'result', 'error', 'attachment'];
        foreach ($changes as $key => $value) {
            if (in_array($key, $allowed, true)) { $task[$key] = $value; }
        }
        $task['updated_at'] = gmdate('c');
        if ($this->pdo) {
            $stmt = $this->pdo->prepare('UPDATE tasks SET status=:status,attachment=:attachment,plan=:plan,result=:result,error=:error,updated_at=:updated_at WHERE id=:id');
            $stmt->execute([
                'id' => $id, 'status' => $task['status'],
                'attachment' => $task['attachment'] === null ? null : Json::encode($task['attachment']),
                'plan' => $task['plan'] === null ? null : Json::encode($task['plan']),
                'result' => $task['result'] === null ? null : Json::encode($task['result']),
                'error' => $task['error'], 'updated_at' => $task['updated_at'],
            ]);
        } else {
            $this->writeJson($task);
        }
        return $task;
    }

    /** @return list<array<string,mixed>> */
    public function pruneTerminalBefore(string $cutoff): array
    {
        $terminal = ['completed', 'failed', 'rejected', 'rolled_back'];
        if ($this->pdo) {
            $placeholders = implode(',', array_fill(0, count($terminal), '?'));
            $this->pdo->beginTransaction();
            try {
                $select = $this->pdo->prepare("SELECT * FROM tasks WHERE status IN ({$placeholders}) AND updated_at < ?");
                $select->execute([...$terminal, $cutoff]);
                $tasks = array_map(fn(array $row): array => $this->hydrate($row), $select->fetchAll());
                $delete = $this->pdo->prepare("DELETE FROM tasks WHERE status IN ({$placeholders}) AND updated_at < ?");
                $delete->execute([...$terminal, $cutoff]);
                $this->pdo->commit();
                return $tasks;
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
                throw $e;
            }
        }

        $lock = fopen($this->jsonDirectory . '/.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock JSON queue for retention cleanup.');
        }
        try {
            $removed = [];
            foreach (glob($this->jsonDirectory . '/*.json') ?: [] as $path) {
                try { $task = Json::decode((string) file_get_contents($path)); }
                catch (Throwable) { continue; }
                if (in_array((string) ($task['status'] ?? ''), $terminal, true) && strcmp((string) ($task['updated_at'] ?? ''), $cutoff) < 0) {
                    if (@unlink($path)) { $removed[] = $task; }
                }
            }
            return $removed;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string,mixed> $task @return array<string,mixed> */
    private function serializeForDb(array $task): array
    {
        $task['approval_required'] = $task['approval_required'] ? 1 : 0;
        $task['attachment'] = $task['attachment'] === null ? null : Json::encode($task['attachment']);
        return $task;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function hydrate(array $row): array
    {
        $row['approval_required'] = (bool) $row['approval_required'];
        $row['attempts'] = (int) $row['attempts'];
        foreach (['attachment', 'plan', 'result'] as $key) {
            $row[$key] = is_string($row[$key] ?? null) ? Json::decode($row[$key]) : null;
        }
        return $row;
    }

    /** @param array<string,mixed> $task */
    private function writeJson(array $task): void
    {
        $path = $this->jsonDirectory . '/' . $task['id'] . '.json';
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, Json::encode($task, true), LOCK_EX);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Could not write queue item.');
        }
    }
}
