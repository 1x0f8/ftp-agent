<?php
declare(strict_types=1);

use TinyAgent\Config;

return [
    'website' => [
        // Keep this outside public/ when editing a separate website.
        'root' => Config::path('SITE_ROOT', AGENT_ROOT . '/sites/website'),
        'allowed_extensions' => ['html', 'htm', 'md', 'markdown', 'json', 'csv', 'txt'],
        'max_file_bytes' => Config::int('MAX_FILE_BYTES', 524288),
    ],
];
