<?php
declare(strict_types=1);

namespace TinyAgent;

final class AuditLogger
{
    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? AGENT_ROOT . '/storage/logs';
        if (!is_dir($this->directory)) {
            mkdir($this->directory, 0770, true);
        }
    }

    /** @param array<string,mixed> $data */
    public function log(string $event, array $data = []): void
    {
        $entry = ['at' => gmdate('c'), 'event' => $event] + $data;
        $path = $this->directory . '/' . gmdate('Y-m-d') . '.jsonl';
        file_put_contents($path, Json::encode($entry) . "\n", FILE_APPEND | LOCK_EX);
    }
}
