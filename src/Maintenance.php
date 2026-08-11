<?php
declare(strict_types=1);

namespace TinyAgent;

final class Maintenance
{
    public function __construct(
        private readonly TaskQueue $queue,
        private readonly AttachmentStore $attachments,
        private readonly AuditLogger $audit,
    ) { }

    /** @return array<string,int> */
    public function prune(): array
    {
        $days = max(1, Config::int('RETENTION_DAYS', 30));
        $cutoffTimestamp = time() - ($days * 86400);
        $cutoff = gmdate('c', $cutoffTimestamp);
        $tasks = $this->queue->pruneTerminalBefore($cutoff);
        $counts = ['tasks' => count($tasks), 'attachments' => 0, 'backups' => 0, 'logs' => 0, 'sessions' => 0, 'rate_limits' => 0];

        foreach ($tasks as $task) {
            if (is_array($task['attachment'] ?? null)) {
                try { $this->attachments->remove($task['attachment']); $counts['attachments']++; }
                catch (\Throwable) { }
            }
        }

        $counts['backups'] = $this->removeOldFiles(AGENT_ROOT . '/storage/backups', $cutoffTimestamp, ['bak', 'json']);
        $counts['logs'] = $this->removeOldFiles(AGENT_ROOT . '/storage/logs', $cutoffTimestamp, ['jsonl']);
        $sessionCutoff = time() - max(3600, Config::int('SESSION_RETENTION_HOURS', 24) * 3600);
        $counts['sessions'] = $this->removeOldFiles(AGENT_ROOT . '/storage/sessions', $sessionCutoff, []);
        $counts['rate_limits'] = $this->removeOldFiles(AGENT_ROOT . '/storage/rate-limits', time() - 86400, ['json']);
        $this->audit->log('retention_pruned', ['counts' => $counts, 'retention_days' => $days]);
        return $counts;
    }

    /** @param list<string> $extensions */
    private function removeOldFiles(string $directory, int $cutoff, array $extensions): int
    {
        if (!is_dir($directory)) { return 0; }
        $removed = 0;
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (!is_file($path) || is_link($path)) { continue; }
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if ($extensions !== [] && !in_array($extension, $extensions, true)) { continue; }
            $modified = filemtime($path);
            if ($modified !== false && $modified < $cutoff && @unlink($path)) { $removed++; }
        }
        return $removed;
    }
}
