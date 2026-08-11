<?php
declare(strict_types=1);

namespace TinyAgent;

use TinyAgent\Tools\ToolExecutor;

final class Factory
{
    public static function queue(): TaskQueue
    {
        return new TaskQueue();
    }

    public static function agent(?TaskQueue $queue = null): Agent
    {
        $policy = new Policy();
        return new Agent($queue ?? self::queue(), new ToolExecutor($policy), $policy, new LlmClient(), new AuditLogger(), new AttachmentStore());
    }
}
