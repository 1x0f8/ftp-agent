<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

$maintenance = new TinyAgent\Maintenance(
    TinyAgent\Factory::queue(),
    new TinyAgent\AttachmentStore(),
    new TinyAgent\AuditLogger(),
);

fwrite(STDOUT, TinyAgent\Json::encode($maintenance->prune(), true) . PHP_EOL);
