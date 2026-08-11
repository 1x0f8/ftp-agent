<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\AuditLogger;
use TinyAgent\AttachmentStore;
use TinyAgent\Config;
use TinyAgent\Factory;
use TinyAgent\Http;

Http::securityHeaders();
Http::requireMethod('POST');

$stagedAttachment = null;
$taskCreated = false;
try {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'login') {
        Http::verifyCsrf();
        Http::assertRateLimit('admin-login', 5, 900);
        $expected = Config::env('ADMIN_PASSWORD_HASH', '');
        if ($expected === '') { throw new RuntimeException('ADMIN_PASSWORD_HASH is not configured.'); }
        if (!password_verify((string) ($_POST['password'] ?? ''), $expected)) {
            Http::recordRateLimitFailure('admin-login', 900);
            throw new RuntimeException('Invalid password.');
        }
        Http::clearRateLimit('admin-login');
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        Http::csrfToken();
        Http::redirect('index.php');
    }
    if (!Http::isAdmin()) { throw new RuntimeException('Authentication required.'); }
    Http::verifyCsrf();
    if ($action === 'logout') {
        $_SESSION = [];
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $cookie['path'],
            'domain' => $cookie['domain'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'],
        ]);
        session_destroy();
        Http::redirect('index.php');
    }
    if ($action === 'toggle_theme') {
        $_SESSION['theme'] = ($_SESSION['theme'] ?? 'light') === 'dark' ? 'light' : 'dark';
        Http::redirect('index.php');
    }

    $queue = Factory::queue();
    $audit = new AuditLogger();
    if ($action === 'create') {
        $attachmentStore = new AttachmentStore();
        $stagedAttachment = $attachmentStore->storeUploaded(isset($_FILES['document']) && is_array($_FILES['document']) ? $_FILES['document'] : null);
        $task = $queue->create([
            'type' => 'update_content',
            'instruction' => (string) ($_POST['instruction'] ?? ''),
            'target' => (string) ($_POST['target'] ?? 'website'),
            'approval_required' => isset($_POST['approval_required']),
            'attachment' => $stagedAttachment,
        ]);
        $taskCreated = true;
        $audit->log('task_created', ['task_id' => $task['id'], 'request' => ['type' => $task['type'], 'instruction_bytes' => strlen((string) $task['instruction']), 'instruction_sha256' => hash('sha256', (string) $task['instruction']), 'target' => $task['target'], 'approval_required' => $task['approval_required'], 'has_attachment' => $task['attachment'] !== null], 'source' => 'admin']);
    } else {
        $id = (string) ($_POST['id'] ?? '');
        $task = $queue->get($id) ?? throw new RuntimeException('Task not found.');
        if ($action === 'approve' && $task['status'] === 'awaiting_approval') {
            $queue->update($id, ['status' => 'approved', 'error' => null]);
            $audit->log('task_approved', ['task_id' => $id]);
        } elseif ($action === 'reject' && $task['status'] === 'awaiting_approval') {
            $queue->update($id, ['status' => 'rejected', 'error' => null]);
            $audit->log('task_rejected', ['task_id' => $id]);
        } elseif ($action === 'rollback') {
            Factory::agent($queue)->rollback($id);
        } else {
            throw new RuntimeException('Action is not valid for the current task state.');
        }
    }
    Http::redirect('index.php');
} catch (Throwable $e) {
    if (is_array($stagedAttachment) && !$taskCreated) {
        try { (new AttachmentStore())->remove($stagedAttachment); } catch (Throwable) { }
    }
    $_SESSION['flash_error'] = $e->getMessage();
    Http::redirect('index.php');
}
