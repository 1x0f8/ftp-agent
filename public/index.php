<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use TinyAgent\Config;
use TinyAgent\Factory;
use TinyAgent\Http;
use TinyAgent\Json;

Http::securityHeaders();
Http::requireMethod('GET');
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$error = (string) ($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_error']);
$statusLabels = [
    'queued' => 'Queued', 'planning' => 'Planning', 'awaiting_approval' => 'Needs approval',
    'approved' => 'Approved', 'applying' => 'Publishing', 'completed' => 'Completed',
    'failed' => 'Failed', 'rejected' => 'Rejected', 'rolled_back' => 'Rolled back',
];
$formatDate = static function (mixed $value): string {
    try { return (new DateTimeImmutable((string) $value))->format('M j, Y - H:i'); }
    catch (Throwable) { return (string) $value; }
};
$theme = ($_SESSION['theme'] ?? 'light') === 'dark' ? 'dark' : 'light';
?><!doctype html>
<html lang="en" data-theme="<?= $escape($theme) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>FTP Agent</title>
  <style>
    :root {
      --night: #152019;
      --night-soft: #1b2820;
      --ink: #142219;
      --muted: #69756c;
      --paper: #f4f5f2;
      --surface: #ffffff;
      --line: #dfe3de;
      --line-dark: rgba(255,255,255,.16);
      --lime: #8db783;
      --lime-dark: #638b6a;
      --success: #1f754c;
      --warning: #8a5b08;
      --danger: #b42318;
      --radius: 12px;
    }
    * { box-sizing: border-box; }
    html { background: var(--paper); }
    body { margin: 0; min-height: 100vh; color: var(--ink); background: var(--paper); font: 15px/1.55 Arial, Helvetica, sans-serif; }
    button, input, textarea, select { font: inherit; }
    button { cursor: pointer; }
    .shell { width: min(1180px, calc(100% - 40px)); margin: 0 auto; }
    .topbar { height: 68px; display: flex; align-items: center; justify-content: space-between; }
    .wordmark { color: var(--ink); font-size: 16px; font-weight: 700; letter-spacing: -.01em; }
    .wordmark small { display: block; margin-top: 1px; color: var(--muted); font: 10px/1.2 Arial, Helvetica, sans-serif; letter-spacing: 0; font-weight: 400; }
    .top-actions { display: flex; align-items: center; gap: 8px; }
    .btn { min-height: 38px; border: 0; border-radius: 7px; padding: 8px 13px; display: inline-flex; align-items: center; justify-content: center; gap: 8px; font-size: 13px; font-weight: 700; transition: background-color .15s ease, border-color .15s ease; }
    .btn:hover { transform: none; }
    .btn:focus-visible, .control:focus-visible, summary:focus-visible { outline: 3px solid var(--lime-dark); outline-offset: 3px; }
    .btn-primary { color: #fff; background: #356247; }
    .btn-primary:hover { background: #294f38; }
    .btn-secondary { color: var(--ink); background: transparent; border: 1px solid #cbd3c8; }
    .btn-danger { color: var(--danger); background: transparent; border: 1px solid #e8bdb8; }
    .btn-quiet { color: #435047; background: transparent; border: 1px solid #cbd3c8; }
    .inline { display: inline; }
    .command-hero { min-height: 176px; display: flex; align-items: center; color: #f5f8f2; background: var(--night); border-radius: var(--radius) var(--radius) 0 0; }
    .command-hero::before { display: none; }
    .hero-inner { width: 100%; padding: 28px 32px; display: grid; grid-template-columns: minmax(0,1fr) auto; gap: 32px; align-items: center; }
    .kicker { margin: 0 0 8px; color: #a9c6ae; font: 700 10px/1.2 Arial, Helvetica, sans-serif; text-transform: uppercase; letter-spacing: .08em; }
    .command-hero h1 { max-width: 720px; margin: 0; font-size: 36px; line-height: 1.05; letter-spacing: -.035em; font-weight: 700; }
    .hero-copy { max-width: 580px; margin: 10px 0 0; color: rgba(245,248,242,.7); font-size: 14px; }
    .hero-metrics { min-width: 330px; display: grid; grid-template-columns: repeat(3,1fr); }
    .hero-metric { min-height: 70px; padding: 10px 18px; border-left: 1px solid var(--line-dark); display: flex; flex-direction: column; justify-content: center; gap: 2px; }
    .hero-metric strong { font-size: 23px; line-height: 1; letter-spacing: -.02em; }
    .hero-metric span { color: rgba(245,248,242,.6); font: 600 10px/1.2 Arial, Helvetica, sans-serif; text-transform: none; letter-spacing: 0; }
    .workspace { display: grid; grid-template-columns: minmax(340px, 420px) minmax(0,1fr); background: var(--surface); border: 1px solid var(--line); border-top: 0; border-radius: 0 0 var(--radius) var(--radius); overflow: hidden; margin-bottom: 60px; }
    .composer { padding: 30px; background: #f7f8f5; border-right: 1px solid var(--line); }
    .composer-head, .stream-head { margin-bottom: 24px; }
    .section-label { margin: 0 0 6px; color: #4c7057; font: 700 10px/1.2 Arial, Helvetica, sans-serif; text-transform: uppercase; letter-spacing: .06em; }
    .composer h2, .stream h2 { margin: 0; font-size: 23px; line-height: 1.15; letter-spacing: -.025em; }
    .section-copy { margin: 8px 0 0; color: var(--muted); font-size: 14px; }
    .field { display: block; margin: 18px 0; }
    .field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .label { display: block; margin: 0 0 7px; font-size: 12px; font-weight: 800; }
    .control { width: 100%; color: var(--ink); background: rgba(255,255,255,.65); border: 1px solid #cbd5c9; border-radius: 7px; padding: 12px 13px; outline: none; transition: background-color .15s ease, border-color .15s ease; }
    .control:focus { background: #fff; border-color: #668a6f; }
    textarea.control { min-height: 148px; resize: vertical; }
    .read-control { min-height: 46px; display: flex; align-items: center; color: #4b584f; }
    .hint { display: block; margin-top: 7px; color: var(--muted); font-size: 11px; }
    .upload { display: block; padding: 15px; border: 1px dashed #9dad9e; background: rgba(255,255,255,.38); border-radius: 6px; transition: background-color .15s ease, border-color .15s ease; }
    .upload:hover { background: rgba(255,255,255,.75); border-color: #5f8067; }
    .upload-title { display: block; font-weight: 800; }
    .upload-copy { display: block; margin: 3px 0 11px; color: var(--muted); font-size: 11px; }
    .upload input { width: 100%; font-size: 11px; }
    .check-row { display: flex; align-items: flex-start; gap: 10px; margin-top: 19px; padding-top: 18px; border-top: 1px solid #d3dcd1; }
    .check-row input { margin-top: 3px; accent-color: #376449; }
    .check-copy strong { display: block; font-size: 12px; }
    .check-copy span { display: block; margin-top: 2px; color: var(--muted); font-size: 11px; }
    .submit { width: 100%; margin-top: 24px; }
    .stream { min-width: 0; padding: 30px 34px 38px; }
    .stream-head { display: flex; align-items: end; justify-content: space-between; gap: 20px; }
    .stream-filter { color: var(--muted); font: 700 10px/1.2 Consolas, "Courier New", monospace; text-transform: uppercase; letter-spacing: .1em; }
    .task-list { border-top: 1px solid var(--line); }
    .task-row { padding: 22px 0; border-bottom: 1px solid var(--line); }
    .task-row:last-child { border-bottom: 0; }
    .task-top { display: flex; align-items: center; justify-content: space-between; gap: 18px; }
    .task-meta { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .status, .target { display: inline-flex; align-items: center; min-height: 23px; padding: 4px 7px; border-radius: 4px; font: 700 10px/1.2 Arial, Helvetica, sans-serif; text-transform: none; letter-spacing: 0; }
    .status { color: #455249; background: #e9ede7; }
    .status-completed { color: #135d38; background: #dcf1e3; }
    .status-awaiting_approval, .status-approved { color: #795007; background: #fff0c9; }
    .status-failed { color: #9d2018; background: #fbe4e1; }
    .status-rejected, .status-rolled_back { color: #5e665f; background: #e8ebe7; }
    .status-planning, .status-applying, .status-queued { color: #214e31; background: #dceadc; }
    .target { color: #667069; background: transparent; border: 1px solid #d3dad1; }
    .time { color: #7b857e; font: 11px/1.2 Consolas, "Courier New", monospace; white-space: nowrap; }
    .instruction { max-width: 690px; margin: 12px 0 7px; font-size: 16px; line-height: 1.4; letter-spacing: 0; font-weight: 700; }
    .task-id { color: #919992; font: 10px/1.4 Consolas, "Courier New", monospace; overflow-wrap: anywhere; }
    .attachment { margin-top: 15px; padding: 11px 0; display: flex; align-items: center; gap: 12px; border-top: 1px solid #edf0eb; border-bottom: 1px solid #edf0eb; }
    .file-type { min-width: 46px; color: #244632; font: 800 10px/1 Consolas, "Courier New", monospace; }
    .attachment strong { display: block; font-size: 12px; }
    .attachment span { display: block; margin-top: 2px; color: var(--muted); font-size: 10px; }
    .plan { margin-top: 14px; padding-left: 13px; border-left: 2px solid var(--lime-dark); }
    .plan strong { display: block; font-size: 12px; }
    .operation { margin-top: 4px; color: var(--muted); font: 10px/1.4 Consolas, "Courier New", monospace; }
    .notice { margin-top: 14px; padding: 11px 13px; border-left: 3px solid var(--danger); color: #8d1d16; background: #fff1f0; font-size: 12px; }
    .actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 16px; }
    details { margin-top: 15px; }
    summary { width: max-content; max-width: 100%; color: #58645b; cursor: pointer; font: 800 10px/1.4 Consolas, "Courier New", monospace; text-transform: uppercase; letter-spacing: .08em; }
    pre { max-height: 330px; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; margin: 12px 0 0; padding: 16px; color: #dfe9df; background: var(--night-soft); border-radius: 8px; font: 10px/1.6 Consolas, "Courier New", monospace; }
    .empty { padding: 60px 20px; color: var(--muted); text-align: center; }
    .flash { margin: 0 0 18px; padding: 13px 16px; color: #8f1d16; background: #fff1f0; border-left: 3px solid var(--danger); }
    .login-page { min-height: 100vh; display: grid; grid-template-columns: minmax(0,1.35fr) minmax(360px,.65fr); background: var(--night); }
    .login-visual { min-height: 100vh; position: relative; display: flex; align-items: center; padding: 58px; color: #fff; background: var(--night); }
    .login-visual::before { display: none; }
    .login-statement { position: relative; max-width: 720px; }
    .login-statement h1 { margin: 0; font-size: clamp(40px, 5vw, 64px); line-height: 1; letter-spacing: -.045em; }
    .login-statement p { max-width: 520px; margin: 18px 0 0; color: rgba(255,255,255,.7); font-size: 16px; }
    .login-panel { display: grid; place-items: center; padding: 44px; background: #f6f7f2; }
    .login-card { width: min(390px,100%); }
    .login-card .wordmark { margin-bottom: 78px; }
    .login-card h2 { margin: 0; font-size: 34px; letter-spacing: -.05em; }
    .login-card .section-copy { margin-bottom: 30px; }
    .login-card .control { padding: 14px; background: #fff; }
    .login-card .btn { width: 100%; margin-top: 12px; }
    .login-note { margin-top: 24px; color: #879189; font: 10px/1.5 Consolas, "Courier New", monospace; }
    html[data-theme="dark"] { color-scheme: dark; --ink: #edf2ed; --muted: #9ca69e; --paper: #101512; --surface: #151c17; --line: #303a32; --lime: #9cbea2; --lime-dark: #72917a; }
    html[data-theme="dark"] body { background: var(--paper); }
    html[data-theme="dark"] .btn-secondary { color: #e8eee8; border-color: #3b4a3e; }
    html[data-theme="dark"] .workspace { background: var(--surface); }
    html[data-theme="dark"] .composer { background: #18201a; }
    html[data-theme="dark"] .section-label { color: var(--lime); }
    html[data-theme="dark"] .control { color: #ecf2ec; background: #0e1911; border-color: #38473b; }
    html[data-theme="dark"] .control:focus { background: #152219; border-color: #88ae7e; }
    html[data-theme="dark"] .read-control { color: #aeb9b0; }
    html[data-theme="dark"] .upload { background: #0d1810; border-color: #526357; }
    html[data-theme="dark"] .upload:hover { background: #18251b; border-color: #8aa184; }
    html[data-theme="dark"] .check-row { border-color: #2c3a2f; }
    html[data-theme="dark"] .status { color: #c4cec6; background: #253128; }
    html[data-theme="dark"] .status-completed { color: #a6e7be; background: #173525; }
    html[data-theme="dark"] .status-awaiting_approval,
    html[data-theme="dark"] .status-approved { color: #f2d083; background: #3a3018; }
    html[data-theme="dark"] .status-failed { color: #f1a39d; background: #3a201f; }
    html[data-theme="dark"] .status-rejected,
    html[data-theme="dark"] .status-rolled_back { color: #bec8c0; background: #28312a; }
    html[data-theme="dark"] .status-planning,
    html[data-theme="dark"] .status-applying,
    html[data-theme="dark"] .status-queued { color: #bdd6c1; background: #243229; }
    html[data-theme="dark"] .target { color: #aeb9b0; border-color: #39453c; }
    html[data-theme="dark"] .time,
    html[data-theme="dark"] .task-id { color: #849087; }
    html[data-theme="dark"] .attachment { border-color: #202d23; }
    html[data-theme="dark"] .file-type { color: var(--lime); }
    html[data-theme="dark"] .btn-quiet { color: #dce6dd; border-color: #405044; }
    html[data-theme="dark"] pre { background: #050b07; }
    html[data-theme="dark"] .flash { color: #f4b2ad; background: #331c1b; }
    @media (max-width: 900px) {
      .shell { width: min(100% - 24px, 720px); }
      .hero-inner { grid-template-columns: 1fr; padding: 26px 28px; }
      .hero-metrics { grid-template-columns: repeat(3,1fr); min-width: 0; }
      .hero-metric { display: block; }
      .hero-metric span { display: block; margin-top: 4px; }
      .workspace { grid-template-columns: 1fr; }
      .composer { border-right: 0; border-bottom: 1px solid var(--line); }
      .login-page { grid-template-columns: 1fr; }
      .login-visual { min-height: 44vh; padding: 34px; }
      .login-panel { padding: 42px 24px; }
      .login-card .wordmark { margin-bottom: 42px; }
    }
    @media (max-width: 560px) {
      .shell { width: calc(100% - 16px); }
      .topbar { height: 68px; }
      .wordmark { font-size: 14px; }
      .wordmark small { font-size: 8px; }
      .top-actions { gap: 6px; }
      .top-actions .btn { min-height: 38px; padding: 8px 11px; font-size: 11px; white-space: nowrap; }
      .command-hero { min-height: 230px; }
      .command-hero h1 { font-size: 32px; }
      .hero-inner { padding: 24px 22px; gap: 22px; }
      .hero-copy { font-size: 14px; }
      .hero-metrics { grid-template-columns: repeat(3,1fr); gap: 8px; }
      .hero-metric { padding-top: 9px; }
      .hero-metric { border-left: 0; border-top: 1px solid var(--line-dark); padding-left: 0; }
      .hero-metric strong { font-size: 20px; }
      .hero-metric span { font-size: 8px; }
      .composer, .stream { padding: 30px 22px 34px; }
      .field-grid { grid-template-columns: 1fr; }
      .stream-head, .task-top { align-items: flex-start; }
      .task-top { display: block; }
      .time { display: block; margin-top: 10px; }
      .instruction { font-size: 16px; }
      .login-visual { min-height: 48vh; padding: 28px 22px; }
      .login-statement h1 { font-size: 40px; }
    }
  </style>
</head>
<body>
<?php if (!Http::isAdmin()): ?>
  <main class="login-page">
    <section class="login-visual" aria-labelledby="welcome-title">
      <div class="login-statement">
        <p class="kicker">FTP Agent / secure operations</p>
        <h1 id="welcome-title">Manage your webspace.</h1>
        <p>Create content tasks, review proposed edits, and publish approved changes.</p>
      </div>
    </section>
    <section class="login-panel" aria-labelledby="signin-title">
      <div class="login-card">
        <div class="wordmark">FTP Agent<small>Webspace operations</small></div>
        <h2 id="signin-title">Welcome back</h2>
        <p class="section-copy">Sign in to manage content tasks and review proposed changes.</p>
        <?php if ($error !== ''): ?><p class="flash"><?= $escape($error) ?></p><?php endif; ?>
        <form method="post" action="action.php">
          <input type="hidden" name="action" value="login">
          <input type="hidden" name="csrf" value="<?= $escape(Http::csrfToken()) ?>">
          <label class="field" for="password"><span class="label">Admin password</span><input class="control" id="password" type="password" name="password" required autofocus autocomplete="current-password"></label>
          <button class="btn btn-primary" type="submit">Sign in securely</button>
        </form>
        <p class="login-note">Private admin area · HTTPS recommended</p>
      </div>
    </section>
  </main>
<?php else:
  $csrf = Http::csrfToken();
  $queue = Factory::queue();
  $tasks = $queue->list();
  $active = count(array_filter($tasks, static fn(array $task): bool => in_array($task['status'], ['queued','planning','awaiting_approval','approved','applying'], true)));
  $done = count(array_filter($tasks, static fn(array $task): bool => $task['status'] === 'completed'));
  $pendingApproval = count(array_filter($tasks, static fn(array $task): bool => $task['status'] === 'awaiting_approval'));
?>
  <div class="shell">
    <header class="topbar">
      <div class="wordmark">FTP Agent<small>Webspace operations</small></div>
      <div class="top-actions">
        <form class="inline" method="post" action="action.php"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="action" value="toggle_theme"><button class="btn btn-secondary" type="submit" aria-pressed="<?= $theme === 'dark' ? 'true' : 'false' ?>"><?= $theme === 'dark' ? 'Light mode' : 'Dark mode' ?></button></form>
        <form class="inline" method="post" action="action.php"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="action" value="logout"><button class="btn btn-secondary" type="submit">Sign out</button></form>
      </div>
    </header>

    <?php if ($error !== ''): ?><p class="flash"><?= $escape($error) ?></p><?php endif; ?>

    <main>
      <section class="command-hero" aria-labelledby="page-title">
        <div class="hero-inner">
          <div>
            <p class="kicker">Webspace administration</p>
            <h1 id="page-title">Content operations</h1>
            <p class="hero-copy">Create tasks, review changes, and manage published content.</p>
          </div>
          <div class="hero-metrics" aria-label="Task summary">
            <div class="hero-metric"><strong><?= $active ?></strong><span>Active</span></div>
            <div class="hero-metric"><strong><?= $pendingApproval ?></strong><span>To review</span></div>
            <div class="hero-metric"><strong><?= $done ?></strong><span>Completed</span></div>
          </div>
        </div>
      </section>

      <div class="workspace">
        <section class="composer" aria-labelledby="composer-title">
          <div class="composer-head">
            <p class="section-label">New task</p>
            <h2 id="composer-title">Prepare a content task</h2>
            <p class="section-copy">Describe the outcome and attach the newest source when the existing document should be replaced.</p>
          </div>
          <form method="post" action="action.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="create">
            <div class="field-grid">
              <label class="field"><span class="label">Target webspace</span><select class="control" name="target"><?php foreach (array_keys(Config::sites()) as $target): ?><option><?= $escape($target) ?></option><?php endforeach; ?></select></label>
              <div class="field"><span class="label">Operation</span><div class="control read-control">Update content</div></div>
            </div>
            <label class="field" for="instruction"><span class="label">What should change?</span><textarea class="control" id="instruction" name="instruction" rows="6" maxlength="<?= Config::int('MAX_TASK_BYTES',10000) ?>" placeholder="Example: Replace contact.html with the attached document, or use its pricing details to update the existing page." required></textarea><span class="hint">Name the target file and explain how the attached information should be used.</span></label>
            <label class="field upload" for="document"><span class="upload-title">Attach the newest source</span><span class="upload-copy">HTML, Markdown, JSON, CSV or TXT · max <?= (int) ceil(Config::int('MAX_UPLOAD_BYTES',262144) / 1024) ?> KB</span><input id="document" type="file" name="document" accept=".html,.htm,.md,.markdown,.json,.csv,.txt,text/plain,text/html,text/markdown,application/json,text/csv"></label>
            <label class="check-row"><input type="checkbox" name="approval_required" checked><span class="check-copy"><strong>Review before publishing</strong><span>The agent prepares an exact plan and waits for approval.</span></span></label>
            <button class="btn btn-primary submit" type="submit">Prepare task</button>
          </form>
        </section>

        <section class="stream" aria-labelledby="stream-title">
          <div class="stream-head">
            <div><p class="section-label">Task history</p><h2 id="stream-title">Recent operations</h2></div>
            <div class="stream-filter"><?= count($tasks) ?> total tasks</div>
          </div>
          <div class="task-list">
          <?php if ($tasks === []): ?><div class="empty">No operations yet. Prepare the first task from the command panel.</div><?php endif; ?>
          <?php foreach ($tasks as $task):
            $status = (string) $task['status'];
            $attachment = is_array($task['attachment'] ?? null) ? $task['attachment'] : null;
          ?>
            <article class="task-row">
              <div class="task-top">
                <div class="task-meta"><span class="status status-<?= $escape($status) ?>"><?= $escape($statusLabels[$status] ?? ucfirst($status)) ?></span><span class="target"><?= $escape($task['target']) ?></span></div>
                <time class="time"><?= $escape($formatDate($task['created_at'])) ?></time>
              </div>
              <div class="instruction"><?= nl2br($escape($task['instruction'])) ?></div>
              <div class="task-id">#<?= $escape($task['id']) ?></div>
              <?php if ($attachment): ?><div class="attachment"><span class="file-type"><?= $escape(strtoupper((string) $attachment['extension'])) ?></span><div><strong><?= $escape($attachment['name']) ?></strong><span><?= number_format(((int) $attachment['size']) / 1024, 1) ?> KB · attached source</span></div></div><?php endif; ?>
              <?php if (is_array($task['plan'])): ?><div class="plan"><strong><?= $escape($task['plan']['summary'] ?? 'Proposed changes') ?></strong><?php foreach (($task['plan']['operations'] ?? []) as $operation): ?><div class="operation"><?= $escape($operation['tool'] ?? 'edit') ?> / <?= $escape($operation['path'] ?? '') ?></div><?php endforeach; ?></div><?php endif; ?>
              <?php if ($task['error']): ?><div class="notice"><?= $escape($task['error']) ?></div><?php endif; ?>
              <?php if ($status === 'awaiting_approval'): ?><div class="actions"><form class="inline" method="post" action="action.php"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="id" value="<?= $escape($task['id']) ?>"><button class="btn btn-primary" name="action" value="approve">Approve plan</button><button class="btn btn-danger" name="action" value="reject">Reject</button></form></div>
              <?php elseif ($status === 'completed'): ?><div class="actions"><form class="inline" method="post" action="action.php"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="id" value="<?= $escape($task['id']) ?>"><button class="btn btn-quiet" name="action" value="rollback">Roll back changes</button></form></div><?php endif; ?>
              <?php if (is_array($task['plan']) || is_array($task['result'])): ?><details><summary>Technical details</summary><pre><?= $escape(Json::encode(['plan' => $task['plan'], 'result' => $task['result']], true)) ?></pre></details><?php endif; ?>
            </article>
          <?php endforeach; ?>
          </div>
        </section>
      </div>
    </main>
  </div>
<?php endif; ?>
</body>
</html>
