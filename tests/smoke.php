<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\Agent;
use TinyAgent\Policy;
use TinyAgent\Tools\ToolExecutor;

$testRoot = AGENT_ROOT . '/storage/test-site-' . bin2hex(random_bytes(4));
$backupIds = [];

$assert = static function (bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
};

try {
    if (!mkdir($testRoot, 0770, true) && !is_dir($testRoot)) {
        throw new RuntimeException('Could not create the test site.');
    }
    file_put_contents($testRoot . '/page.html', '<p>Old phone</p>');
    putenv('SITE_ROOT=' . $testRoot);
    putenv('APP_KEY=' . str_repeat('k', 32));

    $policy = new Policy();
    $tools = new ToolExecutor($policy);

    $assert($tools->listFiles('website') === ['page.html'], 'File listing failed.');
    $assert($tools->readFile('website', 'page.html') === '<p>Old phone</p>', 'File read failed.');
    $backup = $tools->createBackup(str_repeat('a', 32), 'website', 'page.html');
    $backupIds[] = $backup['id'];
    $result = $tools->replaceText('website', 'page.html', 'Old phone', 'New phone');
    $assert($result['replacements'] === 1, 'Replacement failed.');
    $assert($tools->validate('website', 'page.html')['valid'], 'Validation failed.');
    $tools->restoreBackup($backup['id']);
    $assert($tools->readFile('website', 'page.html') === '<p>Old phone</p>', 'Restore failed.');

    $traversalBlocked = false;
    try { $policy->resolve('website', '../outside.txt'); } catch (RuntimeException) { $traversalBlocked = true; }
    $assert($traversalBlocked, 'Path traversal was not blocked.');

    $agentClass = new ReflectionClass(Agent::class);
    $agent = $agentClass->newInstanceWithoutConstructor();
    $agentClass->getProperty('policy')->setValue($agent, $policy);
    $validatePlan = $agentClass->getMethod('validatePlan');
    $invalidReplaceAllBlocked = false;
    try {
        $validatePlan->invoke($agent, ['target' => 'website'], [
            'summary' => 'Update every matching phone number.',
            'operations' => [[
                'tool' => 'replace_text',
                'path' => 'page.html',
                'old' => 'Old phone',
                'new' => 'New phone',
                'replace_all' => 'false',
            ]],
        ]);
    } catch (RuntimeException) {
        $invalidReplaceAllBlocked = true;
    }
    $assert($invalidReplaceAllBlocked, 'Non-boolean replace_all was not blocked.');

    fwrite(STDOUT, "Smoke tests passed\n");
} finally {
    foreach ($backupIds as $backupId) {
        @unlink(AGENT_ROOT . '/storage/backups/' . $backupId . '.bak');
        @unlink(AGENT_ROOT . '/storage/backups/' . $backupId . '.json');
    }
    @unlink($testRoot . '/page.html');
    @rmdir($testRoot);
}
