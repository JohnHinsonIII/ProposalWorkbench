<?php
/*
 * Proposal Workbench — PHP/SQLite build (Phase 1)
 * ------------------------------------------------
 * GENERATED FILE when found at php/index.php — edit tools/server.php (server) or
 * index.html (app), then run:  python3 tools/build_php.py
 *
 * Deploy: copy php/index.php to a PHP 8.1+ host with pdo_sqlite. On first request it
 * creates data/ (SQLite + uploads) and logs/, each protected by .htaccess.
 *
 * Phase 1 design: the server owns authentication, users/roles, proposal storage
 * (one JSON document per proposal with optimistic version locking), original file
 * uploads, the activity log and the email queue. Parsing, shredding, diffing and gap
 * checks still run in the browser. Every save is permission-checked here by action.
 */
declare(strict_types=1);

/* ---------------- Configuration ---------------- */
const DEMO_MODE        = true;               // true: user picker, no passwords, no lockout
const DEFAULT_PASSWORD = 'ChangeMe!2026';    // seeded users' password when DEMO_MODE = false
const MAIL_ENABLED     = false;              // true: send queued notifications with mail()
const MAIL_FROM        = 'proposal-workbench@example.com';
const MAX_UPLOAD_MB    = 50;
const MAX_PROJECT_MB   = 25;
const LOGIN_MAX_FAILS  = 10;                 // per IP per 15 minutes (ignored in DEMO_MODE)

define('BASE', __DIR__);
define('DATA', BASE . '/data');
define('LOGS', BASE . '/logs');

const ROLES = ['Admin','Proposal Manager','Volume Lead','Writer','Pricer','Reviewer','Viewer'];
const PERMS = [
  'manageUsers'    => ['Admin'],
  'manageProjects' => ['Admin','Proposal Manager'],
  'ingest'         => ['Admin','Proposal Manager'],
  'applyAmend'     => ['Admin','Proposal Manager'],
  'editMatrix'     => ['Admin','Proposal Manager','Volume Lead'],
  'editOutline'    => ['Admin','Proposal Manager','Volume Lead'],
  'write'          => ['Admin','Proposal Manager','Volume Lead','Writer'],
  'price'          => ['Admin','Proposal Manager','Pricer'],
  'review'         => ['Admin','Proposal Manager','Volume Lead','Reviewer'],
  'themes'         => ['Admin','Proposal Manager','Volume Lead'],
  'qa'             => ['Admin','Proposal Manager','Volume Lead'],
];
// Browser action => permission required to save its result. '*' = any role except Viewer.
const ACTION_PERM = [
  'docs.ingest'=>'ingest','docs.delete'=>'ingest','facts.update'=>'ingest','project.touch'=>'ingest','projects.rename'=>'manageProjects',
  'reqs.add'=>'editMatrix','reqs.relink'=>'editMatrix','reqs.update'=>'*',
  'outline.generate'=>'editOutline','outline.update'=>'editOutline','outline.add'=>'editOutline','outline.home'=>'editOutline','outline.delete'=>'editOutline',
  'drafts.save'=>'write','amend.apply'=>'applyAmend','amend.discard'=>'applyAmend','amend.ack'=>'applyAmend',
  'qa.save'=>'qa','qa.delete'=>'qa','themes.save'=>'themes','themes.delete'=>'themes',
  'pricing.rates'=>'price','pricing.lcat'=>'price','pricing.lcatDelete'=>'price','pricing.staff'=>'price','pricing.staffDelete'=>'price',
  'reviews.save'=>'review','reviews.delete'=>'review',
  'settings.update'=>'*','mail.markSent'=>'*','matrix.exported'=>'*','report.exported'=>'*',
];

const SCHEMA_SQL = <<<'SQL'
CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY, name TEXT NOT NULL, email TEXT UNIQUE, role TEXT NOT NULL, password_hash TEXT, created_at TEXT);
CREATE TABLE IF NOT EXISTS projects (id TEXT PRIMARY KEY, name TEXT, version INTEGER NOT NULL DEFAULT 1, json TEXT NOT NULL, created_at TEXT, updated_at TEXT, updated_by TEXT);
CREATE TABLE IF NOT EXISTS uploads (id TEXT PRIMARY KEY, project_id TEXT, name TEXT, kind TEXT, path TEXT, size INTEGER, uploaded_at TEXT, uploaded_by TEXT);
CREATE TABLE IF NOT EXISTS activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT, user_id TEXT, project_id TEXT, action TEXT, detail TEXT);
CREATE TABLE IF NOT EXISTS mail_queue (id TEXT PRIMARY KEY, project_id TEXT, ts TEXT, to_user TEXT, to_email TEXT, subject TEXT, body TEXT, status TEXT, sent_at TEXT);
CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT, ts INTEGER);
CREATE INDEX IF NOT EXISTS ix_log_project ON activity_log(project_id, ts);
SQL;

/* ---------------- Infrastructure ---------------- */
function now_iso(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function uid(string $p): string { return $p . '_' . bin2hex(random_bytes(6)); }
function applog(string $m): void { @file_put_contents(LOGS . '/app.log', date('c') . ' ' . $m . "\n", FILE_APPEND | LOCK_EX); }
function boot_dirs(): void {
  foreach ([DATA, DATA . '/uploads', LOGS] as $d) if (!is_dir($d)) mkdir($d, 0750, true);
  foreach ([DATA, LOGS] as $d) { $h = $d . '/.htaccess'; if (!file_exists($h)) file_put_contents($h, "Require all denied\nDeny from all\n"); }
}
function db(): PDO {
  static $pdo = null; if ($pdo) return $pdo;
  $pdo = new PDO('sqlite:' . DATA . '/workbench.sqlite');
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
  $pdo->exec(SCHEMA_SQL);
  if (!(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()) seed($pdo);
  return $pdo;
}
function q(string $sql, array $args = []): PDOStatement { $s = db()->prepare($sql); $s->execute($args); return $s; }
function seed(PDO $pdo): void {
  $users = [['Demo Admin','admin@example.com','Admin'],['Pat Rivera','pat.rivera@example.com','Proposal Manager'],['Sam Lee','sam.lee@example.com','Volume Lead'],
            ['Alex Kim','alex.kim@example.com','Writer'],['Jordan Diaz','jordan.diaz@example.com','Pricer'],['Morgan Shaw','morgan.shaw@example.com','Reviewer']];
  $hash = password_hash(DEFAULT_PASSWORD, PASSWORD_DEFAULT);
  $s = $pdo->prepare('INSERT INTO users(id,name,email,role,password_hash,created_at) VALUES(?,?,?,?,?,?)');
  foreach ($users as [$n, $e, $r]) $s->execute([uid('u'), $n, $e, $r, $hash, now_iso()]);
  create_project('New Proposal', null, $pdo);
  applog('Database seeded');
}
function blank_project(string $name): array {
  $l = [];
  foreach ([['Program Manager','Principal',95],['Solution Architect','Senior',88],['Senior Systems Engineer','Senior',78],['Systems Engineer','Mid',62],
            ['Business Analyst','Mid',58],['QA/Test Analyst','Mid',55],['Junior Developer','Junior',45],['508 Accessibility Specialist','Senior',70]] as [$n, $lv, $r])
    $l[] = ['id' => uid('l'), 'name' => $n, 'level' => $lv, 'rate' => $r];
  return ['id' => uid('p'), 'name' => $name ?: 'New Proposal', 'created' => now_iso(), 'reqSeq' => 0, 'docs' => [], 'baseline' => [], 'facts' => new stdClass(),
    'reqs' => [], 'outline' => [], 'drafts' => new stdClass(), 'themes' => [], 'lcats' => $l, 'staffing' => [],
    'rates' => ['fringe' => 30, 'oh' => 20, 'ga' => 10, 'fee' => 8, 'esc' => 3, 'optYears' => 4],
    'reviews' => [], 'amendments' => [], 'qa' => [], 'log' => [], 'mail' => [], 'settings' => ['wpp' => 500]];
}
// $json is a decoded object (json_decode without assoc) so empty {} maps stay objects.
function create_project(string $name, ?object $json = null, ?PDO $pdo = null): string {
  $p = $json ?: (object)blank_project($name); $p->id = uid('p'); if ($name !== '') $p->name = $name;
  ($pdo ?: db())->prepare('INSERT INTO projects(id,name,version,json,created_at,updated_at,updated_by) VALUES(?,?,1,?,?,?,?)')
    ->execute([$p->id, $p->name ?? 'Proposal', json_encode($p, JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $_SESSION['uid'] ?? null]);
  return $p->id;
}
function activity(string $action, string $detail = '', ?string $pid = null): void {
  q('INSERT INTO activity_log(ts,user_id,project_id,action,detail) VALUES(?,?,?,?,?)', [now_iso(), $_SESSION['uid'] ?? null, $pid, $action, mb_substr($detail, 0, 500)]);
}

/* ---------------- Auth & permissions ---------------- */
function me(): ?array {
  static $cache = false; if ($cache !== false) return $cache;
  $cache = empty($_SESSION['uid']) ? null : (q('SELECT id,name,email,role FROM users WHERE id=?', [$_SESSION['uid']])->fetch() ?: null);
  return $cache;
}
function can(string $perm): bool { $m = me(); return $m && in_array($m['role'], PERMS[$perm] ?? [], true); }
function need(string $perm): void { if (!can($perm)) fail('Your role cannot do this.', 403); }
function need_login(): void { if (!me()) fail('Please sign in.', 401); }
function fail(string $msg, int $code = 400): void { http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function ok(array $data = []): void { echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }

function state(): array {
  $m = me();
  $users = ($m || DEMO_MODE) ? q('SELECT id,name,email,role FROM users ORDER BY created_at, rowid')->fetchAll() : [];
  $out = ['demo' => DEMO_MODE, 'me' => $m, 'users' => $users, 'projects' => [], 'project' => null, 'version' => 0];
  if (!$m) return $out;
  $out['projects'] = q('SELECT id,name FROM projects ORDER BY created_at')->fetchAll();
  if (!$out['projects']) { create_project('New Proposal'); $out['projects'] = q('SELECT id,name FROM projects')->fetchAll(); }
  $pid = $_SESSION['pid'] ?? null;
  if (!$pid || !array_filter($out['projects'], fn($p) => $p['id'] === $pid)) $pid = $_SESSION['pid'] = $out['projects'][0]['id'];
  $row = q('SELECT json,version FROM projects WHERE id=?', [$pid])->fetch();
  $out['project'] = json_decode($row['json']); $out['version'] = (int)$row['version'];
  return $out;
}

/* ---------------- Email queue ---------------- */
function process_mail(array $project, object $obj, string $pid): bool {
  $changed = false;
  foreach ($project['mail'] ?? [] as $i => $m) {
    if (empty($m['id']) || q('SELECT 1 FROM mail_queue WHERE id=?', [$m['id']])->fetchColumn()) continue;
    $status = 'Queued'; $sent = null;
    if (MAIL_ENABLED && filter_var($m['toEmail'] ?? '', FILTER_VALIDATE_EMAIL)) {
      $okSend = @mail($m['toEmail'], (string)$m['subject'], (string)$m['body'], 'From: ' . MAIL_FROM);
      $status = $okSend ? 'Sent' : 'Failed'; $sent = $okSend ? now_iso() : null;
      $obj->mail[$i]->status = $status; $changed = true;
    }
    q('INSERT INTO mail_queue(id,project_id,ts,to_user,to_email,subject,body,status,sent_at) VALUES(?,?,?,?,?,?,?,?,?)',
      [$m['id'], $pid, $m['ts'] ?? now_iso(), $m['to'] ?? '', $m['toEmail'] ?? '', $m['subject'] ?? '', $m['body'] ?? '', $status, $sent]);
  }
  return $changed;
}

/* ---------------- API ---------------- */
function api(string $action): void {
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  $token = $_SERVER['HTTP_X_CSRF'] ?? '';
  if (!hash_equals($_SESSION['csrf'] ?? '', $token)) fail('Session expired — reload the page.', 419);
  $in = []; $inObj = null;
  if (str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) { $body = file_get_contents('php://input') ?: '{}'; $in = json_decode($body, true) ?? []; $inObj = json_decode($body); }
  elseif (isset($_POST['payload'])) $in = json_decode($_POST['payload'], true) ?? [];

  switch ($action) {
    case 'state.load': ok(state());

    case 'auth.login':
      if (DEMO_MODE) {
        $u = q('SELECT id FROM users WHERE id=?', [$in['userId'] ?? ''])->fetch(); if (!$u) fail('Unknown user.');
      } else {
        q('DELETE FROM login_attempts WHERE ts<?', [time() - 900]);
        if ((int)q('SELECT COUNT(*) FROM login_attempts WHERE ip=?', [client_ip()])->fetchColumn() >= LOGIN_MAX_FAILS) fail('Too many failed sign-ins. Try again in 15 minutes.', 429);
        $u = q('SELECT id,password_hash FROM users WHERE lower(email)=lower(?)', [trim((string)($in['email'] ?? ''))])->fetch();
        if (!$u || !password_verify((string)($in['password'] ?? ''), (string)$u['password_hash'])) { q('INSERT INTO login_attempts(ip,ts) VALUES(?,?)', [client_ip(), time()]); fail('Email or password is incorrect.', 401); }
      }
      session_regenerate_id(true); $_SESSION['uid'] = $u['id']; unset($_SESSION['pid']);
      activity('Signed in'); ok(['state' => state()]);

    case 'auth.logout':
      activity('Signed out'); unset($_SESSION['uid'], $_SESSION['pid']); ok(['state' => state()]);

    case 'users.save':
      need_login(); need('manageUsers');
      $role = $in['role'] ?? 'Writer'; if (!in_array($role, ROLES, true)) fail('Invalid role.');
      $email = trim((string)($in['email'] ?? '')); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Invalid email.');
      $dupe = q('SELECT id FROM users WHERE lower(email)=lower(?) AND id<>?', [$email, $in['id'] ?? ''])->fetch(); if ($email !== '' && $dupe) fail('Email already in use.');
      if (!empty($in['id'])) {
        $u = q('SELECT * FROM users WHERE id=?', [$in['id']])->fetch(); if (!$u) fail('Not found', 404);
        if ($u['id'] === me()['id'] && $role !== 'Admin') fail("You can't remove your own Admin role.");
        q('UPDATE users SET name=?, email=?, role=? WHERE id=?', [trim((string)($in['name'] ?? $u['name'])), $email ?: $u['email'], $role, $u['id']]);
        if (!empty($in['password'])) q('UPDATE users SET password_hash=? WHERE id=?', [password_hash((string)$in['password'], PASSWORD_DEFAULT), $u['id']]);
        activity('User updated', $u['email']);
      } else {
        if (trim((string)($in['name'] ?? '')) === '') fail('Name is required.');
        if (!DEMO_MODE && strlen((string)($in['password'] ?? '')) < 10) fail('Password must be at least 10 characters.');
        q('INSERT INTO users(id,name,email,role,password_hash,created_at) VALUES(?,?,?,?,?,?)',
          [uid('u'), trim((string)$in['name']), $email ?: null, $role, password_hash((string)($in['password'] ?? DEFAULT_PASSWORD), PASSWORD_DEFAULT), now_iso()]);
        activity('User created', $email);
      }
      ok(['state' => state()]);

    case 'users.delete':
      need_login(); need('manageUsers');
      if (($in['id'] ?? '') === me()['id']) fail("You can't delete yourself.");
      q('DELETE FROM users WHERE id=?', [$in['id'] ?? '']); activity('User deleted', (string)($in['id'] ?? '')); ok(['state' => state()]);

    case 'projects.create':
      need_login(); need('manageProjects');
      $_SESSION['pid'] = create_project(trim((string)($in['name'] ?? '')) ?: 'New Proposal');
      activity('Proposal created', (string)($in['name'] ?? ''), $_SESSION['pid']); ok(['state' => state()]);

    case 'projects.select':
      need_login();
      if (!q('SELECT 1 FROM projects WHERE id=?', [$in['id'] ?? ''])->fetchColumn()) fail('Not found', 404);
      $_SESSION['pid'] = $in['id']; ok(['state' => state()]);

    case 'projects.delete':
      need_login(); need('manageProjects');
      if ((int)q('SELECT COUNT(*) FROM projects')->fetchColumn() < 2) fail('Keep at least one proposal.');
      q('DELETE FROM projects WHERE id=?', [$in['id'] ?? '']); unset($_SESSION['pid']);
      activity('Proposal deleted', (string)($in['id'] ?? '')); ok(['state' => state()]);

    case 'project.save':
      need_login();
      $act = (string)($in['action'] ?? ''); $perm = ACTION_PERM[$act] ?? null;
      if (!$perm) fail('Action not allowed: ' . $act, 403);
      if ($perm === '*') { if (me()['role'] === 'Viewer') fail('Viewers cannot make changes.', 403); } else need($perm);
      $pid = (string)($in['projectId'] ?? ''); $project = $in['project'] ?? null;
      if (!is_array($project) || ($project['id'] ?? '') !== $pid) fail('Invalid proposal payload.');
      $pobj = $inObj->project; $raw = json_encode($pobj, JSON_UNESCAPED_UNICODE);
      if (strlen($raw) > MAX_PROJECT_MB * 1048576) fail('Proposal is too large to save (' . MAX_PROJECT_MB . ' MB limit).', 413);
      $db = db(); $db->beginTransaction();
      $row = q('SELECT version,json FROM projects WHERE id=?', [$pid])->fetch();
      if (!$row) { $db->rollBack(); fail('Not found', 404); }
      if ((int)$row['version'] !== (int)($in['baseVersion'] ?? -1)) { $db->rollBack(); fail('This proposal was changed by someone else.', 409); }
      if ($act === 'reqs.update' && !can('editMatrix')) {   // writers may edit only rows they own, and not reassign them
        $rid = $in['actionPayload']['id'] ?? ''; $old = json_decode($row['json'], true);
        $o = array_values(array_filter($old['reqs'] ?? [], fn($r) => ($r['id'] ?? '') === $rid))[0] ?? null;
        $n = array_values(array_filter($project['reqs'] ?? [], fn($r) => ($r['id'] ?? '') === $rid))[0] ?? null;
        if (!$o || ($o['owner'] ?? '') !== me()['id'] || ($n['owner'] ?? '') !== ($o['owner'] ?? '')) { $db->rollBack(); fail('You can only edit requirements assigned to you.', 403); }
      }
      $changed = process_mail($project, $pobj, $pid);
      if ($changed) $raw = json_encode($pobj, JSON_UNESCAPED_UNICODE);
      $ver = (int)$row['version'] + 1;
      q('UPDATE projects SET json=?, name=?, version=?, updated_at=?, updated_by=? WHERE id=?', [$raw, (string)($project['name'] ?? ''), $ver, now_iso(), me()['id'], $pid]);
      activity($act, json_encode(array_intersect_key($in['actionPayload'] ?? [], array_flip(['id']))) ?: '', $pid);
      $db->commit();
      echo '{"version":' . $ver . ($changed ? ',"project":' . $raw : '') . '}'; exit;

    case 'docs.upload':
      need_login(); need('ingest');
      $pid = (string)($in['projectId'] ?? '');
      if (!q('SELECT 1 FROM projects WHERE id=?', [$pid])->fetchColumn()) fail('Not found', 404);
      $f = $_FILES['file'] ?? null; if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('Upload failed.');
      if ($f['size'] > MAX_UPLOAD_MB * 1048576) fail('File is larger than ' . MAX_UPLOAD_MB . ' MB.', 413);
      $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
      if (!in_array($ext, ['pdf','docx','txt','md'], true)) fail('Only PDF, DOCX, TXT and MD files are accepted.');
      $dir = DATA . '/uploads/' . preg_replace('/[^\w]/', '', $pid); if (!is_dir($dir)) mkdir($dir, 0750, true);
      $id = uid('f'); $path = $dir . '/' . $id . '.' . $ext;
      if (!move_uploaded_file($f['tmp_name'], $path)) fail('Could not store the file.', 500);
      q('INSERT INTO uploads(id,project_id,name,kind,path,size,uploaded_at,uploaded_by) VALUES(?,?,?,?,?,?,?,?)',
        [$id, $pid, basename((string)$f['name']), (string)($in['kind'] ?? ''), substr($path, strlen(BASE) + 1), (int)$f['size'], now_iso(), me()['id']]);
      activity('File uploaded', basename((string)$f['name']), $pid); ok(['id' => $id]);

    case 'data.import':
      need_login(); need('manageUsers');
      $d = json_decode((string)($in['json'] ?? '')); if (!is_object($d)) fail('Not a JSON file.');
      $list = isset($d->projects) && is_array($d->projects) ? $d->projects : (isset($d->reqs, $d->docs) ? [$d] : null);
      if (!$list) fail('Unrecognized file.');
      $n = 0; foreach ($list as $p) { if (!is_object($p) || !empty($p->_stub) || !isset($p->reqs)) continue; $_SESSION['pid'] = create_project((string)($p->name ?? 'Imported'), $p); $n++; }
      activity('Data imported', "$n proposal(s)"); ok(['state' => state(), 'result' => ['imported' => $n]]);

    case 'data.reset':
      need_login(); need('manageUsers');
      foreach (q('SELECT path FROM uploads')->fetchAll() as $u) @unlink(BASE . '/' . $u['path']);
      db()->exec('DELETE FROM projects; DELETE FROM uploads; DELETE FROM mail_queue;');
      $_SESSION['pid'] = create_project('New Proposal'); activity('All proposals reset'); ok(['state' => state()]);

    default: fail('Unknown action: ' . $action, 404);
  }
}

/* ---------------- Front controller ---------------- */
function main(string $html): void {
  boot_dirs();
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
  session_name('PWSESSID'); session_start();
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
  try {
    if (isset($_GET['action'])) { api((string)$_GET['action']); return; }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: SAMEORIGIN'); header('Referrer-Policy: same-origin');
    echo str_replace('__CSRF__', $_SESSION['csrf'], $html);
  } catch (Throwable $e) {
    applog('ERROR ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    if (isset($_GET['action'])) fail('Server error — see logs/app.log', 500);
    http_response_code(500); echo 'Server error — see logs/app.log';
  }
}

/* ---------------- App (generated from index.html) ---------------- */
$HTML = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>Proposal Workbench</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23101418'/%3E%3Crect x='8' y='6' width='13' height='18' rx='2' fill='%23ffd84a'/%3E%3Cpath d='M17 23l3 3 6-7' stroke='%23fff' stroke-width='2.6' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
<!--
  Proposal Workbench — standalone proof of concept
  ------------------------------------------------
  Conversion notes (Muster-style PHP/SQLite):
  * Every read/write goes through API.call(action, payload). In the PHP build,
    replace API.call's body with:  fetch('api.php?action='+action,{method:'POST',body:JSON.stringify(payload)})
    and move each Handlers[action] into a PHP switch case operating on SQLite.
  * Each collection on a project (docs, baseline, reqs, outline, drafts, themes, lcats,
    staffing, reviews, amendments, qa, log, mail) maps 1:1 to a table — see the
    "Data & Migration" page for the schema and endpoint list.
  * Demo mode: user picker, no passwords, no lockout. Role permissions live in PERMS.
  * Email notifications are queued in project.mail; the PHP build sends them with mail()/SMTP.
-->
<style>
/* Theme: NexaBridge / Muster design system (Manrope, ink + signal yellow, light & dark, palettes) */
:root{
  color-scheme:light dark;
  /* light-theme surface + accent tokens (overridden by [data-light]) */
  --l-bg:#ffffff; --l-panel:#f6f7f9; --l-ink:#101418; --l-slate:#5b6672; --l-line:#e3e6ea; --l-pri:#101418; --l-on-pri:#ffffff; --l-hero:#ffd84a; --l-on-hero:#101418;
  /* dark-theme surface + accent tokens (overridden by [data-dark]) */
  --d-bg:#101418; --d-panel:#171c22; --d-ink:#eef1f4; --d-slate:#9aa5b1; --d-line:#2a313a; --d-pri:#eef1f4; --d-on-pri:#101418; --d-hero:#ffd84a; --d-on-hero:#101418;
  --bg:light-dark(var(--l-bg),var(--d-bg)); --panel:light-dark(var(--l-panel),var(--d-panel)); --ink:light-dark(var(--l-ink),var(--d-ink));
  --slate:light-dark(var(--l-slate),var(--d-slate)); --line:light-dark(var(--l-line),var(--d-line));
  --pri:light-dark(var(--l-pri),var(--d-pri)); --on-pri:light-dark(var(--l-on-pri),var(--d-on-pri));
  --hero:light-dark(var(--l-hero),var(--d-hero)); --on-hero:light-dark(var(--l-on-hero),var(--d-on-hero));
  --yel:#ffd84a;
  --red:light-dark(#d93a3f,#ff6b6f); --amb:light-dark(#c98500,#f5b83d); --teal:light-dark(#0f8f80,#3fd0bd);
  --blue:light-dark(#3557d4,#7f9cff); --grey:light-dark(#8a939c,#6d7782);
  --redbg:light-dark(#fde8e8,#3a1d20); --ambbg:light-dark(#fff3d6,#3a2f14); --tealbg:light-dark(#dcf5f1,#123631); --bluebg:light-dark(#e6ebff,#1d2546);
  /* aliases used by the app markup */
  --card:var(--bg); --text:var(--ink); --muted:var(--slate); --chip:var(--panel);
  --accent:var(--pri); --accent2:var(--panel);
  --ok:var(--teal); --okbg:var(--tealbg); --warn:var(--amb); --warnbg:var(--ambbg); --bad:var(--red); --badbg:var(--redbg);
}
:root[data-theme="light"]{color-scheme:light}
:root[data-theme="dark"]{color-scheme:dark}
/* Light themes */
:root[data-light="paper"]{--l-bg:#fffdf8;--l-panel:#f6f2e9;--l-line:#e8e1d3;--l-ink:#2b2620;--l-slate:#6f665a;--l-pri:#2b2620;--l-on-pri:#fffdf8;--l-hero:#f2c14e;--l-on-hero:#2b2620}
:root[data-light="ocean"]{--l-panel:#f3f6fb;--l-line:#dfe6f0;--l-pri:#1d4ed8;--l-on-pri:#ffffff;--l-hero:#d6e5ff;--l-on-hero:#0b1530}
:root[data-light="forest"]{--l-panel:#f3f8f4;--l-line:#dde8e0;--l-pri:#15803d;--l-on-pri:#ffffff;--l-hero:#d3f3df;--l-on-hero:#052e16}
:root[data-light="plum"]{--l-panel:#f7f5fc;--l-line:#e6e1f2;--l-pri:#6d28d9;--l-on-pri:#ffffff;--l-hero:#e9e1ff;--l-on-hero:#1e0b3d}
:root[data-light="sunrise"]{--l-panel:#fbf6f2;--l-line:#efe3da;--l-pri:#c2410c;--l-on-pri:#ffffff;--l-hero:#ffe4cf;--l-on-hero:#2a1204}
:root[data-light="slate"]{--l-panel:#f4f6f9;--l-line:#e2e8f0;--l-pri:#334155;--l-on-pri:#ffffff;--l-hero:#e2e8f0;--l-on-hero:#0f172a}
/* Dark themes */
:root[data-dark="graphite"]{--d-bg:#18181b;--d-panel:#232327;--d-line:#34343a;--d-ink:#f4f4f5;--d-slate:#a1a1aa;--d-pri:#f4f4f5;--d-on-pri:#18181b}
:root[data-dark="ocean"]{--d-bg:#0b1220;--d-panel:#111a2e;--d-line:#24314d;--d-ink:#e8eefc;--d-slate:#9fb0cf;--d-pri:#8ab4ff;--d-on-pri:#0b1530;--d-hero:#1c3157;--d-on-hero:#eaf1ff}
:root[data-dark="forest"]{--d-bg:#0b1510;--d-panel:#12201a;--d-line:#22352b;--d-ink:#e6f4ec;--d-slate:#9db8a8;--d-pri:#6ee7a0;--d-on-pri:#052e16;--d-hero:#163d27;--d-on-hero:#e3fbe9}
:root[data-dark="plum"]{--d-bg:#130d1f;--d-panel:#1c142c;--d-line:#31264a;--d-ink:#f1ecff;--d-slate:#b3a8cf;--d-pri:#c4b5fd;--d-on-pri:#1e0b3d;--d-hero:#2e1f52;--d-on-hero:#f1ecff}
:root[data-dark="ember"]{--d-bg:#160e0a;--d-panel:#221510;--d-line:#3a271d;--d-ink:#fff1e6;--d-slate:#c7a995;--d-pri:#fdba74;--d-on-pri:#2a1204;--d-hero:#4a2410;--d-on-hero:#fff1e6}
:root[data-dark="oled"]{--d-bg:#000000;--d-panel:#0d0d0f;--d-line:#26262b;--d-ink:#f5f5f7;--d-slate:#a0a0a8;--d-pri:#ffd84a;--d-on-pri:#000000;--d-hero:#ffd84a;--d-on-hero:#000000}
*{box-sizing:border-box;min-width:0}
html,body{height:100%}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 Manrope,system-ui,sans-serif;overflow-x:clip}
button,select,input,textarea{font:inherit;color:inherit}
a{color:var(--blue);font-weight:700}
/* Shell */
.app{display:grid;grid-template-columns:240px minmax(0,1fr);grid-template-rows:auto minmax(0,1fr);height:100vh}
header{grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:center;gap:10px 12px;padding:12px max(3vw,16px);border-bottom:1px solid var(--line);background:var(--bg)}
.brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:20px;letter-spacing:-.02em;white-space:nowrap}
.brand svg{width:30px;height:30px;flex:0 0 auto;border-radius:8px;box-shadow:0 0 0 1px var(--line)}
.brand small{font-weight:600;font-size:13px;color:var(--slate);letter-spacing:0}
header .sp{flex:1}
header select{background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:7px 10px;font-size:14px;font-weight:700;min-height:38px;max-width:260px}
.hwrap{position:relative}
.av{width:24px;height:24px;border-radius:50%;background:var(--hero);color:var(--on-hero);display:grid;place-items:center;font-size:11px;font-weight:800;flex:0 0 auto}
.pop{position:absolute;right:0;top:calc(100% + 8px);z-index:150;background:var(--bg);border:1px solid var(--line);border-radius:12px;box-shadow:0 14px 40px rgba(0,0,0,.2);width:min(300px,calc(100vw - 32px));padding:6px}
.pop[hidden]{display:none}
.menu a,.menu>button{display:block;width:100%;text-align:left;padding:9px 10px;border-radius:8px;border:0;background:none;color:var(--ink);text-decoration:none;font-weight:700;font-size:14px;cursor:pointer}
.menu a:hover,.menu>button:hover{background:var(--panel)}
.mhead{padding:8px 10px 10px;border-bottom:1px solid var(--line);margin-bottom:4px;font-size:13px;color:var(--slate)}
.mhead b{display:block;color:var(--ink);font-size:14px}
.tp{padding:10px 10px 8px;border-top:1px solid var(--line);margin-top:4px}
.flabel{font-size:13px;font-weight:700;color:var(--slate);margin:0 0 6px}
.seg{display:flex;border:1px solid var(--line);border-radius:9px;overflow:hidden;margin:0 0 12px}
.seg button{flex:1;border:0;background:none;padding:7px 6px;font-weight:700;font-size:12.5px;cursor:pointer;color:var(--slate)}
.seg button+button{border-left:1px solid var(--line)}
.seg button.on{background:var(--pri);color:var(--on-pri)}
.sw{display:flex;flex-wrap:wrap;gap:8px}
.swb{display:inline-flex;align-items:center;border:2px solid var(--line);background:var(--bg);border-radius:99px;padding:3px;cursor:pointer}
.swb span{width:24px;height:24px;border-radius:50%;display:block;box-shadow:inset 0 0 0 1px rgba(0,0,0,.12)}
.swb.on{border-color:var(--pri);box-shadow:0 0 0 2px var(--pri)}
nav{border-right:1px solid var(--line);padding:12px;display:flex;flex-direction:column;gap:2px;overflow:auto;background:var(--bg)}
nav .grp{font-size:12px;color:var(--slate);font-weight:700;padding:12px 12px 4px}
nav a{display:flex;justify-content:space-between;gap:10px;align-items:center;padding:8px 12px;border-radius:8px;color:var(--slate);text-decoration:none;font-weight:700;font-size:14px}
nav a:hover{color:var(--ink);background:var(--panel)}
nav a.on{background:var(--pri);color:var(--on-pri)}
nav .cnt{background:var(--panel);color:var(--slate);border-radius:99px;padding:0 7px;font-size:11.5px;font-weight:800}
nav a.on .cnt{background:color-mix(in srgb,var(--on-pri) 20%,transparent);color:var(--on-pri)}
nav .cnt.bad,.cnt.bad{background:var(--red);color:#fff}
nav .foot{margin-top:auto;font-size:12px;color:var(--slate);padding:12px;line-height:1.45}
main{overflow:auto;padding:22px max(3vw,16px) 48px}
h1{font-size:clamp(26px,3.2vw,36px);line-height:1.08;letter-spacing:-.02em;margin:0 0 6px;font-weight:800}
h2{font-size:18px;margin:0 0 10px;letter-spacing:-.01em;font-weight:800}
h3{font-size:15px;margin:0 0 8px;font-weight:800}
.sub{color:var(--slate);margin:0 0 18px;max-width:80ch}
/* Surfaces */
.card{background:var(--bg);border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:16px}
.grid{display:grid;gap:16px;align-items:start}
.grid>.card{margin-bottom:0}
.grid{margin-bottom:16px}
.g2{grid-template-columns:repeat(auto-fit,minmax(340px,1fr))}
.g3{grid-template-columns:repeat(auto-fit,minmax(260px,1fr))}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(10em,1fr));gap:10px;margin-bottom:16px}
.tile{border:1px solid var(--line);border-radius:10px;padding:12px 14px;background:var(--bg)}
.tile .v{display:block;font-size:30px;font-weight:800;letter-spacing:-.02em;line-height:1.1;white-space:nowrap;font-variant-numeric:tabular-nums}
.tile .l{font-size:13px;color:var(--slate)}
.tile.bad .v{color:var(--red)}.tile.ok .v{color:var(--teal)}.tile.warn .v{color:var(--amb)}
.tile.hero{background:var(--hero);border-color:var(--hero);color:var(--on-hero)}
.tile.hero .v{color:var(--on-hero)}
.tile.hero .l{color:var(--on-hero);opacity:.78}
.tile .bar{margin-top:6px}
.callout{border:1.5px solid var(--hero);background:color-mix(in srgb,var(--hero) 28%,var(--bg));border-radius:12px;padding:12px 16px;margin-bottom:16px}
.callout.bad{border-color:var(--red);background:var(--redbg)}
/* Controls */
.btn{border:1px solid var(--line);background:var(--bg);border-radius:8px;padding:7px 12px;font-weight:700;font-size:13.5px;cursor:pointer;min-height:36px;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px;color:var(--ink)}
.btn:hover{border-color:var(--ink)}
.btn.pri{background:var(--pri);color:var(--on-pri);border-color:var(--pri)}
.btn.sm{padding:4px 9px;min-height:30px;font-size:12.5px}
.btn.big{min-height:44px;font-size:15px;padding:10px 18px}
.btn.danger{color:var(--red)}
.btn:disabled{opacity:.45;cursor:not-allowed}
a.btn{color:var(--ink)}a.btn.pri{color:var(--on-pri)}
.row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.row.sb{justify-content:space-between;align-items:flex-start}
input,select,textarea{background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:7px 10px;font-size:14px;min-height:38px;color:var(--ink)}
input:focus,select:focus,textarea:focus{outline:2px solid color-mix(in srgb,var(--pri) 35%,transparent);outline-offset:0;border-color:var(--pri)}
input[type=checkbox]{width:18px;height:18px;min-height:0;accent-color:var(--ink);vertical-align:-3px}
textarea{width:100%;min-height:120px;resize:vertical;line-height:1.5}
label.f{display:block;font-size:13px;font-weight:700;color:var(--slate);margin:10px 0 4px}
label.f+input,label.f+select,label.f+textarea{width:100%}
/* Tables */
table{border-collapse:collapse;width:100%;font-size:14px}
th{text-align:left;font-size:12.5px;color:var(--slate);font-weight:700;padding:8px;border-bottom:1px solid var(--line);white-space:nowrap;background:var(--bg);position:sticky;top:0;z-index:1}
td{padding:9px 8px;border-bottom:1px solid var(--line);vertical-align:top}
td input,td select{width:100%;min-height:32px;padding:4px 7px;font-size:13px}
td b{white-space:nowrap}
.tw{overflow:auto;max-height:65vh;border:1px solid var(--line);border-radius:12px}
/* Pills */
.chip{flex:0 0 auto;display:inline-flex;align-items:center;gap:5px;font-size:12px;font-weight:700;padding:2px 9px;border-radius:99px;margin:1px 3px 1px 0;white-space:nowrap;background:var(--panel);color:var(--slate)}
.chip.L{background:var(--bluebg);color:var(--blue)}
.chip.M{background:color-mix(in srgb,var(--yel) 38%,var(--bg));color:var(--ink)}
.chip.C,.chip.PWS{background:var(--tealbg);color:var(--teal)}
.chip.K,.chip.I{background:var(--ambbg);color:var(--amb)}
.chip.B{background:var(--panel);color:var(--slate)}
.chip.ok{background:var(--tealbg);color:var(--teal)}.chip.warn{background:var(--ambbg);color:var(--amb)}.chip.bad{background:var(--redbg);color:var(--red)}
header .badge{background:var(--panel);color:var(--slate);border-radius:99px;padding:2px 8px;font-size:11.5px;font-weight:700}
.muted{color:var(--slate)}.small{font-size:13px}
.mono{font-family:ui-monospace,Menlo,monospace;font-size:12.5px}
.req-hl{background:color-mix(in srgb,var(--yel) 45%,transparent);border-radius:3px;padding:0 2px}
.para{padding:10px 12px;border:1px solid var(--line);border-left:3px solid var(--line);border-radius:8px;margin:8px 0;background:var(--bg)}
.para.has{border-left-color:var(--pri)}
.para .ref{font-weight:800;font-size:12px;color:var(--slate);margin-right:6px}
ins{background:var(--tealbg);color:var(--ink);text-decoration:none;border-radius:3px}del{background:var(--redbg);color:var(--ink);border-radius:3px}
.flag{display:flex;gap:10px;padding:10px 12px;border:1px solid var(--line);border-radius:10px;margin:8px 0;background:var(--bg)}
.flag .code{font-weight:800;font-size:12.5px;min-width:36px}
.flag.high{border-left:4px solid var(--red)}.flag.med{border-left:4px solid var(--amb)}.flag.low{border-left:4px solid var(--grey)}
.ok-t{color:var(--teal);font-weight:700}.bad-t{color:var(--red);font-weight:700}.warn-t{color:var(--amb);font-weight:700}
.bar{height:8px;background:var(--panel);border-radius:6px;overflow:hidden}
.bar>i{display:block;height:100%;background:var(--pri);border-radius:6px}
.tile.hero .bar{background:color-mix(in srgb,var(--on-hero) 15%,transparent)}.tile.hero .bar>i{background:var(--on-hero)}
.drop{border:2px dashed var(--line);border-radius:12px;padding:24px;text-align:center;transition:border-color .15s,background .15s}
.drop.over{border-color:var(--ink);background:var(--panel)}
.tree .n{display:flex;gap:8px;align-items:center;padding:7px 10px;border-bottom:1px solid var(--line)}
.tree .n:last-child{border-bottom:0}
.tree .n.l0{background:var(--panel);font-weight:800}
.tree .n.l1{padding-left:28px}.tree .n.l2{padding-left:50px}
.tree .n input,.tree .n select{min-height:32px;padding:4px 7px;font-size:13px}
.split{display:grid;grid-template-columns:280px minmax(0,1fr);gap:16px;align-items:start}
.list a{display:flex;justify-content:space-between;align-items:center;gap:6px;padding:7px 10px;border-radius:8px;text-decoration:none;color:var(--slate);font-size:13.5px;font-weight:700}
.list a.on{background:var(--pri);color:var(--on-pri)}
.list a>span:first-child{min-width:0}
.list .cnt{flex:0 0 auto;border-radius:99px;padding:0 7px;font-size:11.5px;font-weight:800;line-height:1.6}
.list .ok-t{flex:0 0 auto}
.list a:hover:not(.on){background:var(--panel);color:var(--ink)}
.ms{display:flex;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid var(--line)}
.ms .d{width:120px;font-weight:800}
.ms.past{opacity:.5}
/* Modal (dialog style) */
#modal{position:fixed;inset:0;background:rgba(10,14,20,.55);display:none;align-items:center;justify-content:center;z-index:250;padding:16px}
#modal.open{display:flex}
.mbox{background:var(--bg);color:var(--ink);border-radius:16px;max-width:640px;width:100%;max-height:90vh;display:flex;flex-direction:column;box-shadow:0 24px 70px rgba(0,0,0,.35)}
.mbox h3{padding:20px 22px 0;margin:0;font-size:21px}
.mbody{padding:10px 22px;overflow:auto}
.mfoot{padding:14px 22px 18px;display:flex;justify-content:flex-end;gap:8px}
/* PDF viewer */
#pdfview{position:fixed;inset:0;z-index:260;background:rgba(10,14,20,.6);display:flex;align-items:center;justify-content:center;padding:16px}
.pv-box{background:var(--bg);color:var(--ink);border-radius:16px;width:min(1120px,100%);height:min(92vh,1100px);height:min(92dvh,1100px);display:flex;flex-direction:column;overflow:hidden;box-shadow:0 24px 70px rgba(0,0,0,.35)}
.pv-head{display:flex;justify-content:space-between;align-items:center;gap:10px 16px;padding:12px 16px;border-bottom:1px solid var(--line);flex-wrap:wrap}
.pv-head h3{margin:0;font-size:18px}
.pv-body{flex:1;min-height:0;display:flex;background:#525659}
.pv-frame{flex:1;border:0;width:100%;height:100%;background:#525659}
.pv-frame.pv-html{background:#fff}
.pv-wait{margin:auto;color:#fff;font-weight:700;display:flex;gap:10px;align-items:center}
@media (max-width:700px){ #pdfview{padding:0} .pv-box{border-radius:0;height:100%;width:100%} }
/* Toasts (bottom center, ink) */
#toasts{position:fixed;left:50%;transform:translateX(-50%);bottom:calc(20px + env(safe-area-inset-bottom,0px));display:flex;flex-direction:column;align-items:center;gap:8px;z-index:300;pointer-events:none}
.toast{background:var(--ink);color:var(--bg);padding:11px 16px;border-radius:10px;font-weight:700;font-size:14px;width:max-content;max-width:min(560px,calc(100vw - 32px));box-shadow:0 8px 24px rgba(0,0,0,.2);animation:tin .2s ease}
.toast.bad{background:var(--red);color:#fff}.toast.ok{background:var(--ink);color:var(--bg)}
@keyframes tin{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:none}}
/* Sign-in */
.authwrap{min-height:100vh;display:grid;place-items:center;padding:24px 16px;background:var(--panel)}
.login{width:min(480px,100%);background:var(--bg);border:1px solid var(--line);border-radius:16px;padding:28px}
.login .brand{margin:0 0 18px}
.login h1{font-size:26px}
.login .u{display:flex;justify-content:space-between;align-items:center;padding:11px 12px;border:1px solid var(--line);border-radius:10px;margin:8px 0;cursor:pointer}
.login .u:hover{border-color:var(--ink);background:var(--panel)}
pre.code{background:var(--panel);color:var(--ink);border:1px solid var(--line);padding:12px;border-radius:10px;overflow:auto;font-size:12.5px;max-height:420px}
.spin{display:inline-block;width:14px;height:14px;border:2px solid color-mix(in srgb,currentColor 25%,transparent);border-top-color:currentColor;border-radius:50%;animation:sp .8s linear infinite;vertical-align:middle}
@keyframes sp{to{transform:rotate(360deg)}}
/* Tour (yellow spotlight) */
#tour-block{position:fixed;inset:0;z-index:199;background:transparent}
#tour-block.dim{background:rgba(10,14,20,.62)}
#tour-hl{position:fixed;z-index:200;border-radius:12px;box-shadow:0 0 0 9999px rgba(10,14,20,.62);outline:3px solid var(--yel);pointer-events:none;transition:all .25s}
#tour-pop{position:fixed;z-index:201;background:var(--bg);color:var(--ink);border-radius:14px;padding:18px;width:min(380px,calc(100vw - 32px));box-shadow:0 18px 50px rgba(0,0,0,.35);transition:top .25s,left .25s}
#tour-pop h3{margin:2px 0 6px;font-size:18px;letter-spacing:-.01em}
#tour-pop p{margin:6px 0;font-size:14.5px;color:var(--slate);line-height:1.5}
#tour-pop p b{color:var(--ink)}
#tour-pop .tf{display:flex;justify-content:space-between;align-items:center;margin-top:14px;gap:8px}
#tour-pop .prog{height:4px;background:var(--panel);border-radius:2px;margin:0 0 10px;overflow:hidden}
#tour-pop .prog>i{display:block;height:100%;background:var(--pri)}
@media (prefers-reduced-motion:reduce){#tour-hl,#tour-pop{transition:none}}
.kbd{display:inline-block;border:1px solid var(--line);border-bottom-width:2px;border-radius:5px;padding:0 5px;font-size:11.5px;font-family:ui-monospace,monospace;background:var(--panel);color:var(--ink)}
/* Help & About */
.help-hero{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:16px;align-items:stretch;margin-bottom:16px}
.tourcard{background:var(--hero);color:var(--on-hero);border-radius:12px;padding:20px;display:flex;flex-direction:column;gap:10px;justify-content:center}
.tourcard h2{font-size:22px;margin:0}
.tourcard p{margin:0;color:var(--on-hero);opacity:.8}
.tourcard .btn.pri{align-self:flex-start}
.help details{border:1px solid var(--line);border-radius:10px;margin:8px 0;background:var(--bg)}
.help summary{cursor:pointer;padding:10px 14px;font-weight:700}
.help details>div{padding:0 14px 12px;color:var(--slate)}
.help dl{display:grid;grid-template-columns:200px 1fr;gap:8px 16px;margin:0}
.help dt{font-weight:800}
.help dd{margin:0;color:var(--slate);font-size:14px}
.steps{counter-reset:s;list-style:none;padding:0;margin:0;display:grid;gap:10px}
.steps li{counter-increment:s;display:grid;grid-template-columns:32px minmax(0,1fr);gap:12px;align-items:center;border:1px solid var(--line);border-radius:10px;padding:10px 12px}
.steps li:before{content:counter(s);width:28px;height:28px;border-radius:50%;background:var(--pri);color:var(--on-pri);display:grid;place-items:center;font-weight:800;font-size:13px}
/* =========================================================================
   Responsive layout — phones, iPads (portrait & landscape) and laptops.
   Page grids respond to the width of <main> (container queries), so they adapt
   whether or not the sidebar is showing.
   ========================================================================= */
main{container-type:inline-size;container-name:main}
.app{height:100vh;height:100dvh}
.authwrap{min-height:100vh;min-height:100dvh}
.g2,.g3{grid-template-columns:minmax(0,1fr)}
.tiles{grid-template-columns:repeat(2,minmax(0,1fr))}
.split{grid-template-columns:minmax(0,1fr)}
.help-hero{grid-template-columns:minmax(0,1fr)}
.narrow-only{display:none}
@container main (min-width:560px){ .tiles{grid-template-columns:repeat(4,minmax(0,1fr))} .g3{grid-template-columns:repeat(2,minmax(0,1fr))} }
@container main (min-width:720px){ .g2{grid-template-columns:repeat(2,minmax(0,1fr))} .help-hero{grid-template-columns:minmax(0,1.2fr) minmax(0,1fr)} }
@container main (min-width:760px){ .split{grid-template-columns:250px minmax(0,1fr)} }
@container main (min-width:980px){ .tiles{grid-template-columns:repeat(7,minmax(0,1fr))} .g3{grid-template-columns:repeat(3,minmax(0,1fr))} .split{grid-template-columns:280px minmax(0,1fr)} }
@container main (min-width:1280px){ .g2{grid-template-columns:repeat(3,minmax(0,1fr))} }
@container main (max-width:759px){
  .narrow-only{display:block;width:100%;margin:0 0 12px}
  .split>.list{display:none}
  .tree .n.l1{padding-left:16px}.tree .n.l2{padding-left:28px}
  .help dl{grid-template-columns:minmax(0,1fr)}
}
/* Wide tables scroll inside their frame; the first column stays visible */
.tw table.wide{min-width:1120px}
.tw table.mid{min-width:720px}
.tw table.wide th:first-child,.tw table.wide td:first-child{position:sticky;left:0;background:var(--bg);z-index:2;box-shadow:1px 0 0 var(--line)}
.tw table.wide th:first-child{z-index:3}
.tw{-webkit-overflow-scrolling:touch;overscroll-behavior-x:contain}
/* Outline rows wrap their controls instead of overflowing */
.tree .n{flex-wrap:wrap;row-gap:6px}
.tree .n>input:first-of-type{flex:1 1 200px}
/* Header */
.navbtn{display:none}
.brand{flex:0 0 auto}
header .btn{white-space:nowrap}
.navbtn svg{width:20px;height:20px}
.scrim{display:none}
@media (max-width:1279px){ .brand small{display:none} }
@media (max-width:1100px){ #userNm{display:none} header select{max-width:220px} header .lbl{display:none} }
/* Laptops and iPad landscape: slimmer sidebar */
@media (min-width:1024px) and (max-width:1279px){ .app{grid-template-columns:208px minmax(0,1fr)} nav{padding:10px 8px} nav a{padding:8px 10px} }
/* iPad portrait and phones: sidebar becomes a slide-out drawer */
@media (max-width:1023px){
  .app{grid-template-columns:minmax(0,1fr)}
  header{flex-wrap:nowrap;padding:10px 14px;padding-top:calc(10px + env(safe-area-inset-top,0px))}
  header .sp{flex:1 1 0}
  header select{min-width:0;flex:0 1 220px}
  .navbtn{display:inline-flex}
  nav{position:fixed;top:0;left:0;bottom:0;width:min(300px,86vw);z-index:180;transform:translateX(-102%);transition:transform .25s ease,box-shadow .25s;box-shadow:none;border-right:1px solid var(--line);padding:calc(14px + env(safe-area-inset-top,0px)) 12px calc(14px + env(safe-area-inset-bottom,0px));flex-direction:column;overflow-y:auto}
  body.nav-open nav{transform:none;box-shadow:0 18px 50px rgba(0,0,0,.25)}
  body.nav-open .scrim{display:block;position:fixed;inset:0;background:rgba(10,14,20,.45);z-index:170}
  nav .grp,nav .foot{display:block}
  nav a{white-space:normal;flex:none}
  main{padding:18px max(2.5vw,14px) calc(40px + env(safe-area-inset-bottom,0px))}
}
@media (max-width:700px){
  header .btn[data-tour="tourbtn"],header a.btn[href="#/help"]{display:none}
  header{gap:8px}
  .brand{font-size:17px;gap:8px}
  .brand svg{width:26px;height:26px}
  header select{flex-basis:160px}
  .mbox{max-height:92dvh}
  #modal{align-items:flex-end;padding:0}
  #modal .mbox{border-radius:16px 16px 0 0;padding-bottom:env(safe-area-inset-bottom,0px)}
}
@media (max-width:420px){ .brand-name{display:none} }
/* Touch devices (iPad, phones): larger targets; 16px inputs stop iOS zooming */
@media (pointer:coarse){
  .btn{min-height:44px}
  .btn.sm{min-height:38px;padding:6px 11px}
  nav a{padding:11px 12px}
  .list a{padding:11px 12px}
  input,select,textarea{min-height:44px;font-size:16px}
  td input,td select,.tree .n input,.tree .n select{min-height:40px;font-size:16px}
  input[type=checkbox]{width:22px;height:22px}
  .seg button{padding:10px 6px}
  .swb span{width:28px;height:28px}
  .help summary{padding:13px 14px}
}
@media (prefers-reduced-motion:reduce){ nav{transition:none} }
@media (max-width:760px){ #tour-pop{left:16px !important;right:16px;width:auto;top:auto !important;bottom:calc(16px + env(safe-area-inset-bottom,0px))} }
}
</style>
</head>
<body>
<div id="root"></div>
<div id="modal"></div>
<div id="toasts"></div>

<script>
/* =========================================================================
   App info (edit for branding)
   ========================================================================= */
const APP = {name: 'Proposal Workbench', version: '0.6.1', updated: 'December 2026', author: 'John H. Hinson III, PhD',
  repo: 'https://github.com/JohnHinsonIII/ProposalWorkbench', demo: 'https://johnhinsoniii.github.io/ProposalWorkbench/'};

/* =========================================================================
   Brand & appearance (NexaBridge / Muster theme: light, dark, palettes)
   ========================================================================= */
const LOGO = `<svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#101418"/><rect x="8" y="6" width="13" height="18" rx="2" fill="#ffd84a"/><rect x="11" y="10" width="7" height="2" rx="1" fill="#101418"/><rect x="11" y="14" width="7" height="2" rx="1" fill="#101418"/><rect x="11" y="18" width="4" height="2" rx="1" fill="#101418"/><path d="M17 23l3 3 6-7" stroke="#fff" stroke-width="2.6" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
const LIGHT_THEMES = [['classic','Classic','#ffffff','#101418','#ffd84a'],['paper','Paper','#fffdf8','#2b2620','#f2c14e'],['ocean','Ocean','#ffffff','#1d4ed8','#d6e5ff'],['forest','Forest','#ffffff','#15803d','#d3f3df'],['plum','Plum','#ffffff','#6d28d9','#e9e1ff'],['sunrise','Sunrise','#ffffff','#c2410c','#ffe4cf'],['slate','Slate','#ffffff','#334155','#e2e8f0']];
const DARK_THEMES = [['midnight','Midnight','#101418','#eef1f4','#ffd84a'],['graphite','Graphite','#18181b','#f4f4f5','#ffd84a'],['ocean','Ocean night','#0b1220','#8ab4ff','#1c3157'],['forest','Forest night','#0b1510','#6ee7a0','#163d27'],['plum','Plum night','#130d1f','#c4b5fd','#2e1f52'],['ember','Ember','#160e0a','#fdba74','#4a2410'],['oled','True black','#000000','#ffd84a','#ffd84a']];
const Appearance = {
  get(k, d){ try { return localStorage.getItem('pw_' + k) || d; } catch(e){ return d; } },
  set(k, v){ try { localStorage.setItem('pw_' + k, v); } catch(e){} this.apply(); },
  migrate(){ // v0.4 stored 'theme' + 'palette'
    try { const old = localStorage.getItem('pw_palette'); if(old && !localStorage.getItem('pw_light')){ localStorage.setItem('pw_light', old); localStorage.setItem('pw_dark', ({classic: 'midnight', sunrise: 'ember', slate: 'graphite'})[old] || old); }
      const t = localStorage.getItem('pw_theme'); if(t && !localStorage.getItem('pw_mode')) localStorage.setItem('pw_mode', t); } catch(e){}
  },
  apply(){
    const r = document.documentElement, m = this.get('mode', 'system'), l = this.get('light', 'classic'), d = this.get('dark', 'midnight');
    if(m === 'system') r.removeAttribute('data-theme'); else r.setAttribute('data-theme', m);
    if(l === 'classic') r.removeAttribute('data-light'); else r.setAttribute('data-light', l);
    if(d === 'midnight') r.removeAttribute('data-dark'); else r.setAttribute('data-dark', d);
  },
  controls(){
    const m = this.get('mode', 'system'), l = this.get('light', 'classic'), d = this.get('dark', 'midnight');
    const sw = (list, key, cur) => `<div class="sw">${list.map(([k, name, bg, pri, hero]) => `<button class="swb ${cur === k ? 'on' : ''}" title="${name}" aria-label="${name}" aria-pressed="${cur === k}" onclick="Appearance.set('${key}','${k}');${key === 'light' ? "Appearance.get('mode','system')==='dark'&&Appearance.set('mode','light');" : "Appearance.get('mode','system')==='light'&&Appearance.set('mode','dark');"}render()"><span style="background:conic-gradient(${pri} 0 33%,${hero} 0 66%,${bg} 0);"></span></button>`).join('')}</div><div class="small muted" style="margin:4px 0 10px">${esc((list.find(x => x[0] === cur) || list[0])[1])}</div>`;
    return `<div class="flabel">Mode</div><div class="seg">${[['light','Light'],['dark','Dark'],['system','System']].map(([k, lb]) => `<button class="${m === k ? 'on' : ''}" onclick="Appearance.set('mode','${k}');render()">${lb}</button>`).join('')}</div>
      <div class="flabel">Light theme</div>${sw(LIGHT_THEMES, 'light', l)}
      <div class="flabel">Dark theme</div>${sw(DARK_THEMES, 'dark', d)}`;
  }
};
Appearance.migrate(); Appearance.apply();
function toggleNav(open){ document.body.classList.toggle('nav-open', open === undefined ? !document.body.classList.contains('nav-open') : open); }
window.addEventListener('hashchange', () => { if(!(window.Tour && Tour.on)) document.body.classList.remove('nav-open'); });
document.addEventListener('keydown', e => { if(e.key === 'Escape') document.body.classList.remove('nav-open'); });
function toggleMenu(e){ e.stopPropagation(); const m = document.getElementById('umenu'); if(m) m.hidden = !m.hidden; }
document.addEventListener('click', e => { const m = document.getElementById('umenu'); if(m && !m.hidden && !m.contains(e.target)) m.hidden = true; });

/* =========================================================================
   0. Utilities
   ========================================================================= */
const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const escRe = s => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const uid = (p='id') => p + '_' + Math.random().toString(36).slice(2, 9) + Date.now().toString(36).slice(-3);
const now = () => new Date().toISOString();
const fmtDT = iso => iso ? new Date(iso).toLocaleString([], {month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}) : '';
const fmtD = d => d ? new Date(d).toLocaleDateString([], {month:'short', day:'numeric', year:'numeric'}) : '';
const money = n => '$' + Math.round(n).toLocaleString();
const qp = k => new URLSearchParams(location.hash.split('?')[1] || '').get(k);   // query param from the hash route
const sleep = ms => new Promise(r => setTimeout(r, ms));
const short = (t, n=90) => { t = String(t || ''); return t.length > n ? t.slice(0, n - 1) + '…' : t; };
const norm = t => String(t || '').replace(/\s+/g, ' ').trim().toLowerCase();
const STOP = new Set('the a an and or of to in for on with by be is are will shall must offeror offerors government contractor contractors proposal proposals as at that this which from all any each its their it such not may have has should within under include including provide describe address than more most also other into per been being were was use used using can could would section'.split(' '));
const toks = t => [...new Set(String(t).toLowerCase().replace(/[^a-z0-9 ]/g, ' ').split(/\s+/).filter(w => w.length > 2 && !STOP.has(w)).map(w => w.replace(/(ing|ed|es|s)$/, '')))];
function jacc(a, b){ if(!a.length || !b.length) return 0; const B = new Set(b); let i = 0; a.forEach(x => { if(B.has(x)) i++; }); return i / (a.length + b.length - i); }
const sentences = t => String(t || '').replace(/\s+/g, ' ').trim().split(/(?<=[.!?])\s+(?=[A-Z("“])/).filter(Boolean);
function download(name, content, type='text/plain'){ const b = new Blob([content], {type}); const a = document.createElement('a'); a.href = URL.createObjectURL(b); a.download = name; document.body.appendChild(a); a.click(); setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 500); }
const loaded = {};
function loadScript(src){ if(loaded[src]) return loaded[src]; return loaded[src] = new Promise((res, rej) => { const s = document.createElement('script'); s.src = src; s.onload = res; s.onerror = () => { delete loaded[src]; rej(new Error('Could not load ' + src)); }; document.head.appendChild(s); }); }
const CDN = {
  pdf: 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js',
  pdfWorker: 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js',
  mammoth: 'https://cdnjs.cloudflare.com/ajax/libs/mammoth/1.6.0/mammoth.browser.min.js',
  jspdf: 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js',
  autotable: 'https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js'
};

/* =========================================================================
   1. Roles & permissions  (PHP: same map in config.php)
   ========================================================================= */
const ROLES = ['Admin','Proposal Manager','Volume Lead','Writer','Pricer','Reviewer','Viewer'];
const PERMS = {
  manageUsers: ['Admin'],
  manageProjects: ['Admin','Proposal Manager'],
  ingest: ['Admin','Proposal Manager'],
  applyAmend: ['Admin','Proposal Manager'],
  editMatrix: ['Admin','Proposal Manager','Volume Lead'],
  editOutline: ['Admin','Proposal Manager','Volume Lead'],
  write: ['Admin','Proposal Manager','Volume Lead','Writer'],
  price: ['Admin','Proposal Manager','Pricer'],
  review: ['Admin','Proposal Manager','Volume Lead','Reviewer'],
  themes: ['Admin','Proposal Manager','Volume Lead'],
  qa: ['Admin','Proposal Manager','Volume Lead']
};
const STATUSES = ['Not started','Drafted','Addressed','Verified','Needs rework','Retired'];
const REQ_TYPES = ['Instruction','Evaluation','Scope','Deliverable','Format','Cert/Rep','Clause','Pricing/CLIN','Other'];
const FINDINGS = ['Significant Strength','Strength','Weakness','Significant Weakness','Deficiency','Risk'];

/* =========================================================================
   2. Store (localStorage now → SQLite later)
   ========================================================================= */
/* ---- Server bridge (PHP build): persistence, auth and users live on the server ---- */
window.SERVER_MODE = true;
const CSRF = '__CSRF__';
async function srv(action, payload = {}, file){
  const opt = {method: 'POST', headers: {'X-CSRF': CSRF}, credentials: 'same-origin'};
  if(file){ const fd = new FormData(); fd.append('file', file); fd.append('payload', JSON.stringify(payload)); opt.body = fd; }
  else { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(payload); }
  const res = await fetch('?action=' + encodeURIComponent(action), opt);
  let j; try { j = await res.json(); } catch(e){ j = {error: 'Server error (HTTP ' + res.status + ')'}; }
  if(!res.ok || j.error){ const e = new Error(j.error || ('HTTP ' + res.status)); e.status = res.status; throw e; }
  return j;
}
const Store = {
  data: null, ver: 0, demo: true, mem: false,
  async load(){ this.apply(await srv('state.load')); },
  apply(s){
    this.demo = !!s.demo; this.ver = s.version || 0;
    this.data = {version: 1, users: s.users || [], currentUserId: s.me ? s.me.id : null, currentProjectId: s.project ? s.project.id : null,
      projects: (s.projects || []).map(x => (s.project && x.id === s.project.id) ? s.project : {id: x.id, name: x.name, _stub: true})};
    if(!this.data.projects.length) this.data.projects = [blankProject('—')];
  },
  save(){ /* persistence happens in API.call */ }
};
function blankProject(name){
  return {
    id: uid('p'), name: name || 'New Proposal', created: now(), reqSeq: 0,
    docs: [], baseline: [], facts: {}, reqs: [], outline: [], drafts: {}, themes: [],
    lcats: defaultLcats(), staffing: [], rates: {fringe:30, oh:20, ga:10, fee:8, esc:3, optYears:4},
    reviews: [], amendments: [], qa: [], log: [], mail: [], settings: {wpp: 500}
  };
}
function defaultLcats(){
  return [['Program Manager','Principal',95],['Solution Architect','Senior',88],['Senior Systems Engineer','Senior',78],['Systems Engineer','Mid',62],['Business Analyst','Mid',58],['QA/Test Analyst','Mid',55],['Junior Developer','Junior',45],['508 Accessibility Specialist','Senior',70]]
    .map(([name, level, rate]) => ({id: uid('l'), name, level, rate}));
}
function seed(){
  const users = [
    ['Demo Admin','admin@example.com','Admin'],
    ['Pat Rivera','pat.rivera@example.com','Proposal Manager'],
    ['Sam Lee','sam.lee@example.com','Volume Lead'],
    ['Alex Kim','alex.kim@example.com','Writer'],
    ['Jordan Diaz','jordan.diaz@example.com','Pricer'],
    ['Morgan Shaw','morgan.shaw@example.com','Reviewer']
  ].map(([name, email, role]) => ({id: uid('u'), name, email, role}));
  const p = blankProject('New Proposal');
  return {version: 1, users, currentUserId: null, currentProjectId: p.id, projects: [p]};
}
const D = () => Store.data;
const P = () => D().projects.find(p => p.id === D().currentProjectId) || D().projects[0];
const me = () => D().users.find(u => u.id === D().currentUserId);
const can = k => !!me() && (PERMS[k] || []).includes(me().role);
const userName = id => (D().users.find(u => u.id === id) || {}).name || '';
const reqLabel = (p, id) => { const r = p.reqs.find(x => x.id === id); return r ? 'R-' + String(r.num).padStart(3, '0') : ''; };
const paraText = (p, ref) => (p.baseline.find(x => x.ref === ref) || {}).text || '';
function canEditRow(r){ return can('editMatrix') || (me() && me().role !== 'Viewer' && r.owner === me().id); }

/* =========================================================================
   3. Solicitation parsing, shredding, facts, linking
   ========================================================================= */
const SECTION_HDR = /^\s*(?:SECTION|PART)\s+([A-M])\b\s*[-–—:.]?\s*(.*)$/i;
const PWS_HDR = /^\s*(?:ATTACHMENT|EXHIBIT)\s+[\w-]+.*\b(PERFORMANCE WORK STATEMENT|STATEMENT OF WORK|PWS|SOW)\b/i;
const REF_RE = /^\s*((?:[A-M]\.)\d+(?:\.\d+)*|\d+(?:\.\d+)+|\d+\.)\s+([A-Z("“].*)$/;
const REQ_RE = /\b(shall|must|will|is required to|are required to)\b/i;
const MONTHS = 'January|February|March|April|May|June|July|August|September|October|November|December';
const DATE_SRC = `((?:${MONTHS})\\s+\\d{1,2},\\s+\\d{4}|\\d{1,2}/\\d{1,2}/\\d{4})`;

function parseDoc(text){
  const lines = String(text).replace(/\r/g, '').split('\n');
  let sec = 'GEN', seq = 0, cur = null;
  const paras = [], seen = {};
  const uniq = r => { if(seen[r]){ seen[r]++; return r + '#' + seen[r]; } seen[r] = 1; return r; };
  const push = () => {
    if(cur && cur.text.trim()){
      cur.text = cur.text.replace(/\s+/g, ' ').trim();
      const words = cur.text.split(' ').length;
      cur.heading = cur.text.length < 70 && !REQ_RE.test(cur.text) && (!/[.]$/.test(cur.text) || words <= 6);
      cur.ref = uniq(cur.ref);
      paras.push(cur);
    }
    cur = null;
  };
  for(const raw of lines){
    const line = raw.trim();
    if(!line){ push(); continue; }
    let m;
    if((m = line.match(SECTION_HDR))){ push(); sec = m[1].toUpperCase(); paras.push({id: uid('g'), ref: uniq('SEC-' + sec), section: sec, text: line, heading: true}); continue; }
    if(PWS_HDR.test(line)){ push(); sec = 'PWS'; paras.push({id: uid('g'), ref: uniq('SEC-PWS'), section: 'PWS', text: line, heading: true}); continue; }
    if((m = line.match(REF_RE))){
      push();
      let r = m[1].replace(/\.$/, '');
      if(/^[A-M]\./.test(r)) sec = r[0];
      else r = sec + '.' + r;
      cur = {id: uid('g'), ref: r, section: sec, text: m[2]};
      continue;
    }
    if(!cur) cur = {id: uid('g'), ref: sec + '.p' + (++seq), section: sec, text: ''};
    cur.text += ' ' + line;
  }
  push();
  return paras;
}
function classify(sec, s){
  if(sec === 'L' && /\b(font|point|margin|page limit|pages?\b|single[- ]spaced|file format|naming|header)\b/i.test(s) && /\b(exceed|limit|point|margin|spaced|header|format|count)\b/i.test(s)) return 'Format';
  if((sec === 'C' || sec === 'PWS') && /\b(deliver|submit)\b/i.test(s) && /\b(report|plan|schedule|deliverable)\b/i.test(s)) return 'Deliverable';
  return ({L:'Instruction', M:'Evaluation', C:'Scope', PWS:'Scope', K:'Cert/Rep', I:'Clause', B:'Pricing/CLIN'})[sec] || 'Other';
}
const isDisq = (type, s) => type === 'Format' || type === 'Cert/Rep' || /\b(unacceptable|ineligible|eliminat|disqualif|will not be (?:evaluated|considered)|late proposals?)\b/i.test(s);
function extractReqs(paras, ver){
  const out = [];
  paras.forEach(p => {
    if(p.heading) return;
    sentences(p.text).forEach(s => {
      s = s.trim();
      if(s.length < 15 || !REQ_RE.test(s)) return;
      const type = classify(p.section, s);
      out.push({id: uid('r'), num: 0, paraRef: p.ref, section: p.section, type, text: s, disq: isDisq(type, s),
        lRef: '', mRef: '', pwsRef: '', owner: '', status: 'Not started', location: '', evidence: '', notes: '', ver, history: [], active: true});
    });
  });
  return out;
}
function extractFacts(text){
  const f = {}; const t = String(text).replace(/\s+/g, ' ');
  let m;
  m = t.match(new RegExp(`(?:proposals?|offers?|quotations?|quotes?)[^.]{0,120}?(?:due|received|submitted)[^.]{0,80}?` + DATE_SRC + `([^.]{0,40})`, 'i'));
  if(m){ f.dueDate = m[1]; const tm = (m[2] || '').match(/\d{1,2}:\d{2}\s*[ap]\.?m\.?\s*(?:[A-Z]{1,3}T|ET)?/i); if(tm) f.dueTime = tm[0].trim(); }
  m = t.match(new RegExp(`questions[^.]{0,120}?` + DATE_SRC, 'i')); if(m) f.qaDue = m[1];
  m = t.match(/Solicitation (?:No\.?|Number)[:\s]*([A-Z0-9][A-Z0-9-]{5,})/i); if(m) f.solNo = m[1];
  m = t.match(/NAICS[^0-9]{0,25}(\d{6})/i); if(m) f.naics = m[1];
  m = t.match(/(total small business set-aside|small business set-aside|8\(a\)[^.]{0,20}set-aside|service-disabled veteran-owned[^.]{0,30}set-aside|SDVOSB set-aside|HUBZone set-aside|WOSB set-aside|full and open competition)/i); if(m) f.setAside = m[1];
  const ct = [...new Set((t.match(/firm[- ]fixed[- ]price|time[- ]and[- ]materials|labor[- ]hour|cost[- ]plus[- ]fixed[- ]fee|cost[- ]reimbursement/gi) || []).map(s => s.toLowerCase().replace(/ /g, '-')))];
  if(ct.length) f.contractType = ct.join(' / ');
  m = t.match(/period of performance[^.]{0,220}\./i); if(m) f.pop = m[0];
  m = t.match(/\b(one|two|three|four|five|six|\d+)\s+(?:\d+-month\s+)?option (?:periods?|years?)/i);
  if(m){ const w = {one:1,two:2,three:3,four:4,five:5,six:6}; f.optYears = w[m[1].toLowerCase()] || +m[1]; }
  f.pageLimits = [];
  const re = /(Volume\s+(?:[IVX]+|\d+))\b[^.]{0,120}?(?:not exceed|limited to|maximum of|no more than)\s+(\d+)\s+pages/gi;
  while((m = re.exec(t))){ const v = m[1].replace(/\s+/g, ' '); if(!f.pageLimits.find(p => p.volume.toLowerCase() === v.toLowerCase())) f.pageLimits.push({volume: v, pages: +m[2]}); }
  f.volumes = [];
  const vr = /Volume\s+([IVX]+|\d+)\s*[–—:-]\s*([A-Z][A-Za-z &\/]{2,40}?)(?=\s*(?:[,.;(]|and\b|Instructions\b|$))/g;
  while((m = vr.exec(t))){ if(!f.volumes.find(v => v.num === m[1])) f.volumes.push({num: m[1], name: m[2].trim()}); }
  m = t.match(/(\d{1,2})[- ]point\s*((?:[A-Z][a-z]+)(?:\s[A-Z][a-z]+){0,2})?/); if(m) f.font = m[1] + ' pt' + (m[2] ? ' ' + m[2] : '');
  m = t.match(/(\d(?:\.\d+)?)[- ]inch margins|margins of (\d(?:\.\d+)?)[- ]inch/i); if(m) f.margins = (m[1] || m[2]) + '"';
  m = t.match(/submitted (?:electronically )?(?:via|through|to)\s+([^.]{3,80})/i); if(m) f.submission = m[1];
  return f;
}
function autoLink(reqs){
  const act = reqs.filter(r => r.active);
  const p = P();
  const pt = ref => { const x = p.baseline.find(b => b.ref === ref); return x ? titleOf(x.text) : ''; };
  const parentRef = ref => ref.split('.').slice(0, 2).join('.');
  const T = new Map(act.map(r => [r.id, toks(r.text + ' ' + (r.section === 'M' ? pt(r.paraRef) : ''))]));
  const CTX = /technical|management|past performance|price|cost/gi;
  const ctx = new Map(act.map(r => [r.id, new Set(((pt(parentRef(r.paraRef)) + ' ' + pt(r.paraRef)).match(CTX) || []).map(x => x.toLowerCase()))]));
  const bonus = (a, b) => [...ctx.get(a)].some(x => ctx.get(b).has(x)) ? 0.12 : 0;
  const pool = s => act.filter(r => s.includes(r.section));
  const L = pool(['L']), M = pool(['M']), W = pool(['C','PWS']);
  const best = (r, list) => { let b = '', bs = 0.07; list.forEach(x => { const s = jacc(T.get(r.id), T.get(x.id)) + bonus(r.id, x.id); if(s > bs){ bs = s; b = x.id; } }); return b; };
  L.forEach(r => { if(!r.mRef) r.mRef = best(r, M); });
  M.forEach(r => { if(!r.lRef) r.lRef = best(r, L); if(!r.pwsRef) r.pwsRef = best(r, W); });
  W.forEach(r => { if(!r.mRef) r.mRef = best(r, M); });
}
function numberReqs(p, list){ list.forEach(r => { if(!r.num) r.num = ++p.reqSeq; }); }

/* ---------- Outline generation ---------- */
const titleOf = t => { const m = String(t).match(/^(.{3,80}?)[.:](\s|$)/); if(m) return m[1]; return String(t).split(' ').slice(0, 8).join(' ') + '…'; };
const taskKey = ref => ref.split('.').slice(0, 3).join('.');
function genOutline(p){
  const f = p.facts;
  const vols = (f.volumes && f.volumes.length) ? f.volumes : [{num:'I',name:'Technical'},{num:'II',name:'Management'},{num:'III',name:'Past Performance'},{num:'IV',name:'Price'}];
  const limit = v => { const pl = (f.pageLimits || []).find(x => x.volume.replace(/volume\s+/i, '').toUpperCase() === String(v.num).toUpperCase()); return pl ? pl.pages : null; };
  const reqParas = new Set(p.reqs.filter(r => r.active).map(r => r.paraRef));
  const mParas = p.baseline.filter(x => x.section === 'M' && !x.heading && reqParas.has(x.ref) && !/basis for award|best value|tradeoff|relative importance/i.test(x.text));
  const parentText = ref => { const pr = ref.split('.').slice(0, -1).join('.'); const pp = p.baseline.find(x => x.ref === pr); return pp ? pp.text : ''; };
  const pickVol = para => {
    const title = titleOf(para.text).toLowerCase(), ptitle = titleOf(parentText(para.ref) || ' ').toLowerCase(), body = para.text.toLowerCase();
    const isSub = para.ref.split('.').length >= 3;
    let best = 0, bs = 0;
    vols.forEach((v, i) => { let s = 0; v.name.toLowerCase().split(/\W+/).filter(w => w.length > 3).forEach(w => { if(title.includes(w)) s += 2; if(isSub && ptitle.includes(w)) s += 4; if(body.includes(w)) s += 1; }); if(s > bs){ bs = s; best = i; } });
    return best;
  };
  const nodes = [];
  vols.forEach((v, vi) => {
    const top = {id: uid('o'), num: `${vi+1}.0`, title: `Volume ${v.num} – ${v.name}`, level: 0, volume: v.num, parent: '', pages: limit(v), owner: '', mParaRef: '', isTask: false};
    nodes.push(top);
    const kids = mParas.filter(m => pickVol(m) === vi);
    const share = top.pages && kids.length ? Math.round(top.pages / kids.length * 2) / 2 : null;
    kids.forEach((m, k) => nodes.push({id: uid('o'), num: `${vi+1}.${k+1}`, title: titleOf(m.text), level: 1, volume: v.num, parent: top.id, pages: share, owner: '', mParaRef: m.ref, isTask: false}));
  });
  // PWS tasks under the technical approach section
  let keys = [...new Set(p.reqs.filter(r => r.active && (r.section === 'C' || r.section === 'PWS')).map(r => taskKey(r.paraRef)))];
  if(keys.some(k => k.split('.').length >= 3)) keys = keys.filter(k => k.split('.').length >= 3);
  const techVi = Math.max(0, vols.findIndex(v => /tech/i.test(v.name)));
  const techKids = nodes.filter(n => n.level === 1 && n.volume === vols[techVi].num);
  const host = techKids.find(n => /approach/i.test(n.title)) || techKids[0] || nodes.find(n => n.volume === vols[techVi].num);
  if(host && keys.length){
    // place each task under the technical subfactor it matches best (default: the technical approach)
    const kidTok = new Map(techKids.map(n => [n.id, toks(n.title + ' ' + paraText(p, n.mParaRef))]));
    const groups = new Map();
    keys.forEach(k => {
      const ttxt = p.baseline.filter(x => x.ref === k || x.ref.startsWith(k + '.')).map(x => x.text).join(' '), tt = toks(ttxt);
      let best = host, bs = 0.06; techKids.forEach(n => { const sc = jacc(tt, kidTok.get(n.id)); if(sc > bs){ bs = sc; best = n; } });
      if(!groups.has(best.id)) groups.set(best.id, []); groups.get(best.id).push(k);
    });
    groups.forEach((ks, hid) => {
      const h = nodes.find(n => n.id === hid), share = h.pages ? Math.round(h.pages / ks.length * 2) / 2 : null;
      ks.forEach((k, j) => {
        const para = p.baseline.find(x => x.ref === k) || p.baseline.find(x => x.ref.startsWith(k));
        nodes.splice(nodes.indexOf(h) + 1 + j, 0, {id: uid('o'), num: `${h.num}.${j+1}`, title: `${k.replace(/^PWS\./, 'PWS ')} ${para ? titleOf(para.text) : ''}`.trim(), level: 2, volume: h.volume, parent: h.id, pages: share, owner: '', mParaRef: '', isTask: true, taskRef: k});
      });
    });
  }
  p.outline = nodes;
  suggestLocations(p, true);
}
function suggestLocations(p, overwriteEmptyOnly){
  const byM = Object.fromEntries(p.outline.filter(n => n.mParaRef).map(n => [n.mParaRef, n.num]));
  const byTask = Object.fromEntries(p.outline.filter(n => n.isTask).map(n => [n.taskRef, n.num]));
  const host = (p.outline.find(n => n.isTask) || {}).parent;
  const hostNum = (p.outline.find(n => n.id === host) || {}).num;
  const volNode = txt => { const m = txt.match(/Volume\s+([IVX]+|\d+)/i); if(!m) return ''; const n = p.outline.find(o => o.level === 0 && String(o.volume).toUpperCase() === m[1].toUpperCase()); return n ? n.num : ''; };
  const priceVol = (p.outline.find(o => o.level === 0 && /price|cost/i.test(o.title)) || {}).num || '';
  const pass = r => {
    if(!r.active || (overwriteEmptyOnly && r.location)) return;
    let loc = '';
    if(r.section === 'M') loc = byM[r.paraRef] || '';
    else if(r.section === 'C' || r.section === 'PWS') loc = byTask[taskKey(r.paraRef)] || hostNum || '';
    else if(r.type === 'Format') loc = 'All volumes';
    else if(r.section === 'B') loc = priceVol;
    else if(r.section === 'K') loc = volNode(r.text) || 'Reps & Certs';
    if(!loc && r.section === 'L') loc = volNode(r.text) || (r.mRef ? byM[(p.reqs.find(x => x.id === r.mRef) || {}).paraRef] || '' : '') || 'All volumes';
    if(!loc && r.section === 'M' && /basis for award|best value|tradeoff|relative importance/i.test(paraText(p, r.paraRef))) loc = 'Basis of award — no response';
    r.location = loc;
  };
  p.reqs.forEach(pass);
}

/* ---------- Gap detectors ---------- */
const VAGUE = /\b(proven|best[- ]in[- ]class|world[- ]class|robust|seamless|cutting[- ]edge|industry[- ]leading|state[- ]of[- ]the[- ]art|unparalleled|extensive experience|highly qualified|comprehensive|innovative)\b/i;
const GAPS = {
  G1: 'Restates the SOW/PWS without explaining execution', G2: 'Section M item with no outline home', G3: 'Claim without a provable proof point',
  G4: 'Staffing contradicts the approach', G5: 'Page budget / Section L limit breached', G6: 'Cost and technical volumes misaligned',
  G7: 'Win theme not attached to an evaluated section', G8: 'Passive voice buries strengths', G10: 'Compliance status drifted from draft'
};
let _shCache = {key: '', set: null};
function solShingles(p){
  const key = p.id + ':' + p.baseline.length + ':' + (p.amendments.filter(a => a.status === 'applied').length);
  if(_shCache.key === key) return _shCache.set;
  const w = p.baseline.map(x => x.text).join(' ').toLowerCase().replace(/[^a-z0-9 ]/g, ' ').split(/\s+/).filter(Boolean);
  const s = new Set(); for(let i = 0; i + 6 <= w.length; i++) s.add(w.slice(i, i + 6).join(' '));
  _shCache = {key, set: s}; return s;
}
function orphans(p){
  const homes = new Set(p.outline.map(n => n.mParaRef).filter(Boolean));
  const seen = new Set();
  return p.reqs.filter(r => {
    if(!r.active || r.section !== 'M' || homes.has(r.paraRef) || seen.has(r.paraRef)) return false;
    if(/basis for award|best value|tradeoff|relative importance/i.test(paraText(p, r.paraRef))) return false;
    seen.add(r.paraRef); return true;
  });
}
function tasks(p){ const t = p.outline.filter(n => n.isTask); return t.length ? t : p.outline.filter(n => n.level === 1); }
function priceCalc(p){
  const r = p.rates, yrs = 1 + (+r.optYears || 0);
  const L = Object.fromEntries(p.lcats.map(l => [l.id, l]));
  const rows = p.staffing.map(s => { const l = L[s.lcat]; if(!l) return null; const ld = loadedRate(l.rate, r); const years = []; for(let y = 0; y < yrs; y++) years.push((+s.hours || 0) * ld * Math.pow(1 + r.esc / 100, y)); return {...s, l, ld, years, tot: years.reduce((a, b) => a + b, 0)}; }).filter(Boolean);
  const byYear = Array.from({length: yrs}, (_, y) => rows.reduce((a, x) => a + x.years[y], 0));
  return {rows, yrs, byYear, total: rows.reduce((a, b) => a + b.tot, 0)};
}
const loadedRate = (rate, r) => rate * (1 + r.fringe / 100) * (1 + r.oh / 100) * (1 + r.ga / 100) * (1 + r.fee / 100);
function realism(p){
  const calc = priceCalc(p);
  return tasks(p).map(n => {
    const rs = calc.rows.filter(x => x.task === n.id);
    const hrs = rs.reduce((a, b) => a + (+b.hours || 0), 0);
    const sen = rs.filter(x => ['Senior','Principal'].includes(x.l.level)).reduce((a, b) => a + (+b.hours || 0), 0);
    const share = hrs ? sen / hrs : 0;
    const d = p.drafts[n.id] || '';
    const claims = (d.match(/\b(senior|principal|expert|certified|architect|seasoned|highly experienced)\b/gi) || []).length;
    let flag = '';
    if(!hrs) flag = 'No labor is priced for this task.';
    else if(claims >= 2 && share < 0.3) flag = `The approach claims senior expertise (${claims} mentions) but only ${Math.round(share * 100)}% of priced hours are Senior/Principal — realism risk.`;
    return {n, hrs, share, claims, flag};
  });
}
let _gapMemo = null;
function gaps(p){ if(!_gapMemo || _gapMemo.p !== p) _gapMemo = {p, v: gapCheck(p)}; return _gapMemo.v; }
function gapCheck(p){
  const F = []; const wpp = +p.settings.wpp || 500; const sh = solShingles(p);
  p.outline.forEach(n => {
    const d = (p.drafts[n.id] || '').trim(); if(!d) return;
    const words = d.split(/\s+/).length;
    const w = d.toLowerCase().replace(/[^a-z0-9 ]/g, ' ').split(/\s+/).filter(Boolean);
    let tot = 0, hit = 0; for(let i = 0; i + 6 <= w.length; i++){ tot++; if(sh.has(w.slice(i, i + 6).join(' '))) hit++; }
    if(tot > 5 && hit / tot > 0.2) F.push({code:'G1', node:n.id, sev:'high', msg:`${Math.round(hit * 100 / tot)}% of this text repeats solicitation wording. For each task, state your understanding, then your methods, tools and decision points, and who performs the work.`});
    const ss = sentences(d);
    ss.forEach(s => { const m = s.match(VAGUE); if(m && !/\d/.test(s)) F.push({code:'G3', node:n.id, sev:'med', msg:`"${m[0]}" has no proof point — add a metric, named method or past-performance reference.`, quote: s}); });
    const pas = ss.filter(s => /\b(is|are|was|were|be|been|being)\s+\w+(ed|en)\b/i.test(s)).length;
    if(ss.length >= 3 && pas / ss.length > 0.4) F.push({code:'G8', node:n.id, sev:'low', msg:`${pas} of ${ss.length} sentences are passive. Use active voice ("Our team will…") so evaluators can find and cite strengths.`});
    if(n.pages){ const est = words / wpp; if(est > n.pages) F.push({code:'G5', node:n.id, sev:'high', msg:`About ${est.toFixed(1)} pages against a ${n.pages}-page budget (${wpp} words/page).`}); }
    p.lcats.forEach(l => { if(new RegExp('\\b' + escRe(l.name) + '\\b', 'i').test(d)){ const hrs = p.staffing.filter(s => s.lcat === l.id).reduce((a, b) => a + (+b.hours || 0), 0); if(!hrs) F.push({code:'G4', node:n.id, sev:'high', msg:`"${l.name}" is named in the approach but has no hours in the staffing/price grid.`}); } });
  });
  // Volume-level page check
  p.outline.filter(n => n.level === 0 && n.pages).forEach(v => {
    const ids = new Set(); const add = id => { ids.add(id); p.outline.filter(c => c.parent === id).forEach(c => add(c.id)); }; add(v.id);
    const words = [...ids].reduce((a, id) => a + ((p.drafts[id] || '').trim() ? p.drafts[id].trim().split(/\s+/).length : 0), 0);
    if(words / wpp > v.pages) F.push({code:'G5', node:v.id, sev:'high', msg:`${v.title} drafts total about ${(words / wpp).toFixed(1)} pages — Section L limit is ${v.pages}.`});
  });
  orphans(p).forEach(r => F.push({code:'G2', node:'', sev:'high', msg:`Section M ${r.paraRef} has no response location in the outline: "${short(r.text, 110)}"`}));
  realism(p).forEach(x => { if(x.flag && x.hrs) F.push({code:'G6', node:x.n.id, sev:'med', msg:x.flag}); });
  p.themes.forEach(t => {
    const node = p.outline.find(n => n.id === t.node);
    if(!node) F.push({code:'G7', node:'', sev:'med', msg:`Win theme "${t.title}" is not placed in an evaluated section.`});
    else { const dt = toks(p.drafts[node.id] || ''); const k = toks(t.title).filter(x => x.length > 3); if(k.length && !k.some(x => dt.includes(x))) F.push({code:'G7', node:node.id, sev:'med', msg:`Win theme "${t.title}" is assigned to ${node.num} but doesn't appear in that section's draft.`}); }
  });
  p.reqs.filter(r => r.active && ['Addressed','Verified'].includes(r.status)).forEach(r => { const node = p.outline.find(n => n.num === r.location); if(node && !(p.drafts[node.id] || '').trim()) F.push({code:'G10', node:node.id, sev:'med', msg:`${reqLabel(p, r.id)} is marked ${r.status} at ${r.location}, but that section has no draft text.`}); });
  return F;
}
function ambiguities(p){
  const out = []; const vague = /\b(as appropriate|if applicable|as necessary|as required|TBD|to be determined|etc\.?|and\/or|sufficient|adequate)\b/i;
  p.reqs.filter(r => r.active && ['L','M','C','PWS'].includes(r.section) && vague.test(r.text)).forEach(r => out.push({reqId: r.id, kind: 'Vague wording', q: `Regarding ${r.paraRef}: please clarify what "${r.text.match(vague)[0]}" means for "${short(r.text, 120)}"`}));
  p.reqs.filter(r => r.active && r.section === 'M' && !r.lRef && !/basis for award|best value|tradeoff/i.test(paraText(p, r.paraRef))).forEach(r => out.push({reqId: r.id, kind: 'M without L', q: `Section ${r.paraRef} evaluates "${short(titleOf(paraText(p, r.paraRef)), 80)}", but Section L gives no matching instruction. Please confirm where offerors should address it and whether it counts toward a page limit.`}));
  const vols = {}; (p.facts.pageLimits || []).forEach(pl => (vols[pl.volume] = vols[pl.volume] || new Set()).add(pl.pages));
  Object.entries(vols).forEach(([v, s]) => { if(s.size > 1) out.push({kind: 'Conflict', q: `${v} shows conflicting page limits (${[...s].join(' vs ')}). Please confirm the limit.`}); });
  return out;
}
function milestones(p){
  const due = new Date((p.facts.dueDate || '') + ' ' + ((p.facts.dueTime || '').replace(/\s*[A-Z]{1,3}T$|\s*ET$/i, '')));
  const dd = isNaN(due) ? new Date(p.facts.dueDate || '') : due;
  if(isNaN(dd)) return [];
  const start = new Date(p.created); const span = Math.max(dd - start, 7 * 864e5);
  const s0 = new Date(dd - span);
  return [['Kickoff',0],['Matrix & outline baselined',.1],['Pink Team — structure & subfactor homes',.35],['Red Team — evaluator-style scoring',.65],['Gold Team — final approval',.85],['Production & pre-flight check',.94],['Submit',1]]
    .map(([name, f]) => ({name, date: new Date(s0.getTime() + span * f)}));
}
const daysTo = d => { const x = new Date(d); return isNaN(x) ? null : Math.ceil((x - new Date()) / 864e5); };

/* ---------- Amendments ---------- */
function applyChangesToBase(base, changes){
  let out = base.map(x => ({...x}));
  changes.forEach(c => {
    if(c.kind === 'changed'){ const t = out.find(x => x.ref === c.ref); if(t) t.text = c.newText; }
    if(c.kind === 'deleted') out = out.filter(x => x.ref !== c.ref);
    if(c.kind === 'added'){
      const sec = c.section; let idx = -1;
      out.forEach((x, i) => { if(x.section === sec && x.ref.localeCompare(c.ref, undefined, {numeric: true}) < 0) idx = i; });
      out.splice(idx + 1, 0, {id: uid('g'), ref: c.ref, section: sec, text: c.newText, heading: false});
    }
  });
  return out;
}
function wordDiff(a, b){
  const A = String(a).split(/\s+/), B = String(b).split(/\s+/);
  if(A.length * B.length > 250000) return `<del>${esc(a)}</del> <ins>${esc(b)}</ins>`;
  const n = A.length, m = B.length, dp = Array.from({length: n + 1}, () => new Uint16Array(m + 1));
  for(let i = n - 1; i >= 0; i--) for(let j = m - 1; j >= 0; j--) dp[i][j] = A[i] === B[j] ? dp[i+1][j+1] + 1 : Math.max(dp[i+1][j], dp[i][j+1]);
  let i = 0, j = 0; const out = [];
  while(i < n && j < m){ if(A[i] === B[j]){ out.push(esc(A[i])); i++; j++; } else if(dp[i+1][j] >= dp[i][j+1]){ out.push('<del>' + esc(A[i]) + '</del>'); i++; } else { out.push('<ins>' + esc(B[j]) + '</ins>'); j++; } }
  while(i < n) out.push('<del>' + esc(A[i++]) + '</del>'); while(j < m) out.push('<ins>' + esc(B[j++]) + '</ins>');
  return out.join(' ');
}
function buildAmendment(p, name, text, mode, ver){
  const newParas = parseDoc(text); const base = p.baseline;
  const bmap = new Map(base.map(x => [x.ref, x])), nmap = new Map(newParas.map(x => [x.ref, x]));
  const changes = [];
  newParas.forEach(n => { if(n.heading) return; const b = bmap.get(n.ref); if(!b) changes.push({kind:'added', ref:n.ref, section:n.section, newText:n.text}); else if(norm(b.text) !== norm(n.text)) changes.push({kind:'changed', ref:n.ref, section:n.section, oldText:b.text, newText:n.text}); });
  if(mode === 'full') base.forEach(b => { if(!b.heading && !nmap.has(b.ref)) changes.push({kind:'deleted', ref:b.ref, section:b.section, oldText:b.text}); });
  else { const re = /(?:paragraph|section)\s+([A-M]\.[\d.]*\d)\s+is\s+(?:hereby\s+)?deleted/gi; let m; while((m = re.exec(text))){ const b = bmap.get(m[1]); if(b) changes.push({kind:'deleted', ref:b.ref, section:b.section, oldText:b.text}); } }
  const actions = [];
  changes.forEach((c, ci) => {
    const affected = p.reqs.filter(r => r.active && r.paraRef === c.ref);
    if(c.kind === 'deleted'){ affected.forEach(r => actions.push({id: uid('a'), ci, kind: 'retire', reqId: r.id, text: r.text})); return; }
    const fresh = extractReqs([{ref: c.ref, section: c.section, text: c.newText}], ver); const used = new Set();
    affected.forEach(r => {
      let bi = -1, bs = 0; fresh.forEach((s, i) => { if(used.has(i)) return; const sc = jacc(toks(r.text), toks(s.text)); if(sc > bs){ bs = sc; bi = i; } });
      if(bi >= 0 && bs >= 0.3){ used.add(bi); if(norm(fresh[bi].text) !== norm(r.text)) actions.push({id: uid('a'), ci, kind: 'update', reqId: r.id, oldText: r.text, newText: fresh[bi].text, newType: fresh[bi].type, newDisq: fresh[bi].disq}); }
      else actions.push({id: uid('a'), ci, kind: 'retire', reqId: r.id, text: r.text});
    });
    fresh.forEach((s, i) => { if(!used.has(i)) actions.push({id: uid('a'), ci, kind: 'add', req: s, text: s.text}); });
  });
  const merged = mode === 'full' ? newParas : applyChangesToBase(base, changes);
  const newFacts = extractFacts(merged.map(x => x.text).join('\n'));
  const factChanges = [];
  ['dueDate','dueTime','qaDue','submission','font','margins','contractType','setAside','naics','optYears'].forEach(k => { const a = p.facts[k] || '', b = newFacts[k] || ''; if(b && String(a) !== String(b)) factChanges.push({key: k, old: a, new: b}); });
  const pl = x => (x || []).map(v => v.volume + ': ' + v.pages).join(', ');
  if(pl(p.facts.pageLimits) !== pl(newFacts.pageLimits) && newFacts.pageLimits.length) factChanges.push({key: 'pageLimits', old: pl(p.facts.pageLimits), new: pl(newFacts.pageLimits)});
  return {id: uid('am'), ver, name, mode, uploadedAt: now(), by: me().id, changes, actions, factChanges, merged, newFacts, status: 'pending', ack: false};
}
const FACT_LABELS = {solNo:'Solicitation No.', dueDate:'Proposal due', dueTime:'Due time', qaDue:'Questions due', submission:'Submission method', naics:'NAICS', setAside:'Set-aside', contractType:'Contract type', pop:'Period of performance', optYears:'Option periods', font:'Font', margins:'Margins', pageLimits:'Page limits'};

/* =========================================================================
   4. API handlers  (PHP: api.php switch($action))
   ========================================================================= */
function log(p, action, detail){ p.log.unshift({id: uid('lg'), ts: now(), user: me() ? me().id : '', action, detail}); if(p.log.length > 300) p.log.length = 300; }
function mail(p, toId, subject, body){ const u = D().users.find(x => x.id === toId); if(!u) return; p.mail.unshift({id: uid('m'), ts: now(), to: u.id, toEmail: u.email, subject, body, status: 'Queued'}); }
function need(k){ if(!can(k)) throw new Error('Your role (' + (me() ? me().role : 'none') + ') cannot do this.'); }
const Handlers = {
  'auth.login': ({userId}) => { D().currentUserId = userId; return me(); },
  'auth.logout': () => { D().currentUserId = null; },
  'users.save': u => { need('manageUsers'); if(u.id){ Object.assign(D().users.find(x => x.id === u.id), u); } else D().users.push({...u, id: uid('u')}); },
  'users.delete': ({id}) => { need('manageUsers'); if(id === me().id) throw new Error("You can't delete yourself."); D().users = D().users.filter(u => u.id !== id); },
  'projects.create': ({name}) => { need('manageProjects'); const p = blankProject(name); D().projects.push(p); D().currentProjectId = p.id; return p; },
  'projects.select': ({id}) => { D().currentProjectId = id; },
  'projects.rename': ({name}) => { need('manageProjects'); P().name = name; },
  'projects.delete': ({id}) => { need('manageProjects'); if(D().projects.length < 2) throw new Error('Keep at least one proposal.'); D().projects = D().projects.filter(p => p.id !== id); D().currentProjectId = D().projects[0].id; },
  'docs.ingest': ({name, text, kind, mode}) => {
    need('ingest'); const p = P();
    const hasBase = p.docs.some(d => d.kind === 'Base RFP');
    if(kind === 'Amendment'){
      if(!hasBase) throw new Error('Upload the base RFP before an amendment.');
      const ver = 'A' + String(p.amendments.length + 1).padStart(4, '0');
      const am = buildAmendment(p, name, text, mode, ver);
      p.amendments.push(am);
      p.docs.push({id: uid('d'), name, kind, ver, uploadedAt: now(), by: me().id, chars: text.length, text});
      log(p, 'Amendment uploaded', `${ver} (${name}): ${am.changes.length} changes, ${am.actions.length} proposed matrix updates`);
      return {amendment: am};
    }
    if(kind === 'Q&A' ){ p.docs.push({id: uid('d'), name, kind, ver: '—', uploadedAt: now(), by: me().id, chars: text.length, text}); log(p, 'Q&A document stored', name); return {}; }
    const paras = parseDoc(text);
    const ver = kind === 'Base RFP' ? 'Base' : 'Base+';
    if(kind === 'Base RFP' && hasBase) throw new Error('A base RFP is already loaded. Upload changes as an Amendment, or start a new proposal.');
    if(kind === 'Attachment' && !hasBase && !p.baseline.length){ /* allowed: PWS first */ }
    p.baseline = p.baseline.concat(paras);
    const reqs = extractReqs(paras, ver); numberReqs(p, reqs); p.reqs = p.reqs.concat(reqs);
    p.facts = Object.assign({}, extractFacts(p.baseline.map(x => x.text).join('\n')), p.facts.manual || {}, {manual: p.facts.manual});
    if(p.facts.optYears) p.rates.optYears = p.facts.optYears;
    autoLink(p.reqs);
    if(p.name === 'New Proposal' && p.facts.solNo) p.name = p.facts.solNo;
    p.docs.push({id: uid('d'), name, kind, ver, uploadedAt: now(), by: me().id, chars: text.length, text});
    if(p.outline.length) suggestLocations(p, true);
    log(p, 'Document ingested', `${name}: ${paras.length} paragraphs, ${reqs.length} requirements extracted`);
    return {paras: paras.length, reqs: reqs.length};
  },
  'docs.delete': ({id}) => { need('ingest'); const p = P(); p.docs = p.docs.filter(d => d.id !== id); log(p, 'Document removed', id); },
  'reqs.update': ({id, fields}) => {
    const p = P(); const r = p.reqs.find(x => x.id === id); if(!r) throw new Error('Not found');
    if(!canEditRow(r)) throw new Error('You can only edit requirements assigned to you.');
    if('owner' in fields && !can('editMatrix')) throw new Error('Only managers and volume leads assign owners.');
    if('owner' in fields && fields.owner && fields.owner !== r.owner) mail(p, fields.owner, `[${p.name}] ${reqLabel(p, id)} assigned to you`, `${r.paraRef}: ${r.text}\nProposal location: ${r.location || 'TBD'}`);
    if(fields.status === 'Retired') fields.active = false; else if(fields.status) fields.active = true;
    Object.assign(r, fields); log(p, 'Requirement updated', reqLabel(p, id) + ' ' + Object.keys(fields).join(', '));
  },
  'reqs.add': ({paraRef, text}) => {
    need('editMatrix'); const p = P(); const para = p.baseline.find(x => x.ref === paraRef) || {ref: paraRef, section: 'GEN'};
    const r = extractReqs([{ref: para.ref, section: para.section, text: 'shall ' + text}], 'Manual')[0] || {};
    Object.assign(r, {id: uid('r'), text, num: 0, paraRef: para.ref, section: para.section, type: classify(para.section, text), disq: isDisq(classify(para.section, text), text), lRef:'', mRef:'', pwsRef:'', owner:'', status:'Not started', location:'', evidence:'', notes:'Added manually', ver:'Manual', history:[], active:true});
    numberReqs(p, [r]); p.reqs.push(r); autoLink(p.reqs); if(p.outline.length) suggestLocations(p, true); log(p, 'Requirement added', reqLabel(p, r.id));
  },
  'reqs.relink': () => { need('editMatrix'); const p = P(); p.reqs.forEach(r => { r.lRef = r.mRef = r.pwsRef = ''; }); autoLink(p.reqs); log(p, 'Links rebuilt', ''); },
  'facts.update': ({facts}) => { need('ingest'); const p = P(); p.facts.manual = Object.assign({}, p.facts.manual || {}, facts); Object.assign(p.facts, facts); log(p, 'Key facts edited', Object.keys(facts).join(', ')); },
  'outline.generate': () => { need('editOutline'); const p = P(); if(!p.baseline.length) throw new Error('Load a solicitation first.'); genOutline(p); log(p, 'Outline generated', p.outline.length + ' nodes'); },
  'outline.update': ({id, fields}) => { need('editOutline'); const p = P(); const n = p.outline.find(x => x.id === id); if(fields.owner && fields.owner !== n.owner) mail(p, fields.owner, `[${p.name}] You own outline section ${n.num}`, `${n.title} — page budget ${n.pages || 'n/a'}`); Object.assign(n, fields); log(p, 'Outline updated', n.num); },
  'outline.add': ({parent, title}) => { need('editOutline'); const p = P(); const par = p.outline.find(x => x.id === parent); const sib = p.outline.filter(x => x.parent === parent); const n = {id: uid('o'), num: par ? `${par.level === 0 ? par.num.replace(/\.0$/, '') : par.num}.${sib.length + 1}` : `${p.outline.filter(x => x.level === 0).length + 1}.0`, title, level: par ? par.level + 1 : 0, volume: par ? par.volume : '', parent: parent || '', pages: null, owner: '', mParaRef: '', isTask: false}; const last = sib.length ? p.outline.indexOf(sib[sib.length - 1]) : (par ? p.outline.indexOf(par) : p.outline.length - 1); p.outline.splice(last + 1, 0, n); log(p, 'Outline node added', n.num + ' ' + title); },
  'outline.home': ({id, mParaRef}) => { need('editOutline'); const p = P(); p.outline.find(x => x.id === id).mParaRef = mParaRef; suggestLocations(p, true); log(p, 'Section M home assigned', mParaRef); },
  'outline.delete': ({id}) => { need('editOutline'); const p = P(); const kill = new Set([id]); let grew = true; while(grew){ grew = false; p.outline.forEach(n => { if(kill.has(n.parent) && !kill.has(n.id)){ kill.add(n.id); grew = true; } }); } p.outline = p.outline.filter(n => !kill.has(n.id)); log(p, 'Outline node deleted', id); },
  'drafts.save': ({id, text}) => { need('write'); const p = P(); p.drafts[id] = text; log(p, 'Draft saved', (p.outline.find(n => n.id === id) || {}).num || id); },
  'amend.apply': ({id, selected}) => {
    need('applyAmend'); const p = P(); const am = p.amendments.find(a => a.id === id); if(!am || am.status !== 'pending') throw new Error('Amendment not pending.');
    const sel = new Set(selected); const touched = new Set();
    am.actions.forEach(a => {
      a.applied = sel.has(a.id); if(!a.applied) return;
      if(a.kind === 'retire'){ const r = p.reqs.find(x => x.id === a.reqId); if(r){ r.history.push({ver: am.ver, ts: now(), change: 'Retired', old: r.text}); r.active = false; r.status = 'Retired'; if(r.owner) touched.add(r.owner); } }
      if(a.kind === 'update'){ const r = p.reqs.find(x => x.id === a.reqId); if(r){ r.history.push({ver: am.ver, ts: now(), change: 'Text changed', old: r.text, new: a.newText}); r.text = a.newText; r.type = a.newType; r.disq = a.newDisq; r.ver = am.ver; if(['Addressed','Verified','Drafted'].includes(r.status)) r.status = 'Needs rework'; if(r.owner) touched.add(r.owner); } }
      if(a.kind === 'add'){ const r = {...a.req, id: uid('r'), num: 0, notes: 'Added by ' + am.ver, history: [{ver: am.ver, ts: now(), change: 'Added'}]}; numberReqs(p, [r]); p.reqs.push(r); a.newReqId = r.id; }
    });
    p.baseline = am.merged;
    const manual = p.facts.manual || {};
    const keepManual = Object.fromEntries(Object.entries(manual).filter(([k]) => !am.factChanges.find(f => f.key === k)));
    p.facts = Object.assign({}, am.newFacts, keepManual, {manual: keepManual});
    autoLink(p.reqs); if(p.outline.length) suggestLocations(p, true);
    am.status = 'applied'; am.appliedAt = now(); am.appliedBy = me().id;
    touched.forEach(uidd => mail(p, uidd, `[${p.name}] ${am.ver} changed requirements you own`, `Amendment ${am.ver} (${am.name}) updated or retired requirements assigned to you. Review the Compliance Matrix rows marked "Needs rework" or "Retired".`));
    am.factChanges.forEach(fc => D().users.filter(u => ['Admin','Proposal Manager'].includes(u.role)).forEach(u => mail(p, u.id, `[${p.name}] ${am.ver}: ${FACT_LABELS[fc.key] || fc.key} changed`, `${fc.old || '—'} → ${fc.new}`)));
    log(p, 'Amendment applied', `${am.ver}: ${[...sel].length} of ${am.actions.length} updates accepted`);
  },
  'amend.discard': ({id}) => { need('applyAmend'); const p = P(); const am = p.amendments.find(a => a.id === id); am.status = 'discarded'; log(p, 'Amendment discarded', am.ver); },
  'amend.ack': ({id, ack}) => { need('applyAmend'); const p = P(); p.amendments.find(a => a.id === id).ack = ack; log(p, 'Acknowledgment ' + (ack ? 'confirmed' : 'cleared'), id); },
  'qa.save': q => { need('qa'); const p = P(); if(q.id) Object.assign(p.qa.find(x => x.id === q.id), q); else p.qa.push({...q, id: uid('q'), ts: now(), by: me().id}); log(p, 'Q&A log updated', short(q.question, 60)); },
  'qa.delete': ({id}) => { need('qa'); const p = P(); p.qa = p.qa.filter(x => x.id !== id); },
  'themes.save': t => { need('themes'); const p = P(); if(t.id) Object.assign(p.themes.find(x => x.id === t.id), t); else p.themes.push({...t, id: uid('t')}); log(p, 'Win theme saved', t.title); },
  'themes.delete': ({id}) => { need('themes'); const p = P(); p.themes = p.themes.filter(x => x.id !== id); },
  'pricing.rates': ({rates}) => { need('price'); Object.assign(P().rates, rates); },
  'pricing.lcat': l => { need('price'); const p = P(); if(l.id) Object.assign(p.lcats.find(x => x.id === l.id), l); else p.lcats.push({...l, id: uid('l')}); },
  'pricing.lcatDelete': ({id}) => { need('price'); const p = P(); p.lcats = p.lcats.filter(x => x.id !== id); p.staffing = p.staffing.filter(s => s.lcat !== id); },
  'pricing.staff': s => { need('price'); const p = P(); if(s.id) Object.assign(p.staffing.find(x => x.id === s.id), s); else p.staffing.push({...s, id: uid('s')}); },
  'pricing.staffDelete': ({id}) => { need('price'); const p = P(); p.staffing = p.staffing.filter(x => x.id !== id); },
  'reviews.save': rv => { need('review'); const p = P(); const r = {...rv, id: uid('rv'), ts: now(), by: me().id}; p.reviews.unshift(r); const n = p.outline.find(x => x.id === rv.node); if(n && n.owner) mail(p, n.owner, `[${p.name}] ${rv.color} Team ${rv.finding} on ${n.num}`, rv.comment); log(p, 'Review finding added', `${rv.color}: ${rv.finding}`); },
  'reviews.delete': ({id}) => { need('review'); const p = P(); p.reviews = p.reviews.filter(x => x.id !== id); },
  'settings.update': s => { Object.assign(P().settings, s); },
  'project.touch': () => { need('ingest'); },
  'matrix.exported': ({kind}) => { log(P(), 'Matrix exported', kind); },
  'report.exported': ({id, fmt}) => { log(P(), 'Report exported', `${id} (${fmt})`); },
  'mail.markSent': ({id}) => { const m = P().mail.find(x => x.id === id); if(m) m.status = 'Sent (simulated)'; },
  'data.import': ({json}) => { need('manageUsers'); const d = JSON.parse(json); if(d.projects && d.users){ Store.data = {...d, currentUserId: d.users.find(u => u.id === D().currentUserId) ? D().currentUserId : d.users[0].id}; } else if(d.docs && d.reqs){ d.id = uid('p'); D().projects.push(d); D().currentProjectId = d.id; } else throw new Error('Unrecognized file.'); },
  'data.reset': () => { need('manageUsers'); const u = me().name; Store.data = seed(); Store.data.currentUserId = (Store.data.users.find(x => x.name === u) || Store.data.users[0]).id; }
};
const SERVER_ACTIONS = new Set(['auth.login','auth.logout','users.save','users.delete','projects.create','projects.select','projects.delete','data.import','data.reset']);
const API = {
  async call(action, payload = {}){
    if(SERVER_ACTIONS.has(action)){ const r = await srv(action, payload); if(r.state) Store.apply(r.state); return r.result; }
    const h = Handlers[action]; if(!h) throw new Error('Unknown action ' + action);
    const p = P(), idx = D().projects.indexOf(p), snap = JSON.stringify(p);
    const restore = () => { D().projects[idx] = JSON.parse(snap); };
    let result;
    try { result = h(payload); } catch(e){ restore(); throw e; }
    try {
      const r = await srv('project.save', {action, actionPayload: action === 'reqs.update' ? payload : {}, projectId: P().id, baseVersion: Store.ver, project: P()});
      Store.ver = r.version; if(r.project) D().projects[idx] = r.project;
    } catch(e){
      restore();
      if(e.status === 409){ await Store.load(); render(); throw new Error('Someone else just changed this proposal. The latest version is loaded — please repeat your change.'); }
      if(e.status === 401 || e.status === 419){ await Store.load().catch(() => {}); render(); }
      throw e;
    }
    return result;
  }
};
async function act(action, payload, okMsg){
  try { const r = await API.call(action, payload); if(okMsg) toast(okMsg, 'ok'); render(); return r; }
  catch(e){ toast(e.message, 'bad'); console.error(e); return null; }
}

/* =========================================================================
   5. UI shell
   ========================================================================= */
function toast(msg, kind = ''){ const t = document.createElement('div'); t.className = 'toast ' + kind; t.textContent = msg; $('#toasts').appendChild(t); setTimeout(() => t.remove(), 4200); }
function modal(title, html, onOk, okLabel = 'Save'){
  $('#modal').innerHTML = `<div class="mbox"><h3>${esc(title)}</h3><div class="mbody">${html}</div><div class="mfoot"><button class="btn" onclick="closeModal()">${onOk ? 'Cancel' : 'Close'}</button>${onOk ? `<button class="btn pri" id="mok">${esc(okLabel)}</button>` : ''}</div></div>`;
  $('#modal').classList.add('open');
  if(onOk) $('#mok').onclick = async () => { if(await onOk() !== false) closeModal(); };
}
function closeModal(){ $('#modal').classList.remove('open'); $('#modal').innerHTML = ''; }
const NAV = [
  ['Workspace'], ['dashboard','Dashboard'], ['documents','Documents'], ['shred','Shred Review'], ['matrix','Compliance Matrix'], ['amendments','Amendments & Q&A'],
  ['Write'], ['outline','Outline'], ['drafts','Drafts & Gap Check'], ['themes','Win Themes'], ['pricing','Pricing'],
  ['Review & manage'], ['reviews','Color Reviews'], ['exports','Exports'], ['schedule','Schedule'], ['notifications','Notifications'], ['users','Users & Roles'], ['data','Data & Migration'],
  ['Support'], ['help','Help'], ['about','About']
];
const pageHead = (title, sub = '', actions = '') => `<div class="row sb"><div><h1>${title}</h1>${sub ? `<p class="sub">${sub}</p>` : ''}</div>${actions ? `<div class="row">${actions}</div>` : ''}</div>`;
const route = () => (location.hash.replace(/^#\/?/, '') || 'dashboard').split('?')[0];
function navCounts(p){
  const s = stats(p);
  return {matrix: s.total ? s.total : '', amendments: p.amendments.filter(a => a.status === 'pending').length ? {v: p.amendments.filter(a => a.status === 'pending').length, bad: 1} : '', drafts: '', notifications: p.mail.filter(m => m.status === 'Queued').length || '', outline: s.orphanM ? {v: s.orphanM, bad: 1} : ''};
}
function render(){
  const root = $('#root');
  if(!me()){ root.innerHTML = loginView(); return; }
  _gapMemo = null;
  const p = P(), r = route(), cnt = navCounts(p);
  const view = V[r] || V.dashboard;
  root.innerHTML = `<div class="app">
    <header>
      <button class="btn navbtn" onclick="toggleNav()" aria-label="Open menu" aria-controls="sidenav"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
      <div class="brand">${LOGO}<span class="brand-name">Proposal Workbench</span><small>${window.SERVER_MODE ? 'Proposal management' : 'Proposal management · POC'}</small></div>
      <select data-tour="switcher" onchange="act('projects.select',{id:this.value})" title="Proposal">${D().projects.map(x => `<option value="${x.id}" ${x.id === p.id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select>
      ${can('manageProjects') ? `<button class="btn sm" onclick="newProject()" title="New proposal" aria-label="New proposal" style="white-space:nowrap">+<span class="lbl"> Proposal</span></button>` : ''}
      <div class="sp"></div>
      <button class="btn sm" data-tour="tourbtn" onclick="Tour.start()" title="Guided tour">Tour</button>
      <a class="btn sm" href="#/help" title="Help">Help</a>
      <div class="hwrap"><button class="btn" onclick="toggleMenu(event)" aria-haspopup="true"><span class="av">${esc(me().name.split(/\s+/).map(w => w[0]).join('').slice(0, 2).toUpperCase())}</span><span id="userNm">${esc(me().name)}</span> ▾</button>
        <div class="pop menu" id="umenu" hidden onclick="event.stopPropagation()"><div class="mhead"><b>${esc(me().name)}</b>${esc(me().email || '')}<div style="margin-top:4px"><span class="badge">${esc(me().role)}</span></div></div>
          <a href="#/help" onclick="$('#umenu').hidden=true">Help</a><button onclick="$('#umenu').hidden=true;Tour.start()">Take the guided tour</button><a href="#/about" onclick="$('#umenu').hidden=true">About</a>
          <div class="tp">${Appearance.controls()}</div>
          <button onclick="act('auth.logout')">${window.SERVER_MODE && !Store.demo ? 'Sign out' : 'Switch user'}</button></div></div>
    </header>
    <div class="scrim" onclick="toggleNav(false)"></div>
    <nav id="sidenav" data-tour="nav">${NAV.map(n => n.length === 1 ? `<div class="grp">${n[0]}</div>` : (() => { const c = cnt[n[0]]; const cv = c && typeof c === 'object' ? `<span class="cnt bad">${c.v}</span>` : (c ? `<span class="cnt">${c}</span>` : ''); return `<a href="#/${n[0]}" class="${r === n[0] ? 'on' : ''}">${n[1]}${cv}</a>`; })()).join('')}<div class="foot">${esc(APP.name)} v${esc(APP.version)}</div></nav>
    <main id="main">${view(p)}</main>
  </div>`;
  if(V[r + '_after']) V[r + '_after'](p);
  if(Tour.on) Tour.redraw(); else Tour.maybeOffer();
}
function loginView(){
  const head = `<div class="brand">${LOGO}Proposal Workbench <small>Proposal management</small></div><h1>Sign in</h1>`;
  if(Store.demo) return `<div class="authwrap"><div class="login">${head}<p class="sub">Demo mode: pick a user, no password needed. Set DEMO_MODE to false in index.php to require sign-in.</p>
    ${D().users.map(u => `<div class="u" onclick="act('auth.login',{userId:'${u.id}'})"><div><b>${esc(u.name)}</b><div class="small muted">${esc(u.email)}</div></div><span class="chip">${esc(u.role)}</span></div>`).join('')}</div></div>`;
  return `<div class="authwrap"><div class="login">${head}
    <form onsubmit="event.preventDefault();act('auth.login',{email:this.email.value,password:this.password.value})">
    <label class="f">User name or e-mail</label><input name="email" type="email" autocomplete="username" required>
    <label class="f">Password</label><input name="password" type="password" autocomplete="current-password" required>
    <button class="btn pri big" style="margin-top:14px;width:100%">Sign in</button></form></div></div>`;
}
function newProject(){ modal('New proposal', `<label class="f">Name</label><input id="np" placeholder="e.g. FDIC EIS — ITAS IV">`, () => act('projects.create', {name: $('#np').value.trim() || 'New Proposal'}, 'Proposal created')); }
window.addEventListener('hashchange', render);

/* =========================================================================
   6. Views
   ========================================================================= */
const V = {};
function stats(p){
  const a = p.reqs.filter(r => r.active); const done = a.filter(r => ['Addressed','Verified'].includes(r.status)).length;
  return {total: a.length, done, cov: a.length ? Math.round(done * 100 / a.length) : 0, unassigned: a.filter(r => !r.owner).length, noLoc: a.filter(r => !r.location).length, rework: a.filter(r => r.status === 'Needs rework').length, orphanM: p.outline.length ? orphans(p).length : 0, disq: a.filter(r => r.disq)};
}
const emptyState = (msg) => `<div class="card"><p>${msg}</p><div class="row"><a class="btn pri" href="#/documents">Go to Documents</a>${can('ingest') ? `<button class="btn" onclick="loadDemo()">Load quick demo</button><a class="btn" href="#/help">Browse training samples</a>` : ''}</div></div>`;

/* ---------- Dashboard ---------- */
V.dashboard = p => {
  const s = stats(p), f = p.facts, dd = daysTo(f.dueDate);
  if(!p.baseline.length) return `<h1>${esc(p.name)}</h1><p class="sub">Start by loading a solicitation package.</p>${emptyState('No solicitation loaded yet. Upload an RFP (PDF, DOCX or TXT), or load the built-in sample to see the full workflow.')}`;
  const gapList = gaps(p); const ms = milestones(p).filter(m => m.date >= new Date()).slice(0, 4);
  const pend = p.amendments.filter(a => a.status === 'pending');
  const factRows = Object.keys(FACT_LABELS).filter(k => f[k] && (k !== 'pageLimits' || f[k].length)).map(k => `<tr><th style="position:static;width:40%">${FACT_LABELS[k]}</th><td>${k === 'pageLimits' ? f[k].map(v => esc(v.volume + ': ' + v.pages + ' pp')).join('<br>') : esc(f[k])}</td></tr>`).join('');
  return `<div class="row sb"><div><h1>${esc(p.name)}</h1><p class="sub">${esc(f.solNo || '')} ${f.contractType ? '· ' + esc(f.contractType) : ''}</p></div>
    <div class="row">${can('ingest') ? `<button class="btn" onclick="editFacts()">Edit key facts</button>` : ''}<a class="btn pri" href="#/matrix">Open matrix</a></div></div>
    ${pend.length ? `<div class="callout"><b>${pend.length} amendment${pend.length > 1 ? 's' : ''} waiting for review.</b> <a href="#/amendments">Review impact →</a></div>` : ''}
    <div class="tiles">
      <div class="tile hero"><div class="v">${dd === null ? '—' : dd}</div><div class="l">days to due date${dd !== null && dd < 10 ? ' · final stretch' : ''}</div></div>
      <div class="tile"><div class="v">${s.total}</div><div class="l">active requirements</div></div>
      <div class="tile ${s.cov >= 90 ? 'ok' : s.cov < 50 ? 'warn' : ''}"><div class="v">${s.cov}%</div><div class="l">addressed / verified</div><div class="bar"><i style="width:${s.cov}%"></i></div></div>
      <div class="tile ${s.unassigned ? 'warn' : 'ok'}"><div class="v">${s.unassigned}</div><div class="l">unassigned rows</div></div>
      <div class="tile ${s.orphanM ? 'bad' : 'ok'}"><div class="v">${p.outline.length ? s.orphanM : '—'}</div><div class="l">Section M orphans</div></div>
      <div class="tile ${gapList.length ? 'warn' : 'ok'}"><div class="v">${gapList.length}</div><div class="l">open gap flags</div></div>
      <div class="tile ${s.rework ? 'bad' : ''}"><div class="v">${s.rework}</div><div class="l">need rework (amendments)</div></div>
    </div>
    <div class="grid g2">
      <div class="card" data-tour="facts"><h2>Key facts</h2><table>${factRows || '<tr><td class="muted">No facts detected — edit them manually.</td></tr>'}</table></div>
      <div class="card" data-tour="disq"><h2>Disqualifier checklist</h2><p class="small muted">Format rules, certifications and "unacceptable if…" items. Green once Verified.</p>
        ${s.disq.length ? s.disq.map(r => `<div class="row" style="padding:4px 0;border-bottom:1px solid var(--line);flex-wrap:nowrap;align-items:flex-start"><span class="chip ${r.status === 'Verified' ? 'ok' : ['Addressed'].includes(r.status) ? 'warn' : 'bad'}">${r.status === 'Verified' ? 'OK' : r.status === 'Addressed' ? 'Check' : 'Open'}</span><span class="small"><b>${reqLabel(p, r.id)}</b> ${esc(short(r.text, 110))}</span></div>`).join('') : '<p class="muted">None detected.</p>'}</div>
      <div class="card"><h2>Coming up</h2>${ms.length ? ms.map(m => `<div class="ms"><div class="d">${fmtD(m.date)}</div><div>${esc(m.name)}</div></div>`).join('') : '<p class="muted">Set a due date to plan the schedule.</p>'}<p><a href="#/schedule">Full schedule →</a></p></div>
      <div class="card"><h2>Coverage by volume</h2>${coverageByVolume(p)}</div>
      <div class="card"><h2>Recent activity</h2>${p.log.slice(0, 10).map(l => `<div class="small" style="padding:4px 0;border-bottom:1px solid var(--line)"><span class="muted">${fmtDT(l.ts)} · ${esc(userName(l.user))}</span><br><b>${esc(l.action)}</b> ${esc(short(l.detail, 120))}</div>`).join('') || '<p class="muted">No activity yet.</p>'}</div>
    </div>`;
};
function coverageByVolume(p){
  if(!p.outline.length) return `<p class="muted">Generate the outline to see coverage by volume.</p><a class="btn" href="#/outline">Outline →</a>`;
  return p.outline.filter(n => n.level === 0).map(v => {
    const prefix = v.num.replace(/\.0$/, '');
    const rs = p.reqs.filter(r => r.active && (r.location === v.num || r.location.startsWith(prefix + '.')));
    const done = rs.filter(r => ['Addressed','Verified'].includes(r.status)).length; const pct = rs.length ? Math.round(done * 100 / rs.length) : 0;
    return `<div style="margin:8px 0"><div class="row sb small"><b>${esc(v.title)}</b><span>${done}/${rs.length}</span></div><div class="bar"><i style="width:${pct}%"></i></div></div>`;
  }).join('');
}
function editFacts(){
  const f = P().facts; const keys = ['solNo','dueDate','dueTime','qaDue','submission','naics','setAside','contractType','font','margins'];
  modal('Edit key facts', keys.map(k => `<label class="f">${FACT_LABELS[k]}</label><input data-k="${k}" value="${esc(f[k] || '')}">`).join('') + `<p class="small muted">Manual edits are kept when documents are re-parsed, unless an amendment changes the same fact.</p>`,
    () => { const facts = {}; document.querySelectorAll('#modal [data-k]').forEach(i => { if(i.value !== (f[i.dataset.k] || '')) facts[i.dataset.k] = i.value; }); return act('facts.update', {facts}, 'Key facts saved'); });
}

/* ---------- Documents ---------- */
V.documents = p => {
  const hasBase = p.docs.some(d => d.kind === 'Base RFP');
  return `<h1>Documents</h1><p class="sub">Upload the solicitation package. PDF, DOCX and TXT are parsed in the browser; every requirement keeps a link to its source paragraph.</p>
  ${can('ingest') ? `<div class="card">
    <div class="row" style="margin-bottom:10px">
      <label class="small">Document type <select id="dkind">${['Base RFP','Attachment','Amendment','Q&A'].map(k => `<option ${(!hasBase && k === 'Base RFP') || (hasBase && k === 'Amendment') ? 'selected' : ''}>${k}</option>`).join('')}</select></label>
      <label class="small">Amendment format <select id="dmode"><option value="full">Full conformed RFP (detects deletions)</option><option value="pages">Change pages only</option></select></label>
    </div>
    <div class="drop" id="drop"><b>Drop files here</b> or <label class="btn sm" style="display:inline-block">Browse<input type="file" id="dfile" multiple accept=".pdf,.docx,.txt,.md" hidden></label> <button class="btn sm" onclick="pasteDoc()">Paste text</button>
      <div class="small muted" style="margin-top:6px">Base RFP first, then attachments (e.g. a separate PWS), then amendments in order.</div><div id="dstatus" class="small" style="margin-top:8px"></div></div>
    <div class="row" style="margin-top:12px"><span class="small muted">No RFP handy? Load a full sample from the library below, or:</span><button class="btn sm" onclick="loadDemo()">Load sample RFP + demo data</button><button class="btn sm" onclick="loadSampleAmendment()" ${hasBase ? '' : 'disabled'}>Upload sample Amendment 0001</button></div>
  </div>` : `<div class="card muted">Your role can view documents but not upload them.</div>`}
  <h2 style="margin-top:6px">Sample proposal library</h2><p class="small muted">Fully loaded federal pursuits at different stages, for demos and training.</p>${sampleCards(false)}
  <div class="card"><h2>Package (${p.docs.length})</h2>${p.docs.length ? `<div class="tw"><table class="mid"><tr><th>Name</th><th>Type</th><th>Version</th><th>Size</th><th>Uploaded</th><th></th></tr>
    ${p.docs.map(d => `<tr><td>${esc(d.name)}</td><td><span class="chip">${esc(d.kind)}</span></td><td>${esc(d.ver)}</td><td>${(d.chars / 1000).toFixed(1)}k chars</td><td class="small">${fmtDT(d.uploadedAt)}<br><span class="muted">${esc(userName(d.by))}</span></td><td><button class="btn sm" onclick="viewDoc('${d.id}')">View text</button> ${can('ingest') ? `<button class="btn sm danger" onclick="if(confirm('Remove this document record? Extracted requirements stay.'))act('docs.delete',{id:'${d.id}'})">Remove</button>` : ''}</td></tr>`).join('')}</table></div>` : '<p class="muted">Nothing uploaded yet.</p>'}</div>`;
};
V.documents_after = () => {
  const drop = $('#drop'); if(!drop) return;
  const handle = files => ingestFiles([...files]);
  $('#dfile').onchange = e => handle(e.target.files);
  ['dragenter','dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('over'); }));
  ['dragleave','drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('over'); }));
  drop.addEventListener('drop', e => handle(e.dataTransfer.files));
};
async function readFile(file){
  const ext = file.name.split('.').pop().toLowerCase();
  if(ext === 'pdf'){
    await loadScript(CDN.pdf); pdfjsLib.GlobalWorkerOptions.workerSrc = CDN.pdfWorker;
    const pdf = await pdfjsLib.getDocument({data: await file.arrayBuffer()}).promise; let out = '';
    for(let i = 1; i <= pdf.numPages; i++){
      const c = await (await pdf.getPage(i)).getTextContent(); let lastY = null, line = '';
      c.items.forEach(it => { const y = Math.round(it.transform[5]); if(lastY !== null && Math.abs(y - lastY) > 2){ out += line.trim() + '\n'; line = ''; } line += (line && !/\s$/.test(line) && !/^\s/.test(it.str) ? ' ' : '') + it.str; lastY = y; });
      out += line.trim() + '\n\n';
    }
    return out;
  }
  if(ext === 'docx'){ await loadScript(CDN.mammoth); return (await mammoth.extractRawText({arrayBuffer: await file.arrayBuffer()})).value; }
  return await file.text();
}
async function ingestFiles(files){
  const kind = $('#dkind').value, mode = $('#dmode').value, st = $('#dstatus');
  for(const f of files){
    st.innerHTML = `<span class="spin"></span> Reading ${esc(f.name)}…`;
    try { const text = await readFile(f); if(window.SERVER_MODE){ try { await srv('docs.upload', {projectId: P().id, kind}, f); } catch(e){ toast(f.name + ': original file not stored — ' + e.message, 'bad'); } } if(!text.trim()) throw new Error('No text found (scanned PDFs need OCR first).'); const r = await act('docs.ingest', {name: f.name, text, kind, mode}); if(r) toast(kind === 'Amendment' ? `${f.name}: ${r.amendment.changes.length} changes found — review on the Amendments page` : `${f.name}: ${r.reqs || 0} requirements extracted`, 'ok'); }
    catch(e){ toast(f.name + ': ' + e.message, 'bad'); }
  }
  if(kind === 'Amendment') location.hash = '#/amendments';
}
function pasteDoc(){
  modal('Paste solicitation text', `<label class="f">Name</label><input id="pn" value="Pasted text"><label class="f">Text</label><textarea id="pt" style="min-height:240px" placeholder="Paste the RFP, a section, or an amendment…"></textarea>`,
    async () => { const kind = $('#dkind').value; const r = await act('docs.ingest', {name: $('#pn').value, text: $('#pt').value, kind, mode: $('#dmode').value}); if(r && kind === 'Amendment') location.hash = '#/amendments'; return !!r; }, 'Ingest');
}
function viewDoc(id){ const d = P().docs.find(x => x.id === id); modal(d.name, `<pre style="white-space:pre-wrap;font-size:12px;max-height:60vh;overflow:auto">${esc(d.text)}</pre>`); }

/* ---------- Shred review ---------- */
V.shred = p => {
  if(!p.baseline.length) return `<h1>Shred Review</h1>` + emptyState('Load a solicitation to review extracted requirements.');
  const sec = qp('s') || 'L';
  const secs = [...new Set(p.baseline.map(x => x.section))];
  const paras = p.baseline.filter(x => x.section === sec);
  const reqBy = {}; p.reqs.forEach(r => (reqBy[r.paraRef] = reqBy[r.paraRef] || []).push(r));
  return `<h1>Shred Review</h1><p class="sub">Every "shall / must / will" statement is pulled out with its source paragraph. Retire false positives, or add a paragraph the extractor missed.</p>
  <div class="row" style="margin-bottom:12px">${secs.map(s => { const n = p.reqs.filter(r => r.active && r.section === s).length; return `<a class="btn sm ${s === sec ? 'pri' : ''}" href="#/shred?s=${s}">${s === 'GEN' ? 'Cover' : 'Section ' + s} <span class="small">(${n})</span></a>`; }).join('')}</div>
  <div class="card">${paras.map(x => {
    const rs = (reqBy[x.ref] || []);
    if(x.heading) return `<h3 style="margin-top:14px">${esc(x.text)}</h3>`;
    let html = esc(x.text); rs.filter(r => r.active).forEach(r => { const e = esc(r.text); if(html.includes(e)) html = html.replace(e, `<span class="req-hl">${e}</span>`); });
    html = html.replace(/\b(shall|must|will)\b/gi, '<b>$1</b>');
    return `<div class="para ${rs.some(r => r.active) ? 'has' : ''}"><span class="ref">${esc(x.ref)}</span>${html}
      <div style="margin-top:6px">${rs.map(r => `<span class="chip ${r.active ? '' : 'bad'}" title="${esc(r.text)}">${reqLabel(p, r.id)} · ${esc(r.type)}${r.disq ? ' · ⚠' : ''}${r.active ? '' : ' · retired'}</span>${can('editMatrix') ? (r.active ? `<button class="btn sm" onclick="act('reqs.update',{id:'${r.id}',fields:{status:'Retired',notes:'Rejected in shred review'}})">Retire</button>` : `<button class="btn sm" onclick="act('reqs.update',{id:'${r.id}',fields:{status:'Not started'}})">Restore</button>`) : ''} `).join('')}
      ${can('editMatrix') ? `<button class="btn sm" onclick="addReqFrom('${esc(x.ref)}')">+ Add as requirement</button>` : ''}</div></div>`;
  }).join('')}</div>`;
};
function addReqFrom(ref){ modal('Add requirement from ' + ref, `<label class="f">Requirement text</label><textarea id="art">${esc(paraText(P(), ref))}</textarea>`, () => act('reqs.add', {paraRef: ref, text: $('#art').value.trim()}, 'Requirement added')); }

/* ---------- Compliance matrix ---------- */
const MF = {q: '', type: '', sec: '', status: '', owner: '', retired: false};
V.matrix = p => {
  if(!p.baseline.length) return `<h1>Compliance Matrix</h1>` + emptyState('The matrix is built automatically when you load a solicitation.');
  const users = D().users;
  let rows = p.reqs.filter(r => (MF.retired || r.active) && (!MF.type || r.type === MF.type) && (!MF.sec || r.section === MF.sec) && (!MF.status || r.status === MF.status) && (!MF.owner || (MF.owner === '_none' ? !r.owner : r.owner === MF.owner)) && (!MF.q || norm(r.text + ' ' + r.paraRef + ' ' + r.location + ' ' + reqLabel(p, r.id)).includes(norm(MF.q))));
  const s = stats(p);
  const lnk = id => id ? `<a href="#/matrix" onclick="MF.q='${reqLabel(p, id)}';render();return false" class="chip">${reqLabel(p, id)}</a>` : '<span class="muted small">—</span>';
  const locs = ['All volumes', 'Reps & Certs', 'Basis of award — no response', ...p.outline.map(n => n.num)];
  return `<div class="row sb"><div><h1>Compliance Matrix</h1><p class="sub">Three-way trace: Section L instruction ↔ Section M criterion ↔ PWS task ↔ proposal location. ${s.total} active · ${s.cov}% addressed · ${s.unassigned} unassigned · ${s.noLoc} without location.</p></div>
    <div class="row"><button class="btn" onclick="exportMatrix('internal')">Export internal</button><button class="btn pri" data-tour="export" onclick="exportMatrix('submission')">Export submission matrix</button></div></div>
  <div class="card"><div class="row">
    <input placeholder="Search text, ref, R-ID…" value="${esc(MF.q)}" oninput="MF.q=this.value;clearTimeout(window._mt);window._mt=setTimeout(()=>{render();const i=document.querySelector('main input');i.focus();i.setSelectionRange(i.value.length,i.value.length)},300)" style="min-width:220px">
    <select onchange="MF.sec=this.value;render()"><option value="">All sections</option>${[...new Set(p.reqs.map(r => r.section))].map(x => `<option ${MF.sec === x ? 'selected' : ''}>${x}</option>`).join('')}</select>
    <select onchange="MF.type=this.value;render()"><option value="">All types</option>${REQ_TYPES.map(x => `<option ${MF.type === x ? 'selected' : ''}>${x}</option>`).join('')}</select>
    <select onchange="MF.status=this.value;render()"><option value="">All statuses</option>${STATUSES.map(x => `<option ${MF.status === x ? 'selected' : ''}>${x}</option>`).join('')}</select>
    <select onchange="MF.owner=this.value;render()"><option value="">All owners</option><option value="_none" ${MF.owner === '_none' ? 'selected' : ''}>Unassigned</option>${users.map(u => `<option value="${u.id}" ${MF.owner === u.id ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select>
    <label class="small"><input type="checkbox" ${MF.retired ? 'checked' : ''} onchange="MF.retired=this.checked;render()"> show retired</label>
    ${can('editMatrix') ? `<button class="btn sm" onclick="act('reqs.relink',{},'Links rebuilt')">Rebuild L/M/PWS links</button>` : ''}
    <span class="small muted">${rows.length} shown</span></div></div>
  <div class="tw" data-tour="matrix"><table class="wide"><tr><th>ID</th><th>Source</th><th style="min-width:300px">Requirement</th><th>L</th><th>M</th><th>PWS</th><th style="min-width:110px">Location</th><th style="min-width:130px">Owner</th><th style="min-width:120px">Status</th><th style="min-width:150px">Evidence / proof point</th><th style="min-width:130px">Internal notes</th></tr>
  ${rows.map(r => { const ed = canEditRow(r); const dis = ed ? '' : 'disabled'; return `<tr style="${r.active ? '' : 'opacity:.5'}">
    <td><b>${reqLabel(p, r.id)}</b>${r.history.length ? `<br><a href="#" class="small" onclick="showHistory('${r.id}');return false">${esc(r.ver)} ⟲</a>` : ''}</td>
    <td><span class="chip ${r.section}">${esc(r.section)}</span><div class="small muted">${esc(r.paraRef)}</div></td>
    <td>${esc(r.text)}<div><span class="chip">${esc(r.type)}</span>${r.disq ? '<span class="chip bad">disqualifier</span>' : ''}</div></td>
    <td>${r.section === 'L' ? '' : lnk(r.lRef)}</td><td>${r.section === 'M' ? '' : lnk(r.mRef)}</td><td>${['C','PWS'].includes(r.section) ? '' : lnk(r.pwsRef)}</td>
    <td><input list="locs" value="${esc(r.location)}" ${dis} onchange="act('reqs.update',{id:'${r.id}',fields:{location:this.value}})"></td>
    <td><select ${can('editMatrix') ? '' : 'disabled'} onchange="act('reqs.update',{id:'${r.id}',fields:{owner:this.value}})"><option value="">— unassigned —</option>${users.map(u => `<option value="${u.id}" ${r.owner === u.id ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select></td>
    <td><select ${dis} onchange="act('reqs.update',{id:'${r.id}',fields:{status:this.value}})">${STATUSES.map(x => `<option ${r.status === x ? 'selected' : ''}>${x}</option>`).join('')}</select></td>
    <td><input value="${esc(r.evidence)}" ${dis} placeholder="metric, method, CPARS…" onchange="act('reqs.update',{id:'${r.id}',fields:{evidence:this.value}})"></td>
    <td><input value="${esc(r.notes)}" ${dis} onchange="act('reqs.update',{id:'${r.id}',fields:{notes:this.value}})"></td></tr>`; }).join('')}
  </table></div><datalist id="locs">${locs.map(l => `<option value="${esc(l)}">`).join('')}</datalist>`;
};
function showHistory(id){ const p = P(), r = p.reqs.find(x => x.id === id); modal(reqLabel(p, id) + ' history', r.history.map(h => `<div class="para"><b>${esc(h.ver)}</b> · ${esc(h.change)} <span class="muted small">${fmtDT(h.ts)}</span>${h.old && h.new ? `<div style="margin-top:6px">${wordDiff(h.old, h.new)}</div>` : h.old ? `<div><del>${esc(h.old)}</del></div>` : ''}</div>`).join('') || 'No changes.'); }
function exportMatrix(kind){
  const id = kind === 'submission' ? 'matrix-sub' : 'matrix-int';
  modal(kind === 'submission' ? 'Export submission matrix' : 'Export internal matrix', `<p>Choose a format. The submission version removes owners, statuses and notes.</p><div class="row">${fmtButtons(id, true)}</div><p class="small muted">More reports are on the <a href="#/exports" onclick="closeModal()">Exports</a> page.</p>`);
}

/* ---------- Amendments & Q&A ---------- */
V.amendments = p => {
  const pend = p.amendments.filter(a => a.status === 'pending'), done = p.amendments.filter(a => a.status !== 'pending');
  const amb = p.baseline.length ? ambiguities(p) : [];
  return `<h1>Amendments &amp; Q&amp;A</h1><p class="sub">Each amendment is compared with the current baseline. Review the redline and the proposed matrix updates, then apply. Owners of affected rows are notified.</p>
  ${pend.map(a => amendCard(p, a)).join('') || `<div class="card muted">No amendments waiting. Upload one on the Documents page (type: Amendment).</div>`}
  <div class="card"><h2>Amendment log &amp; acknowledgments</h2>${done.length ? `<table><tr><th>Version</th><th>File</th><th>Status</th><th>Changes</th><th>Applied</th><th>Acknowledged in submission</th></tr>${done.map(a => `<tr><td><b>${esc(a.ver)}</b></td><td>${esc(a.name)}</td><td><span class="chip ${a.status === 'applied' ? 'ok' : 'bad'}">${a.status}</span></td><td>${a.changes.length} changes · ${a.actions.filter(x => x.applied).length}/${a.actions.length} updates accepted</td><td class="small">${fmtDT(a.appliedAt)} ${esc(userName(a.appliedBy))}</td><td>${a.status === 'applied' ? `<label><input type="checkbox" ${a.ack ? 'checked' : ''} ${can('applyAmend') ? '' : 'disabled'} onchange="act('amend.ack',{id:'${a.id}',ack:this.checked})"> SF-30 / cover letter</label>` : ''}</td></tr>`).join('')}</table>` : '<p class="muted">None yet.</p>'}
    ${done.some(a => a.status === 'applied' && !a.ack) ? '<p class="bad-t small">⚠ Unacknowledged amendments are a common cause of rejection.</p>' : ''}</div>
  <div class="grid g2">
    <div class="card" data-tour="questions"><h2>Suggested clarification questions</h2><p class="small muted">Vague wording, Section M items with no Section L instruction, and conflicting limits. Submit before the questions deadline${p.facts.qaDue ? ' (' + esc(p.facts.qaDue) + ')' : ''}.</p>
      ${amb.map((x, i) => `<div class="para"><span class="chip warn">${esc(x.kind)}</span> ${esc(x.q)} ${can('qa') ? `<button class="btn sm" onclick="addQa(${i})">Add to Q&amp;A log</button>` : ''}</div>`).join('') || '<p class="muted">No ambiguities detected.</p>'}</div>
    <div class="card"><div class="row sb"><h2>Q&amp;A log</h2>${can('qa') ? `<button class="btn sm" onclick="editQa()">+ Question</button>` : ''}</div>
      ${p.qa.length ? p.qa.map(q => `<div class="para"><div class="row sb"><span class="chip ${q.answer ? 'ok' : 'warn'}">${q.answer ? 'Answered' : esc(q.status || 'Draft')}</span>${can('qa') ? `<span><button class="btn sm" onclick="editQa('${q.id}')">Edit</button><button class="btn sm danger" onclick="act('qa.delete',{id:'${q.id}'})">×</button></span>` : ''}</div><b>Q:</b> ${esc(q.question)}${q.answer ? `<br><b>A:</b> ${esc(q.answer)}` : ''}${q.affects ? `<div class="small muted">Affects: ${esc(q.affects)}</div>` : ''}</div>`).join('') : '<p class="muted">No questions logged.</p>'}</div>
  </div>`;
};
function amendCard(p, a){
  const kinds = {added: 'ok', changed: 'warn', deleted: 'bad'}, ak = {add: 'ok', update: 'warn', retire: 'bad'};
  return `<div class="card" data-tour="amend" style="border-color:var(--amb)"><div class="row sb"><div><h2>${esc(a.ver)} — ${esc(a.name)}</h2><p class="small muted">Uploaded ${fmtDT(a.uploadedAt)} by ${esc(userName(a.by))} · ${a.mode === 'full' ? 'full conformed copy' : 'change pages'} · ${a.changes.length} paragraph changes</p></div>
    ${can('applyAmend') ? `<div class="row"><button class="btn danger" onclick="if(confirm('Discard this amendment without applying it?'))act('amend.discard',{id:'${a.id}'})">Discard</button><button class="btn pri" onclick="applyAmend('${a.id}')">Apply selected updates</button></div>` : '<span class="muted small">Only a Proposal Manager or Admin can apply amendments.</span>'}</div>
    ${a.factChanges.length ? `<div class="para" style="border-left-color:var(--bad);background:var(--badbg)"><b>Key-date / rule changes</b>${a.factChanges.map(f => `<div>${esc(FACT_LABELS[f.key] || f.key)}: <del>${esc(f.old || '—')}</del> → <ins>${esc(f.new)}</ins></div>`).join('')}</div>` : ''}
    <h3 style="margin-top:12px">Proposed matrix updates (${a.actions.length})</h3>
    ${a.actions.length ? `<div class="row" style="margin-bottom:6px"><label class="small"><input type="checkbox" checked onchange="document.querySelectorAll('.act-${a.id}').forEach(c=>c.checked=this.checked)"> select all</label></div>` : '<p class="muted small">No requirement-level changes.</p>'}
    ${a.actions.map(x => { const r = p.reqs.find(q => q.id === x.reqId); return `<div class="flag ${x.kind === 'retire' ? 'high' : x.kind === 'update' ? 'med' : 'low'}"><input type="checkbox" class="act-${a.id}" value="${x.id}" checked><div style="flex:1"><span class="chip ${ak[x.kind]}">${x.kind === 'add' ? 'New requirement' : x.kind === 'update' ? 'Update' : 'Retire'}</span> <span class="small muted">${esc(a.changes[x.ci].ref)}</span> ${r ? `<b>${reqLabel(p, r.id)}</b> ${r.owner ? `<span class="small muted">owner: ${esc(userName(r.owner))}</span>` : ''} ${['Addressed','Verified','Drafted'].includes(r.status) && x.kind === 'update' ? '<span class="chip bad">will reset to Needs rework</span>' : ''}` : ''}
      <div style="margin-top:4px">${x.kind === 'update' ? wordDiff(x.oldText, x.newText) : x.kind === 'retire' ? `<del>${esc(x.text)}</del>` : `<ins>${esc(x.text)}</ins>`}</div></div></div>`; }).join('')}
    <details style="margin-top:10px"><summary class="small"><b>Full redline (${a.changes.length} paragraphs)</b></summary>${a.changes.map(c => `<div class="para"><span class="chip ${kinds[c.kind]}">${c.kind}</span> <span class="ref">${esc(c.ref)}</span><div style="margin-top:4px">${c.kind === 'changed' ? wordDiff(c.oldText, c.newText) : c.kind === 'added' ? `<ins>${esc(c.newText)}</ins>` : `<del>${esc(c.oldText)}</del>`}</div></div>`).join('')}</details>
  </div>`;
}
function applyAmend(id){ const sel = [...document.querySelectorAll('.act-' + id)].filter(c => c.checked).map(c => c.value); act('amend.apply', {id, selected: sel}, 'Amendment applied — matrix, baseline and key facts updated'); }
function addQa(i){ const x = ambiguities(P())[i]; act('qa.save', {question: x.q, status: 'Draft', affects: x.reqId ? reqLabel(P(), x.reqId) : '', answer: ''}, 'Added to Q&A log'); }
function editQa(id){
  const q = id ? P().qa.find(x => x.id === id) : {question: '', answer: '', status: 'Draft', affects: ''};
  modal(id ? 'Edit question' : 'New question', `<label class="f">Question</label><textarea id="qq">${esc(q.question)}</textarea><label class="f">Status</label><select id="qs">${['Draft','Submitted','Answered'].map(s => `<option ${q.status === s ? 'selected' : ''}>${s}</option>`).join('')}</select><label class="f">Government answer</label><textarea id="qa">${esc(q.answer)}</textarea><label class="f">Affects requirements (R-IDs)</label><input id="qf" value="${esc(q.affects)}">`,
    () => act('qa.save', {id, question: $('#qq').value, status: $('#qs').value, answer: $('#qa').value, affects: $('#qf').value}, 'Saved'));
}

/* ---------- Outline ---------- */
V.outline = p => {
  if(!p.baseline.length) return `<h1>Outline</h1>` + emptyState('Load a solicitation, then generate the annotated outline.');
  const orph = orphans(p); const users = D().users;
  const mParaOpts = [...new Set(p.reqs.filter(r => r.active && r.section === 'M').map(r => r.paraRef))];
  return `<div class="row sb"><div><h1>Annotated Outline</h1><p class="sub">Built from Section L volume structure with Section M subfactors layered in and PWS tasks under the technical approach. Page budgets come from Section L limits.</p></div>
    ${can('editOutline') ? `<div class="row"><button class="btn" onclick="act('outline.add',{parent:'',title:'New volume'})">+ Volume</button><button class="btn pri" onclick="${p.outline.length ? "if(confirm('Regenerate the outline? Drafts linked to removed sections will be orphaned.'))" : ''}act('outline.generate',{},'Outline generated')">${p.outline.length ? 'Regenerate' : 'Generate outline'}</button></div>` : ''}</div>
  ${p.outline.length && orph.length ? `<div class="callout bad"><b>${orph.length} Section M item${orph.length > 1 ? 's have' : ' has'} no home.</b> Evaluators score against Section M — add a section for each before writing starts.${orph.map(r => `<div class="small" style="margin-top:4px">${esc(r.paraRef)}: ${esc(short(r.text, 140))}</div>`).join('')}</div>` : ''}
  ${p.outline.length ? `<div class="card tree" style="padding:0">${p.outline.map(n => {
    const rs = p.reqs.filter(r => r.active && r.location === n.num); const words = (p.drafts[n.id] || '').trim() ? p.drafts[n.id].trim().split(/\s+/).length : 0; const est = words / (+p.settings.wpp || 500);
    return `<div class="n l${n.level}"><span class="mono" style="min-width:52px">${esc(n.num)}</span>
      ${can('editOutline') ? `<input value="${esc(n.title)}" style="flex:1;min-width:140px" onchange="act('outline.update',{id:'${n.id}',fields:{title:this.value}})">` : `<span style="flex:1">${esc(n.title)}</span>`}
      ${n.mParaRef ? `<span class="chip M" title="Section M home">${esc(n.mParaRef)}</span>` : ''}${n.isTask ? `<span class="chip C">${esc(n.taskRef)}</span>` : ''}
      <span class="chip" title="Requirements located here">${rs.length} req</span>
      <span class="small ${n.pages && est > n.pages ? 'bad-t' : 'muted'}" title="Estimated pages / budget">${est ? est.toFixed(1) : '0'}/</span><input type="number" step="0.5" min="0" value="${n.pages ?? ''}" style="width:62px" title="Page budget" ${can('editOutline') ? '' : 'disabled'} onchange="act('outline.update',{id:'${n.id}',fields:{pages:this.value===''?null:+this.value}})"><span class="small muted">pp</span>
      <select style="width:130px" ${can('editOutline') ? '' : 'disabled'} onchange="act('outline.update',{id:'${n.id}',fields:{owner:this.value}})"><option value="">owner…</option>${users.map(u => `<option value="${u.id}" ${n.owner === u.id ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select>
      ${can('editOutline') ? `<select style="width:90px" title="Section M home" onchange="act('outline.home',{id:'${n.id}',mParaRef:this.value})"><option value="">M home…</option>${mParaOpts.map(m => `<option ${n.mParaRef === m ? 'selected' : ''}>${esc(m)}</option>`).join('')}</select><button class="btn sm" onclick="addChild('${n.id}')">+</button><button class="btn sm danger" onclick="if(confirm('Delete ${esc(n.num)} and its children?'))act('outline.delete',{id:'${n.id}'})">×</button>` : ''}
      <a class="btn sm" href="#/drafts?n=${n.id}">Write</a></div>`;
  }).join('')}</div>` : '<div class="card muted">No outline yet.</div>'}`;
};
function addChild(parent){ modal('Add section', `<label class="f">Title</label><input id="ct">`, () => act('outline.add', {parent, title: $('#ct').value || 'New section'})); }

/* ---------- Drafts & gap check ---------- */
V.drafts = p => {
  if(!p.outline.length) return `<h1>Drafts &amp; Gap Check</h1><div class="card">Generate the outline first. <a href="#/outline">Outline →</a></div>`;
  const sel = qp('n') || (p.outline.find(n => n.level > 0) || p.outline[0]).id;
  const n = p.outline.find(x => x.id === sel) || p.outline[0];
  const all = gaps(p); const mine = all.filter(g => g.node === n.id);
  const rs = p.reqs.filter(r => r.active && r.location === n.num);
  const text = p.drafts[n.id] || ''; const words = text.trim() ? text.trim().split(/\s+/).length : 0;
  const counts = {}; all.forEach(g => counts[g.node] = (counts[g.node] || 0) + 1);
  const themes = p.themes.filter(t => t.node === n.id);
  return `<h1>Drafts &amp; Gap Check</h1><p class="sub">Nine gap detectors for common technical-volume failures run on every save, not just at Red Team.</p>
 <select class="narrow-only" aria-label="Section" onchange="location.hash='#/drafts?n='+this.value">${p.outline.map(o => `<option value="${o.id}" ${o.id === n.id ? 'selected' : ''}>${'\u00a0'.repeat(o.level * 3)}${esc(o.num + ' ' + short(o.title, 50))}${counts[o.id] ? ' (' + counts[o.id] + ' flags)' : ''}</option>`).join('')}</select>
  <div class="split"><div class="card list" style="padding:8px;max-height:75vh;overflow:auto">${p.outline.map(o => `<a href="#/drafts?n=${o.id}" class="${o.id === n.id ? 'on' : ''}" style="padding-left:${10 + o.level * 14}px"><span>${esc(o.num)} ${esc(short(o.title, 34))}</span>${counts[o.id] ? `<span class="cnt bad">${counts[o.id]}</span>` : (p.drafts[o.id] || '').trim() ? '<span class="ok-t">●</span>' : ''}</a>`).join('')}</div>
  <div>
    <div class="card"><div class="row sb"><h2>${esc(n.num)} ${esc(n.title)}</h2><span class="small muted">${words} words · ~${(words / (+p.settings.wpp || 500)).toFixed(1)} of ${n.pages ?? '—'} pages · owner: ${esc(userName(n.owner) || '—')}</span></div>
      ${rs.length ? `<details><summary class="small"><b>${rs.length} requirements to address here</b></summary>${rs.map(r => `<div class="small" style="padding:3px 0"><span class="chip ${r.section}">${reqLabel(p, r.id)}</span>${esc(r.text)} <span class="chip ${['Addressed','Verified'].includes(r.status) ? 'ok' : ''}">${esc(r.status)}</span></div>`).join('')}</details>` : '<p class="small muted">No requirements are located at this section yet (set locations in the matrix).</p>'}
      ${themes.length ? `<p class="small">Win themes for this section: ${themes.map(t => `<span class="chip ok">${esc(t.title)}</span>`).join('')}</p>` : ''}
      <textarea id="draft" style="min-height:300px;margin-top:8px" ${can('write') ? '' : 'disabled'} placeholder="Write or paste this section…">${esc(text)}</textarea>
      <div class="row" style="margin-top:8px">${can('write') ? `<button class="btn pri" onclick="act('drafts.save',{id:'${n.id}',text:$('#draft').value},'Saved — gap check re-run')">Save &amp; check</button><button class="btn" onclick="scaffold('${n.id}')">Insert structure scaffold</button>` : '<span class="muted small">Read-only for your role.</span>'}</div></div>
    <div class="card" data-tour="gaps"><h2>Gap flags for this section (${mine.length})</h2>${mine.map(gapHtml).join('') || '<p class="ok-t">No flags for this section.</p>'}</div>
    <div class="card"><h2>All proposal gap flags (${all.length})</h2>${Object.keys(GAPS).map(k => { const g = all.filter(x => x.code === k); return `<div class="row sb small" style="padding:4px 0;border-bottom:1px solid var(--line)"><span><b>${k}</b> ${GAPS[k]}</span><span class="chip ${g.length ? 'bad' : 'ok'}">${g.length}</span></div>`; }).join('')}
      <details style="margin-top:8px"><summary class="small">Show all</summary>${all.map(g => gapHtml(g, true)).join('')}</details></div>
  </div></div>`;
};
function gapHtml(g, withNode){ const n = P().outline.find(x => x.id === g.node); return `<div class="flag ${g.sev}"><div class="code">${g.code}</div><div><div class="small muted">${GAPS[g.code]}${withNode && n ? ` · <a href="#/drafts?n=${n.id}">${esc(n.num)}</a>` : ''}</div>${esc(g.msg)}${g.quote ? `<div class="small muted" style="margin-top:3px">“${esc(short(g.quote, 160))}”</div>` : ''}</div></div>`; }
function scaffold(id){
  const p = P(), n = p.outline.find(x => x.id === id); const rs = p.reqs.filter(r => r.active && r.location === n.num);
  const ta = $('#draft'); const head = `${n.title}\n\n[Understanding of the need] What problem does the Government need solved, in its terms?\n\n[Approach — methods, tools, decision points] Our team will…\n\n[Who performs the work] Named roles and labor categories (must match the staffing plan and price volume).\n\n[Proof points] Metric, named method, or past-performance reference for each claim.\n\n[Benefit to the Government] Tie to the Section M criterion and the risk it reduces.\n\nRequirements addressed: ${rs.map(r => reqLabel(p, r.id)).join(', ') || '—'}\n`;
  ta.value = ta.value.trim() ? ta.value + '\n\n' + head : head; ta.focus();
}

/* ---------- Win themes ---------- */
V.themes = p => `<div class="row sb"><div><h1>Win Themes</h1><p class="sub">Tie each discriminator to a task area, the risk it reduces, its proof, and the section where evaluators will score it. Floating themes are flagged (G7).</p></div>${can('themes') ? `<button class="btn pri" onclick="editTheme()">+ Theme</button>` : ''}</div>
  <div class="card">${p.themes.length ? `<div class="tw"><table class="mid"><tr><th>Theme / discriminator</th><th>Customer hot button / risk addressed</th><th>Proof point</th><th>Placed in</th><th>Status</th><th></th></tr>${p.themes.map(t => { const n = p.outline.find(x => x.id === t.node); const fl = gaps(p).find(g => g.code === 'G7' && g.msg.includes(t.title)); return `<tr><td><b>${esc(t.title)}</b></td><td>${esc(t.risk)}</td><td>${esc(t.proof)}${/\d/.test(t.proof || '') ? '' : ' <span class="chip warn">no metric</span>'}</td><td>${n ? esc(n.num + ' ' + n.title) : '<span class="bad-t">not placed</span>'}</td><td>${fl ? '<span class="chip bad">floating</span>' : '<span class="chip ok">anchored</span>'}</td><td>${can('themes') ? `<button class="btn sm" onclick="editTheme('${t.id}')">Edit</button><button class="btn sm danger" onclick="act('themes.delete',{id:'${t.id}'})">×</button>` : ''}</td></tr>`; }).join('')}</table></div>` : '<p class="muted">No win themes yet.</p>'}</div>`;
function editTheme(id){
  const p = P(), t = id ? p.themes.find(x => x.id === id) : {title: '', risk: '', proof: '', node: ''};
  modal(id ? 'Edit win theme' : 'New win theme', `<label class="f">Theme / discriminator</label><input id="tt" value="${esc(t.title)}"><label class="f">Hot button or risk it addresses</label><input id="tr" value="${esc(t.risk)}"><label class="f">Proof point (metric, method, past performance)</label><input id="tp" value="${esc(t.proof)}"><label class="f">Place in outline section</label><select id="tn"><option value="">— not placed —</option>${p.outline.map(n => `<option value="${n.id}" ${t.node === n.id ? 'selected' : ''}>${esc(n.num + ' ' + n.title)}</option>`).join('')}</select>`,
    () => act('themes.save', {id, title: $('#tt').value, risk: $('#tr').value, proof: $('#tp').value, node: $('#tn').value}, 'Theme saved'));
}

/* ---------- Pricing ---------- */
V.pricing = p => {
  const r = p.rates, calc = priceCalc(p), ed = can('price') ? '' : 'disabled', tk = tasks(p), real = realism(p);
  return `<h1>Pricing</h1><p class="sub">Labor categories and hours stay attached to each task as the technical volume is written, so the basis of estimate matches the approach. ${esc(p.facts.contractType || '')}</p>
  <div class="grid g2">
    <div class="card"><h2>Indirect rates &amp; escalation</h2><div class="row">${[['fringe','Fringe %'],['oh','Overhead %'],['ga','G&A %'],['fee','Fee/profit %'],['esc','Escalation %/yr'],['optYears','Option years']].map(([k, l]) => `<label class="small">${l}<br><input type="number" step="0.1" value="${r[k]}" ${ed} style="width:90px" onchange="act('pricing.rates',{rates:{${k}:+this.value}})"></label>`).join('')}</div>
      <p class="small muted">Wrap rate = (1+fringe)(1+OH)(1+G&amp;A)(1+fee) = <b>${loadedRate(1, r).toFixed(3)}×</b></p></div>
    <div class="card"><h2>Total evaluated price</h2><div class="tile" style="border:0;padding:0"><div class="v">${money(calc.total)}</div><div class="l">${calc.yrs} periods (base + ${calc.yrs - 1} options)</div></div>
      <div class="tw" style="margin-top:8px;border:0"><table><tr>${calc.byYear.map((_, i) => `<th>${i ? 'OY' + i : 'Base'}</th>`).join('')}</tr><tr>${calc.byYear.map(v => `<td style="white-space:nowrap">${money(v)}</td>`).join('')}</tr></table></div></div>
  </div>
  <div class="card"><div class="row sb"><h2>Labor categories</h2>${can('price') ? `<button class="btn sm" onclick="act('pricing.lcat',{name:'New LCAT',level:'Mid',rate:60})">+ LCAT</button>` : ''}</div>
    <div class="tw"><table class="mid"><tr><th>Labor category</th><th>Level</th><th>Direct $/hr</th><th>Loaded $/hr</th><th>Hours priced</th><th></th></tr>${p.lcats.map(l => `<tr><td><input value="${esc(l.name)}" ${ed} onchange="act('pricing.lcat',{id:'${l.id}',name:this.value})"></td><td><select ${ed} onchange="act('pricing.lcat',{id:'${l.id}',level:this.value})">${['Junior','Mid','Senior','Principal'].map(x => `<option ${l.level === x ? 'selected' : ''}>${x}</option>`).join('')}</select></td><td><input type="number" step="0.01" value="${l.rate}" ${ed} onchange="act('pricing.lcat',{id:'${l.id}',rate:+this.value})"></td><td>${money(loadedRate(l.rate, r))}</td><td>${p.staffing.filter(s => s.lcat === l.id).reduce((a, b) => a + (+b.hours || 0), 0).toLocaleString()}</td><td>${can('price') ? `<button class="btn sm danger" onclick="act('pricing.lcatDelete',{id:'${l.id}'})">×</button>` : ''}</td></tr>`).join('')}</table></div></div>
  <div class="card"><div class="row sb"><h2>Staffing grid by task (hours per year)</h2>${can('price') && tk.length ? `<button class="btn sm" onclick="act('pricing.staff',{task:'${tk[0].id}',lcat:'${(p.lcats[0] || {}).id}',hours:960})">+ Row</button>` : ''}</div>
    ${tk.length ? `<div class="tw"><table class="mid"><tr><th>Task (outline)</th><th>Labor category</th><th>Hours / yr</th><th>Loaded rate</th><th>Total (all years)</th><th></th></tr>${calc.rows.map(s => `<tr><td><select ${ed} onchange="act('pricing.staff',{id:'${s.id}',task:this.value})">${tk.map(n => `<option value="${n.id}" ${s.task === n.id ? 'selected' : ''}>${esc(n.num + ' ' + short(n.title, 40))}</option>`).join('')}</select></td><td><select ${ed} onchange="act('pricing.staff',{id:'${s.id}',lcat:this.value})">${p.lcats.map(l => `<option value="${l.id}" ${s.lcat === l.id ? 'selected' : ''}>${esc(l.name)}</option>`).join('')}</select></td><td><input type="number" value="${s.hours}" ${ed} onchange="act('pricing.staff',{id:'${s.id}',hours:+this.value})"></td><td>${money(s.ld)}</td><td>${money(s.tot)}</td><td>${can('price') ? `<button class="btn sm danger" onclick="act('pricing.staffDelete',{id:'${s.id}'})">×</button>` : ''}</td></tr>`).join('')}</table></div>` : '<p class="muted">Generate the outline to price by task.</p>'}</div>
  <div class="card" data-tour="realism"><h2>Cost / technical realism check</h2><p class="small muted">Compares the seniority the draft claims with the labor mix priced for the same task (feeds gap detector G6).</p>
    <div class="tw"><table class="mid"><tr><th>Task</th><th>Hours/yr</th><th>Senior+Principal share</th><th>Seniority claims in draft</th><th>Result</th></tr>${real.map(x => `<tr><td>${esc(x.n.num + ' ' + short(x.n.title, 50))}</td><td>${x.hrs.toLocaleString()}</td><td>${Math.round(x.share * 100)}%</td><td>${x.claims}</td><td>${x.flag ? `<span class="${x.hrs ? 'bad-t' : 'warn-t'} small">${esc(x.flag)}</span>` : '<span class="chip ok">consistent</span>'}</td></tr>`).join('')}</table></div></div>`;
};

/* ---------- Reviews ---------- */
V.reviews = p => {
  const colors = ['Pink','Red','Gold']; const purpose = {Pink: 'Structure, outline and Section M subfactor homes', Red: 'Evaluator-style scoring against Section M', Gold: 'Final executive approval and compliance sign-off'};
  return `<h1>Color Reviews</h1><p class="sub">Reviewers score like evaluators: strengths, weaknesses, deficiencies and risks, anchored to an outline section. The section owner is notified.</p>
  <div class="grid g3">${colors.map(c => { const rs = p.reviews.filter(x => x.color === c); const cnt = f => rs.filter(x => x.finding === f).length; return `<div class="card"><h2>${c} Team</h2><p class="small muted">${purpose[c]}</p><div>${FINDINGS.map(f => cnt(f) ? `<span class="chip ${/Strength/.test(f) ? 'ok' : f === 'Risk' ? 'warn' : 'bad'}">${f}: ${cnt(f)}</span>` : '').join('') || '<span class="muted small">No findings yet</span>'}</div></div>`; }).join('')}</div>
  ${can('review') && p.outline.length ? `<div class="card"><h2>Add finding</h2><div class="row"><select id="rc">${colors.map(c => `<option>${c}</option>`).join('')}</select><select id="rn">${p.outline.map(n => `<option value="${n.id}">${esc(n.num + ' ' + short(n.title, 40))}</option>`).join('')}</select><select id="rf">${FINDINGS.map(f => `<option>${f}</option>`).join('')}</select></div>
    <textarea id="rt" style="min-height:70px;margin-top:8px" placeholder="What the evaluator would write, and the fix…"></textarea><button class="btn pri" style="margin-top:6px" onclick="if($('#rt').value.trim())act('reviews.save',{color:$('#rc').value,node:$('#rn').value,finding:$('#rf').value,comment:$('#rt').value},'Finding added')">Add finding</button></div>` : ''}
  <div class="card"><h2>Findings (${p.reviews.length})</h2>${p.reviews.map(rv => { const n = p.outline.find(x => x.id === rv.node); return `<div class="para"><div class="row sb"><span><span class="chip">${esc(rv.color)}</span><span class="chip ${/Strength/.test(rv.finding) ? 'ok' : rv.finding === 'Risk' ? 'warn' : 'bad'}">${esc(rv.finding)}</span> ${n ? `<a href="#/drafts?n=${n.id}">${esc(n.num + ' ' + n.title)}</a>` : ''}</span><span class="small muted">${esc(userName(rv.by))} · ${fmtDT(rv.ts)} ${can('review') ? `<button class="btn sm danger" onclick="act('reviews.delete',{id:'${rv.id}'})">×</button>` : ''}</span></div>${esc(rv.comment)}</div>`; }).join('') || '<p class="muted">No findings.</p>'}</div>`;
};

/* ---------- Schedule ---------- */
V.schedule = p => {
  const ms = milestones(p);
  return `<h1>Proposal Schedule</h1><p class="sub">Back-planned from the due date${p.facts.dueDate ? ` (${esc(p.facts.dueDate)} ${esc(p.facts.dueTime || '')})` : ''}. Questions deadline: ${esc(p.facts.qaDue || '—')}.</p>
  <div class="card">${ms.length ? ms.map(m => { const d = daysTo(m.date); return `<div class="ms ${d < 0 ? 'past' : ''}"><div class="d">${fmtD(m.date)}</div><div style="flex:1">${esc(m.name)}</div><span class="chip ${d < 0 ? '' : d < 3 ? 'bad' : d < 7 ? 'warn' : ''}">${d < 0 ? 'done' : d === 0 ? 'today' : d + ' days'}</span></div>`; }).join('') : `<p class="muted">No due date found. ${can('ingest') ? '<button class="btn sm" onclick="editFacts()">Set key facts</button>' : ''}</p>`}</div>`;
};

/* ---------- Notifications ---------- */
V.notifications = p => `<h1>Notifications</h1><p class="sub">Email queue. In the PHP build these are sent with mail()/SMTP; here they're simulated.</p>
  <div class="card">${p.mail.length ? `<div class="tw"><table class="mid"><tr><th>When</th><th>To</th><th>Subject</th><th>Body</th><th>Status</th></tr>${p.mail.map(m => `<tr><td class="small">${fmtDT(m.ts)}</td><td>${esc(userName(m.to))}<div class="small muted">${esc(m.toEmail)}</div></td><td>${esc(m.subject)}</td><td class="small">${esc(short(m.body, 160))}</td><td>${m.status === 'Queued' ? `<button class="btn sm" onclick="act('mail.markSent',{id:'${m.id}'})">Mark sent</button>` : `<span class="chip ok">${esc(m.status)}</span>`}</td></tr>`).join('')}</table></div>` : '<p class="muted">No notifications yet. Assigning owners, applying amendments and adding review findings create them.</p>'}</div>`;

/* ---------- Users ---------- */
V.users = p => `<div class="row sb"><div><h1>Users &amp; Roles</h1><p class="sub">Role-based access, matching the Muster pattern. Demo mode has no passwords.</p></div>${can('manageUsers') ? `<button class="btn pri" onclick="editUser()">+ User</button>` : ''}</div>
  <div class="card"><div class="tw" style="border:0"><table class="mid"><tr><th>Name</th><th>Email</th><th>Role</th><th>Owns rows</th><th></th></tr>${D().users.map(u => `<tr><td><b>${esc(u.name)}</b>${u.id === me().id ? ' <span class="chip">you</span>' : ''}</td><td>${esc(u.email)}</td><td>${can('manageUsers') ? `<select onchange="act('users.save',{id:'${u.id}',role:this.value})">${ROLES.map(r => `<option ${u.role === r ? 'selected' : ''}>${r}</option>`).join('')}</select>` : esc(u.role)}</td><td>${p.reqs.filter(r => r.active && r.owner === u.id).length}</td><td>${can('manageUsers') ? `<button class="btn sm" onclick="editUser('${u.id}')">Edit</button><button class="btn sm danger" onclick="if(confirm('Delete user?'))act('users.delete',{id:'${u.id}'})">×</button>` : ''}</td></tr>`).join('')}</table></div></div>
  <div class="card" data-tour="perms"><h2>Permission matrix</h2><div class="tw"><table class="mid"><tr><th>Permission</th>${ROLES.map(r => `<th>${r}</th>`).join('')}</tr>${Object.entries(PERMS).map(([k, rs]) => `<tr><td class="mono">${k}</td>${ROLES.map(r => `<td>${rs.includes(r) ? '<span class="ok-t">✓</span>' : ''}</td>`).join('')}</tr>`).join('')}</table></div>
  <p class="small muted">Writers and other non-viewers can also update status, location and evidence on matrix rows they own.</p></div>`;
function editUser(id){ const u = id ? D().users.find(x => x.id === id) : {name: '', email: '', role: 'Writer'}; modal(id ? 'Edit user' : 'New user', `<label class="f">Name</label><input id="un" value="${esc(u.name)}"><label class="f">Email</label><input id="ue" value="${esc(u.email)}"><label class="f">Role</label><select id="ur">${ROLES.map(r => `<option ${u.role === r ? 'selected' : ''}>${r}</option>`).join('')}</select>${window.SERVER_MODE ? `<label class="f">${id ? 'New password (leave blank to keep)' : 'Password'}</label><input id="upw" type="password" autocomplete="new-password">` : ''}`, () => { if(!$('#un').value.trim()){ toast('Name is required', 'bad'); return false; } const pl = {id, name: $('#un').value.trim(), email: $('#ue').value.trim(), role: $('#ur').value}; if($('#upw') && $('#upw').value) pl.password = $('#upw').value; return act('users.save', pl, 'User saved'); }); }

/* ---------- Data & migration ---------- */
const SCHEMA = `-- SQLite schema for the PHP build (one row per object; JSON columns where noted)
CREATE TABLE users       (id TEXT PRIMARY KEY, name TEXT, email TEXT UNIQUE, role TEXT, password_hash TEXT);
CREATE TABLE projects    (id TEXT PRIMARY KEY, name TEXT, created TEXT, req_seq INTEGER, facts_json TEXT, rates_json TEXT, settings_json TEXT);
CREATE TABLE documents   (id TEXT PRIMARY KEY, project_id TEXT, name TEXT, kind TEXT, ver TEXT, file_path TEXT, chars INTEGER, uploaded_at TEXT, uploaded_by TEXT);
CREATE TABLE paragraphs  (id TEXT PRIMARY KEY, project_id TEXT, ref TEXT, section TEXT, text TEXT, heading INTEGER, sort INTEGER);
CREATE TABLE requirements(id TEXT PRIMARY KEY, project_id TEXT, num INTEGER, para_ref TEXT, section TEXT, type TEXT, text TEXT, disq INTEGER,
                          l_ref TEXT, m_ref TEXT, pws_ref TEXT, owner TEXT, status TEXT, location TEXT, evidence TEXT, notes TEXT, ver TEXT, active INTEGER);
CREATE TABLE req_history (id INTEGER PRIMARY KEY AUTOINCREMENT, req_id TEXT, ver TEXT, ts TEXT, change TEXT, old_text TEXT, new_text TEXT);
CREATE TABLE outline     (id TEXT PRIMARY KEY, project_id TEXT, num TEXT, title TEXT, level INTEGER, volume TEXT, parent TEXT, pages REAL, owner TEXT, m_para_ref TEXT, is_task INTEGER, task_ref TEXT, sort INTEGER);
CREATE TABLE drafts      (outline_id TEXT PRIMARY KEY, project_id TEXT, text TEXT, updated_at TEXT, updated_by TEXT);
CREATE TABLE amendments  (id TEXT PRIMARY KEY, project_id TEXT, ver TEXT, name TEXT, mode TEXT, status TEXT, ack INTEGER, uploaded_at TEXT, uploaded_by TEXT, applied_at TEXT, applied_by TEXT,
                          changes_json TEXT, actions_json TEXT, fact_changes_json TEXT);
CREATE TABLE qa          (id TEXT PRIMARY KEY, project_id TEXT, question TEXT, answer TEXT, status TEXT, affects TEXT, ts TEXT, by_user TEXT);
CREATE TABLE themes      (id TEXT PRIMARY KEY, project_id TEXT, title TEXT, risk TEXT, proof TEXT, node TEXT);
CREATE TABLE lcats       (id TEXT PRIMARY KEY, project_id TEXT, name TEXT, level TEXT, rate REAL);
CREATE TABLE staffing    (id TEXT PRIMARY KEY, project_id TEXT, task TEXT, lcat TEXT, hours REAL);
CREATE TABLE reviews     (id TEXT PRIMARY KEY, project_id TEXT, color TEXT, node TEXT, finding TEXT, comment TEXT, ts TEXT, by_user TEXT);
CREATE TABLE activity_log(id TEXT PRIMARY KEY, project_id TEXT, ts TEXT, user_id TEXT, action TEXT, detail TEXT);
CREATE TABLE mail_queue  (id TEXT PRIMARY KEY, project_id TEXT, ts TEXT, to_user TEXT, to_email TEXT, subject TEXT, body TEXT, status TEXT);`;
V.data = p => `<h1>Data &amp; Migration</h1><p class="sub">Everything needed to move this POC into the Muster-style PHP/SQLite app.</p>
  <div class="grid g2">
    <div class="card"><h2>Backup &amp; restore</h2><div class="row"><button class="btn pri" onclick="download('workbench_all.json',JSON.stringify(D(),null,1),'application/json')">Export everything (JSON)</button><button class="btn" onclick="download((P().facts.solNo||'proposal')+'.json',JSON.stringify(P(),null,1),'application/json')">Export this proposal</button></div>
      ${can('manageUsers') ? `<div class="row" style="margin-top:10px"><label class="btn">Import JSON<input type="file" accept=".json" hidden onchange="importJson(this.files[0])"></label><button class="btn danger" onclick="if(confirm('Erase all data in this browser and reset the demo?'))act('data.reset',{},'Reset')">Reset all data</button></div>` : ''}
      <p class="small muted">The export JSON is the seed file for the SQLite import script.</p>
      <label class="f">Words per page (page estimates)</label><input type="number" value="${p.settings.wpp}" onchange="act('settings.update',{wpp:+this.value})" style="width:120px"></div>
    <div class="card"><h2>API endpoints (api.php?action=…)</h2><div style="columns:2;font-size:12px" class="mono">${Object.keys(Handlers).map(k => `<div>${k}</div>`).join('')}</div></div>
  </div>
  <div class="card"><h2>SQLite schema</h2><pre class="code">${esc(SCHEMA)}</pre></div>
  <div class="card"><h2>Conversion checklist</h2><ol class="small">
    <li>Create <span class="mono">data/</span> and <span class="mono">logs/</span>; run the schema above in <span class="mono">data/workbench.sqlite</span>.</li>
    <li>Port each <span class="mono">Handlers[action]</span> to a PHP case; keep <span class="mono">PERMS</span> as the server-side role check.</li>
    <li>Swap <span class="mono">API.call</span> for <span class="mono">fetch('api.php?action=…')</span> — the UI already awaits every call.</li>
    <li>Store uploaded files under <span class="mono">data/uploads/&lt;project&gt;/</span>; parse server-side (pdftotext / PhpWord) or keep browser parsing and post the text.</li>
    <li>Send <span class="mono">mail_queue</span> rows with mail() or SMTP on a cron or after each request.</li>
    <li>Optional: add an LLM call for extraction, linking and cited drafting behind the same endpoints, with every output tied to a paragraph ref.</li>
  </ol></div>`;
function importJson(file){ if(!file) return; file.text().then(json => act('data.import', {json}, 'Imported')); }

/* ---------- Help ---------- */
const GLOSSARY = [
  ['Solicitation / RFP', 'The Government\'s request for proposals. Usually organized in the Uniform Contract Format, Sections A–M, plus attachments.'],
  ['Section C / PWS / SOW', 'The work to be performed: the Performance Work Statement or Statement of Work. Your technical volume must show how you will do each task.'],
  ['Section L', 'Instructions to offerors: volumes, page limits, font, margins, what to submit and when.'],
  ['Section M', 'Evaluation factors: what evaluators will score. A Section M subfactor with no response is a scored gap.'],
  ['Section K', 'Representations and certifications. Missing ones can make a proposal unacceptable.'],
  ['Shredding', 'Breaking the solicitation into individual requirements, usually every "shall", "must" and "will" statement.'],
  ['Compliance matrix', 'A table mapping every requirement to where your proposal answers it. Used as a checklist and often submitted with the proposal.'],
  ['Three-way trace', 'Linking each Section L instruction to its Section M criterion and to the proposal location that answers both.'],
  ['Amendment (SF-30)', 'A formal change to the solicitation. Every amendment must be reviewed and acknowledged in your submission.'],
  ['Disqualifier', 'A requirement whose failure can get the proposal rejected before technical evaluation: page limits, format rules, certifications.'],
  ['Win theme / discriminator', 'A reason the Government should pick you, tied to a customer need and backed by proof.'],
  ['Proof point', 'Specific, verifiable evidence for a claim: a metric, named method or past-performance result.'],
  ['Pink / Red / Gold Team', 'Color reviews. Pink checks structure and coverage; Red scores the draft like an evaluator; Gold is final approval.'],
  ['Strength / Weakness / Deficiency', 'Evaluator findings. A deficiency is a material failure to meet a requirement.'],
  ['LCAT', 'Labor category, such as Systems Engineer or Program Manager, with its own rate.'],
  ['Wrap rate', 'Multiplier from direct labor rate to fully loaded rate: fringe, overhead, G&A and fee combined.'],
  ['Basis of estimate (BOE)', 'Rationale for the hours and labor mix priced for each task.'],
  ['Cost realism', 'Whether the price is consistent with the technical approach, for example enough senior hours for a senior-heavy approach.']
];
const PAGE_GUIDE = [
  ['dashboard','Dashboard','Days to due, coverage, unassigned rows, Section M orphans, gap flags and items needing rework, plus key facts, the disqualifier checklist, upcoming milestones, coverage by volume and recent activity.'],
  ['documents','Documents','Upload the base RFP first, then attachments (such as a separate PWS), then amendments in order. Choose "Full conformed RFP" for amendments that reissue the whole document, so deletions are detected.'],
  ['shred','Shred Review','Check what was extracted. Retire false positives, restore them if needed, or add a paragraph the extractor missed.'],
  ['matrix','Compliance Matrix','Assign owners, set locations and statuses, and record evidence. Filter by section, type, status or owner. Export the internal version for the team and the submission version for the Government.'],
  ['amendments','Amendments & Q&A','Review the redline and proposed updates for each amendment, then apply the ones you accept. Track acknowledgments, turn suggested questions into your Q&A log, and record Government answers.'],
  ['outline','Outline','Generate the outline from Sections L and M, then adjust titles, page budgets, owners and Section M homes. Red banner = a Section M item with no home.'],
  ['drafts','Drafts & Gap Check','Write each section and save. Gap detectors run on every save. "Insert structure scaffold" gives the Understanding → Approach → Who → Proof pattern.'],
  ['themes','Win Themes','Record each discriminator with the risk it addresses and its proof, and place it in an outline section. Unplaced or missing themes are flagged.'],
  ['pricing','Pricing','Set indirect rates and option years, edit LCATs, and staff each task. The realism check compares the seniority claimed in drafts with the labor priced.'],
  ['reviews','Color Reviews','Add Pink, Red or Gold findings against outline sections. The section owner is notified.'],
  ['schedule','Schedule','Milestones back-planned from the due date. Edit key facts on the Dashboard if the date is wrong.'],
  ['exports','Exports','Preview any report as a PDF with View, or download it as PDF, Word or Excel: status report, compliance matrix (submission or internal), proposal draft, gap report, amendments, review findings, pricing, Q&A log, or the full package.'],
  ['notifications','Notifications','Emails created by assignments, amendments and review findings. The PHP build can send them.'],
  ['users','Users & Roles','Add people and set roles. The permission matrix shows what each role can do.'],
  ['data','Data & Migration','Export or import JSON backups, set words per page, and see the database schema and API actions.']
];
V.help = p => {
  const gapFix = {G1:'For each task: understanding, methods/tools/decision points, who performs the work.', G2:'Add an outline section for the Section M item, or set its "M home" on the Outline page.', G3:'Attach a metric, named method or past-performance result to the claim.', G4:'Add hours for that labor category in Pricing, or remove it from the approach.', G5:'Cut words or rebalance page budgets. Check whether exhibits count toward the limit.', G6:'Raise senior hours for the task or tone down seniority claims; keep the BOE consistent.', G7:'Place the theme in an evaluated section and use its words in that section\'s draft.', G8:'Rewrite in active voice: "Our team will…".', G10:'Draft the section, or set the requirement back to Drafted / Not started.'};
  return `${pageHead('Help', 'How to use Proposal Workbench, page by page, plus a glossary of proposal terms.')}
  <div class="help">
    <div class="help-hero"><div class="tourcard"><h2>New here? Take the tour.</h2><p>${TOUR_STEPS.length} short steps from loading an RFP to a reviewed, compliant proposal. It can load sample data for you.</p><button class="btn pri big" onclick="Tour.start()">Start the guided tour</button></div>
      <div class="card" style="margin:0"><h2>Appearance</h2>${Appearance.controls()}</div></div>
    <div class="card"><input id="hq" placeholder="Search help…" style="width:100%" oninput="helpFilter(this.value)"></div>
    <div class="card" data-hs><h2>Getting started in six steps</h2><ol class="steps">
      <li><span><b>Load a solicitation.</b> Documents → upload the RFP, or click <i>Load sample RFP + demo data</i> to explore.</span></li>
      <li><span><b>Check the shred.</b> Shred Review → retire anything that isn't a real requirement.</span></li>
      <li><span><b>Generate the outline.</b> Outline → Generate. Fix any Section M orphans before writing.</span></li>
      <li><span><b>Assign owners.</b> Compliance Matrix → set an owner, location and status for each row.</span></li>
      <li><span><b>Write and check.</b> Drafts &amp; Gap Check → write each section and fix the flags.</span></li>
      <li><span><b>Absorb amendments and submit.</b> Upload each amendment, apply the updates, acknowledge it, then export the submission matrix.</span></li>
    </ol></div>
    <div data-hs><h2>Training samples</h2><p class="small muted">Load a sample, then work through its exercises. Each one practices a real proposal skill.</p>${sampleCards(true)}</div>
    <div class="card" data-hs><h2>Page guide</h2>${PAGE_GUIDE.map(([r, t, d]) => `<details data-hs><summary>${esc(t)}</summary><div><p>${esc(d)}</p><a class="btn sm" href="#/${r}">Open ${esc(t)}</a></div></details>`).join('')}</div>
    <div class="card" data-hs><h2>Gap detectors</h2><table><tr><th>Code</th><th>What it flags</th><th>How to fix it</th></tr>${Object.entries(GAPS).map(([k, v]) => `<tr data-hs><td><b>${k}</b></td><td>${esc(v)}</td><td>${esc(gapFix[k] || '')}</td></tr>`).join('')}</table></div>
    <div class="card" data-hs><h2>Glossary</h2><dl>${GLOSSARY.map(([t, d]) => `<dt data-hs>${esc(t)}</dt><dd data-hs>${esc(d)}</dd>`).join('')}</dl></div>
    <div class="card" data-hs><h2>Roles</h2><p>Your role is <b>${esc(me().role)}</b>. Admins manage users; Proposal Managers load documents and apply amendments; Volume Leads edit the matrix and outline; Writers draft; Pricers price; Reviewers add findings; Viewers read only. Anyone except Viewers can update rows they own. <a href="#/users">See the permission matrix →</a></p></div>
    <div class="card" data-hs><h2>Troubleshooting</h2>
      <details data-hs><summary>A PDF uploaded but no requirements were found</summary><div><p>Scanned PDFs are images with no text layer. Run OCR first (Acrobat → Scan &amp; OCR), or paste the text with <i>Paste text</i>.</p></div></details>
      <details data-hs><summary>Requirements are split oddly or merged</summary><div><p>Extraction expects numbered paragraphs (L.4.1, C.3.2). Fix individual rows in Shred Review, or paste cleaner text.</p></div></details>
      <details data-hs><summary>The L/M/PWS links look wrong</summary><div><p>Links are suggested by keyword similarity. Use <i>Rebuild L/M/PWS links</i> after edits, and review links before export.</p></div></details>
      <details data-hs><summary>"Browser storage is full"</summary><div><p>The standalone version keeps data in this browser. Export a backup from Data &amp; Migration and remove old proposals, or use the PHP version.</p></div></details>
      <details data-hs><summary>PDF export opened a print dialog</summary><div><p>The PDF library loads from the internet. Offline, the app opens the print dialog instead: choose "Save as PDF". Word and Excel exports always work offline.</p></div></details>
      <details data-hs><summary>"Someone else just changed this proposal"</summary><div><p>PHP version only: another user saved first. The latest copy was loaded; repeat your change.</p></div></details>
    </div>
  </div>`;
};
function helpFilter(q){
  q = norm(q);
  document.querySelectorAll('.help [data-hs]').forEach(el => { el.style.display = !q || norm(el.textContent).includes(q) ? '' : 'none'; if(q && el.tagName === 'DETAILS' && norm(el.textContent).includes(q)) el.open = true; });
  document.querySelectorAll('.help dt[data-hs]').forEach(dt => { const dd = dt.nextElementSibling; const hit = !q || norm(dt.textContent + ' ' + dd.textContent).includes(q); dt.style.display = dd.style.display = hit ? '' : 'none'; });
}

/* ---------- About ---------- */
V.about = p => `${pageHead('About', 'What Proposal Workbench is and how it is built.')}
  <div class="grid g2">
    <div class="card"><h2>${esc(APP.name)}</h2>
      <p>A proposal management workbench for federal solicitations. It turns an RFP and its amendments into a live compliance matrix, a Section M–aligned outline and draft volumes, and checks the drafts for the gaps that keep proposals at "Acceptable."</p>
      <table><tr><th style="position:static;width:40%">Version</th><td>${esc(APP.version)} (${esc(APP.updated)})</td></tr>
      <tr><th style="position:static">Build</th><td>${window.SERVER_MODE ? 'PHP/SQLite multi-user server' : 'Standalone HTML (data stays in this browser)'}</td></tr>
      <tr><th style="position:static">Author</th><td>${esc(APP.author)}</td></tr>
      <tr><th style="position:static">Source code</th><td><a href="${APP.repo}" target="_blank" rel="noopener">GitHub repository</a></td></tr>
      <tr><th style="position:static">Live demo</th><td><a href="${APP.demo}" target="_blank" rel="noopener">GitHub Pages</a></td></tr></table></div>
    <div class="card"><h2>How it works</h2><ul class="small">
      <li>Documents are parsed in your browser (PDF.js, Mammoth). In the standalone version nothing is uploaded anywhere.</li>
      <li>Requirements are found by pattern matching on "shall / must / will"; links are suggested by keyword similarity. Always review them.</li>
      <li>The PHP version adds sign-in, roles, server-side permission checks, file storage, an activity log and email notifications.</li>
      <li>No AI service is called. AI-assisted extraction and drafting are on the roadmap.</li></ul></div>
    <div class="card"><h2>What's new in ${esc(APP.version)}</h2><ul class="small">
      <li>0.6.1: View button on the Exports page previews any report as a PDF before you download it.</li>
      <li>Sample proposal library with two fully loaded federal pursuits (FBS claims modernization at Red Team, OGI SOC and Zero Trust at Gold Team) plus training exercises.</li>
      <li>Outline places each PWS task under the technical subfactor it matches best.</li>
      <li>0.5: PDF, Word and Excel exports; light and dark themes; iPad and laptop layouts.</li></ul></div>
    <div class="card"><h2>Sample data</h2><p class="small">The sample solicitations (DES-27-R-0042, FBS-27-R-0108 and OGI-27-Q-0031), agencies, amendments and people are fictional and exist only for demos and training.</p></div>
  </div>`;

/* =========================================================================
   Guided tour
   ========================================================================= */
const hasDoc = () => P().baseline.length > 0;
const TOUR_STEPS = [
  {title: 'Welcome to Proposal Workbench', body: `<p>This 3-minute tour walks you through the full proposal workflow: load an RFP, build the compliance matrix, absorb amendments, write, check and review.</p><p class="small muted">Use <span class="kbd">→</span> / <span class="kbd">←</span> to move and <span class="kbd">Esc</span> to exit. You can restart it any time from the <b>Tour</b> button.</p>`},
  {sel: '[data-tour="nav"]', title: 'Navigation', body: '<p>Pages follow the proposal lifecycle, top to bottom: <b>Workspace</b> (load and track), <b>Write</b>, then <b>Review &amp; manage</b>. Red counters flag things that need attention.</p>'},
  {sel: '[data-tour="switcher"]', title: 'Proposals', body: '<p>Each solicitation is its own proposal. Switch between them here; managers can start a new one with <b>+ Proposal</b>.</p>'},
  {route: 'documents', sel: '#drop', title: 'Step 1 — Load the solicitation', body: () => `<p>Drop the RFP here (PDF, Word or text). The app finds every requirement and key fact and keeps a link to its source paragraph.</p>${hasDoc() ? '<p class="ok-t small">A solicitation is already loaded, so we can keep going.</p>' : '<p>No RFP handy? Load the fictional sample so the rest of the tour has something to show.</p>'}`,
    action: () => !hasDoc() && can('ingest') ? {label: 'Load the sample RFP for me', run: async () => { await loadDemo(); }} : null},
  {route: 'dashboard', sel: '.tiles', title: 'Dashboard at a glance', body: '<p>Days to the due date, how many requirements are addressed, unassigned rows, Section M orphans, open gap flags and items an amendment sent back for rework.</p>'},
  {route: 'dashboard', sel: '[data-tour="facts"]', title: 'Key facts', body: '<p>Due date, questions deadline, NAICS, set-aside, contract type, page limits, font and margins, pulled from the RFP. Fix anything wrong with <b>Edit key facts</b>.</p>'},
  {route: 'dashboard', sel: '[data-tour="disq"]', title: 'Disqualifier checklist', body: '<p>Page limits, format rules and certifications can get a proposal thrown out before anyone reads it. Each turns green once marked <b>Verified</b> in the matrix.</p>'},
  {route: 'shred', sel: 'main .para.has', title: 'Step 2 — Check the shred', body: '<p>Highlighted sentences became requirements. <b>Retire</b> false positives, or <b>+ Add as requirement</b> for anything missed. Tabs across the top switch between RFP sections.</p>'},
  {route: 'matrix', sel: '[data-tour="matrix"]', title: 'Step 3 — Compliance matrix', body: '<p>The control center. Each row links a Section L instruction, its Section M criterion and the PWS task to a proposal location. Set the <b>owner</b>, <b>location</b>, <b>status</b> and <b>evidence</b> for each row.</p>'},
  {route: 'matrix', sel: '[data-tour="export"]', title: 'Two exports', body: '<p><b>Export internal</b> keeps owners and notes for your team. <b>Export submission matrix</b> strips internal columns so it can go to the Government.</p>'},
  {route: 'amendments', sel: '[data-tour="amend"]', fallback: '[data-tour="questions"]', title: 'Step 4 — Amendments', body: () => `<p>Each amendment is compared with the current RFP. You see changed dates and page limits, a redline, and proposed matrix updates (new, updated or retired requirements). Apply the ones you accept; owners are notified.</p>${P().amendments.length ? '' : '<p class="small muted">No amendment yet. Upload the sample to see it in action.</p>'}`,
    action: () => hasDoc() && !P().amendments.length && can('ingest') ? {label: 'Upload sample Amendment 0001', run: async () => { await loadSampleAmendment(); }} : null},
  {route: 'amendments', sel: '[data-tour="questions"]', title: 'Clarification questions', body: '<p>Vague wording and Section M items with no Section L instruction become suggested questions for the Contracting Officer. Add them to the Q&amp;A log and record the answers.</p>'},
  {route: 'outline', sel: '.tree', title: 'Step 5 — Outline', body: '<p>Built from the Section L volumes, with every Section M subfactor and PWS task given a home and a page budget. A red banner means a scored item has nowhere to go — fix that before writing.</p>'},
  {route: 'drafts', sel: '#draft', title: 'Step 6 — Write', body: '<p>Pick a section on the left and write. <b>Insert structure scaffold</b> gives you the Understanding → Approach → Who → Proof pattern evaluators look for.</p>'},
  {route: 'drafts', sel: '[data-tour="gaps"]', title: 'Gap check on every save', body: '<p>Nine detectors flag common failures: restating the PWS, claims without proof, page-limit breaches, staffing that contradicts the approach, floating win themes and more. Each flag says how to fix it.</p>'},
  {route: 'themes', sel: 'main .card', title: 'Win themes', body: '<p>Tie each discriminator to a customer concern, a proof point and the section where it will be scored. Themes that only live in the executive summary are flagged.</p>'},
  {route: 'pricing', sel: '[data-tour="realism"]', title: 'Pricing realism', body: '<p>Labor is priced by task. This check warns when a draft promises senior expertise but the price uses mostly junior hours — a common realism finding.</p>'},
  {route: 'reviews', sel: 'main .grid', title: 'Color reviews', body: '<p>Pink, Red and Gold Team findings are recorded like an evaluator would: strengths, weaknesses, deficiencies and risks, each tied to a section.</p>'},
  {route: 'exports', sel: '[data-tour="exports"]', title: 'Export anything', body: '<p><b>View</b> any report as a PDF right here, or download the status report, compliance matrix, proposal draft, gap report, amendments, reviews, pricing or Q&amp;A log as <b>PDF</b>, <b>Word</b> or <b>Excel</b>, or everything as one package.</p>'},
  {route: 'users', sel: '[data-tour="perms"]', title: 'Roles and permissions', body: '<p>Each role sees and edits different things. Use <b>Switch user</b> in the header to try the app as a Writer or Reviewer.</p>'},
  {route: 'help', sel: '[data-tour="tourbtn"]', title: "You're ready", body: '<p>That\'s the workflow. <b>Help</b> has a page-by-page guide, glossary and troubleshooting; <b>About</b> explains how the app is built. Restart this tour any time with the <b>Tour</b> button.</p>'}
];
const Tour = {
  on: false, i: 0, asked: false,
  key(){ return 'pw_tour_seen_' + (me() ? me().id : ''); },
  seen(){ try { return localStorage.getItem(this.key()) === '1'; } catch(e){ return true; } },
  markSeen(){ try { localStorage.setItem(this.key(), '1'); } catch(e){} },
  maybeOffer(){
    if(this.asked || !me() || this.seen()) return;
    this.asked = true; this.markSeen();
    setTimeout(() => modal('Welcome to ' + APP.name, `<p>New here? A short guided tour shows you how to go from an RFP to a compliant, reviewed proposal.</p><p class="small muted">You can start it later from the <b>Tour</b> button, or read <b>Help</b>.</p>`, () => { Tour.start(); }, 'Start the tour'), 250);
  },
  start(i = 0){ closeModal(); this.on = true; this.i = i; this.markSeen(); document.addEventListener('keydown', this.onKey); window.addEventListener('resize', this.onResize); this.show(); },
  end(done){
    this.on = false; document.body.classList.remove('nav-open'); ['tour-hl','tour-pop','tour-block'].forEach(id => { const e = document.getElementById(id); if(e) e.remove(); });
    document.removeEventListener('keydown', this.onKey); window.removeEventListener('resize', this.onResize);
    if(done) toast('Tour complete. Help has more detail any time.', 'ok');
  },
  step(){ return TOUR_STEPS[this.i]; },
  async go(d){ const n = this.i + d; if(n < 0) return; if(n >= TOUR_STEPS.length) return this.end(true); this.i = n; await this.show(); },
  async show(){
    const s = this.step();
    if(s.route && route() !== s.route){ location.hash = '#/' + s.route; await sleep(150); }
    document.body.classList.toggle('nav-open', s.sel === '[data-tour="nav"]' && matchMedia('(max-width:1023px)').matches); await sleep(s.sel === '[data-tour="nav"]' ? 260 : 0);
    await sleep(30); this.redraw(true);
  },
  target(){ const s = this.step(); return (s.sel && document.querySelector(s.sel)) || (s.fallback && document.querySelector(s.fallback)) || null; },
  redraw(scroll){
    if(!this.on) return;
    const s = this.step(), el = this.target();
    if(el && scroll) el.scrollIntoView({block: 'center', inline: 'nearest'});
    let blk = document.getElementById('tour-block'), hl = document.getElementById('tour-hl'), pop = document.getElementById('tour-pop');
    if(!blk){ blk = document.createElement('div'); blk.id = 'tour-block'; document.body.appendChild(blk); }
    if(!hl){ hl = document.createElement('div'); hl.id = 'tour-hl'; document.body.appendChild(hl); }
    if(!pop){ pop = document.createElement('div'); pop.id = 'tour-pop'; pop.setAttribute('role', 'dialog'); pop.setAttribute('aria-live', 'polite'); document.body.appendChild(pop); }
    const body = typeof s.body === 'function' ? s.body() : s.body;
    const a = s.action ? s.action() : null;
    const missing = s.sel && !el ? '<p class="small muted">This part appears once a solicitation is loaded.</p>' : '';
    const last = this.i === TOUR_STEPS.length - 1;
    pop.innerHTML = `<div class="prog"><i style="width:${Math.round((this.i + 1) * 100 / TOUR_STEPS.length)}%"></i></div><h3>${esc(s.title)}</h3>${body}${missing}
      ${a ? `<button class="btn pri sm" id="tour-act" style="margin-top:6px">${esc(a.label)}</button>` : ''}
      <div class="tf"><button class="btn sm" onclick="Tour.end()">Skip tour</button><span class="small muted">${this.i + 1} of ${TOUR_STEPS.length}</span>
      <span class="row">${this.i ? '<button class="btn sm" onclick="Tour.go(-1)">Back</button>' : ''}<button class="btn sm pri" onclick="Tour.go(1)">${last ? 'Finish' : 'Next'}</button></span></div>`;
    if(a) $('#tour-act').onclick = async () => { const b = $('#tour-act'); b.disabled = true; b.innerHTML = '<span class="spin"></span> Working…'; try { await a.run(); } catch(e){ toast(e.message, 'bad'); } await this.show(); };
    const vw = window.innerWidth, vh = window.innerHeight, pw = pop.offsetWidth, ph = pop.offsetHeight, m = 12;
    if(!el){ hl.style.display = 'none'; blk.classList.add('dim'); pop.style.left = Math.max(m, (vw - pw) / 2) + 'px'; pop.style.top = Math.max(m, (vh - ph) / 2) + 'px'; return; }
    blk.classList.remove('dim'); hl.style.display = '';
    const r = el.getBoundingClientRect(), pad = 6;
    const top = Math.max(4, r.top - pad), left = Math.max(4, r.left - pad), w = Math.min(vw - 8, r.width + pad * 2), h = Math.min(vh - 8 - top, r.height + pad * 2);
    Object.assign(hl.style, {top: top + 'px', left: left + 'px', width: w + 'px', height: h + 'px'});
    let pt, pl;
    if(top + h + m + ph < vh) pt = top + h + m;
    else if(top - m - ph > 0) pt = top - m - ph;
    else if(left + w + m + pw < vw){ pt = Math.max(m, Math.min(vh - ph - m, top)); pl = left + w + m; }
    else if(left - m - pw > 0){ pt = Math.max(m, Math.min(vh - ph - m, top)); pl = left - m - pw; }
    else pt = vh - ph - m;
    if(pl === undefined) pl = Math.max(m, Math.min(vw - pw - m, left));
    pop.style.top = pt + 'px'; pop.style.left = pl + 'px';
  },
  onKey(e){ if(!Tour.on || $('#modal').classList.contains('open')) return; if(e.key === 'ArrowRight') Tour.go(1); else if(e.key === 'ArrowLeft') Tour.go(-1); else if(e.key === 'Escape') Tour.end(); },
  onResize(){ Tour.redraw(false); }
};

/* =========================================================================
   Exports: PDF, Word (.docx) and Excel (.xlsx)
   Word and Excel files are written natively (Office Open XML in a zip), so they
   work offline. PDF uses jsPDF + AutoTable, with a print-to-PDF fallback.
   A report is {title, subtitle, landscape, sections:[{h, level, p:[], table:{cols, rows, widths}, sheet, docOnly, xlsxOnly}]}.
   ========================================================================= */
const FMT = {pdf: 'PDF', docx: 'Word', xlsx: 'Excel'};
const MIME = {docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', pdf: 'application/pdf'};
const xesc = s => String(s ?? '').replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F￾￿]/g, '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
const cellText = c => (c && typeof c === 'object') ? (c.fmt === 'money' ? money(c.v) : String(c.v)) : String(c ?? '');
const words = t => { t = String(t || '').trim(); return t ? t.split(/\s+/).length : 0; };

/* ---------- zip (stored) ---------- */
const CRC_TABLE = (() => { const t = new Uint32Array(256); for(let n = 0; n < 256; n++){ let c = n; for(let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
function crc32(buf){ let c = 0xFFFFFFFF; for(let i = 0; i < buf.length; i++) c = CRC_TABLE[(c ^ buf[i]) & 0xFF] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; }
function zipStore(files, type){
  const enc = new TextEncoder(), parts = [], central = []; let offset = 0;
  const d = new Date(), time = (d.getHours() << 11) | (d.getMinutes() << 5) | (d.getSeconds() >> 1), date = ((d.getFullYear() - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate();
  files.forEach(f => {
    const name = enc.encode(f.name), data = enc.encode(f.data), crc = crc32(data);
    const lh = new DataView(new ArrayBuffer(30));
    [[0, 0x04034b50, 4], [4, 20, 2], [6, 0x0800, 2], [8, 0, 2], [10, time, 2], [12, date, 2], [14, crc, 4], [18, data.length, 4], [22, data.length, 4], [26, name.length, 2], [28, 0, 2]].forEach(([o, v, n]) => n === 4 ? lh.setUint32(o, v, true) : lh.setUint16(o, v, true));
    const ch = new DataView(new ArrayBuffer(46));
    [[0, 0x02014b50, 4], [4, 20, 2], [6, 20, 2], [8, 0x0800, 2], [10, 0, 2], [12, time, 2], [14, date, 2], [16, crc, 4], [20, data.length, 4], [24, data.length, 4], [28, name.length, 2], [42, offset, 4]].forEach(([o, v, n]) => n === 4 ? ch.setUint32(o, v, true) : ch.setUint16(o, v, true));
    parts.push(lh, name, data); central.push(ch, name);
    offset += 30 + name.length + data.length;
  });
  const cd = central.reduce((a, x) => a + x.byteLength, 0), end = new DataView(new ArrayBuffer(22));
  end.setUint32(0, 0x06054b50, true); end.setUint16(8, files.length, true); end.setUint16(10, files.length, true); end.setUint32(12, cd, true); end.setUint32(16, offset, true);
  return new Blob([...parts, ...central, end], {type});
}
const coreXml = rep => `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>${xesc(rep.title)}</dc:title><dc:creator>${xesc(me() ? me().name : APP.name)}</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">${new Date().toISOString().replace(/\.\d+Z$/, 'Z')}</dcterms:created></cp:coreProperties>`;

/* ---------- Word (.docx) ---------- */
function buildDocx(rep){
  const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
  const run = (t, o = {}) => `<w:r>${o.b || o.color || o.sz ? `<w:rPr>${o.b ? '<w:b/>' : ''}${o.color ? `<w:color w:val="${o.color}"/>` : ''}${o.sz ? `<w:sz w:val="${o.sz}"/>` : ''}</w:rPr>` : ''}<w:t xml:space="preserve">${xesc(t)}</w:t></w:r>`;
  const para = (t, style) => `<w:p>${style ? `<w:pPr><w:pStyle w:val="${style}"/></w:pPr>` : ''}${run(t)}</w:p>`;
  const pageW = rep.landscape ? 15840 : 12240, pageH = rep.landscape ? 12240 : 15840, M = 1080, usable = pageW - 2 * M;
  const table = tb => {
    const ws = tb.widths || tb.cols.map(() => 1), tot = ws.reduce((a, b) => a + b, 0), tw = ws.map(w => Math.floor(usable * w / tot));
    const cell = (c, i, head) => `<w:tc><w:tcPr><w:tcW w:w="${tw[i]}" w:type="dxa"/>${head ? '<w:shd w:val="clear" w:color="auto" w:fill="101418"/>' : ''}</w:tcPr>${cellText(c).split('\n').map(line => `<w:p><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr>${run(line, head ? {b: 1, color: 'FFFFFF', sz: 18} : {sz: 18})}</w:p>`).join('')}</w:tc>`;
    return `<w:tbl><w:tblPr><w:tblStyle w:val="PWTable"/><w:tblW w:w="${usable}" w:type="dxa"/><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>${tw.map(w => `<w:gridCol w:w="${w}"/>`).join('')}</w:tblGrid><w:tr><w:trPr><w:tblHeader/></w:trPr>${tb.cols.map((c, i) => cell(c, i, true)).join('')}</w:tr>${tb.rows.map(r => `<w:tr><w:trPr><w:cantSplit/></w:trPr>${tb.cols.map((_, i) => cell(r[i], i, false)).join('')}</w:tr>`).join('')}</w:tbl><w:p/>`;
  };
  let body = para(rep.title, 'Title') + para(rep.subtitle, 'Subtitle');
  rep.sections.filter(s => !s.xlsxOnly).forEach(s => {
    if(s.h) body += para(s.h, s.level === 1 ? 'Heading1' : 'Heading2');
    (s.p || []).forEach((t, i) => String(t).split('\n').forEach(line => { body += para(line, s.meta && i === 0 ? 'Subtle' : null); }));
    if(s.table) body += s.table.rows.length ? table(s.table) : para(s.empty || 'None.', 'Subtle');
  });
  const doc = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ${NS}><w:body>${body}<w:sectPr><w:footerReference w:type="default" r:id="rId2"/><w:pgSz w:w="${pageW}" w:h="${pageH}"${rep.landscape ? ' w:orient="landscape"' : ''}/><w:pgMar w:top="${M}" w:right="${M}" w:bottom="${M}" w:left="${M}" w:header="720" w:footer="540" w:gutter="0"/></w:sectPr></w:body></w:document>`;
  const footer = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ${NS}><w:p><w:pPr><w:pBdr><w:top w:val="single" w:sz="8" w:space="4" w:color="FFD84A"/></w:pBdr><w:tabs><w:tab w:val="right" w:pos="${usable}"/></w:tabs></w:pPr>${run(`${rep.title} · ${P().facts.solNo || P().name}`, {sz: 16, color: '5B6672'})}<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="5B6672"/></w:rPr><w:tab/><w:t xml:space="preserve">Page </w:t></w:r><w:fldSimple w:instr=" PAGE "><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="5B6672"/></w:rPr><w:t>1</w:t></w:r></w:fldSimple></w:p></w:ftr>`;
  const bdr = (k) => `<w:${k} w:val="single" w:sz="4" w:space="0" w:color="D5DAE0"/>`;
  const styles = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles ${NS}><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri" w:eastAsia="Calibri"/><w:color w:val="101418"/><w:sz w:val="22"/><w:szCs w:val="22"/><w:lang w:val="en-US"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>
<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>
<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr><w:spacing w:after="40"/></w:pPr><w:rPr><w:b/><w:sz w:val="44"/></w:rPr></w:style>
<w:style w:type="paragraph" w:styleId="Subtitle"><w:name w:val="Subtitle"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="24" w:space="6" w:color="FFD84A"/></w:pBdr><w:spacing w:after="280"/></w:pPr><w:rPr><w:color w:val="5B6672"/><w:sz w:val="20"/></w:rPr></w:style>
<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr><w:keepNext/><w:spacing w:before="360" w:after="120"/><w:outlineLvl w:val="0"/></w:pPr><w:rPr><w:b/><w:sz w:val="32"/></w:rPr></w:style>
<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr><w:keepNext/><w:spacing w:before="240" w:after="80"/><w:outlineLvl w:val="1"/></w:pPr><w:rPr><w:b/><w:sz w:val="26"/></w:rPr></w:style>
<w:style w:type="paragraph" w:styleId="Subtle"><w:name w:val="Subtle"/><w:basedOn w:val="Normal"/><w:rPr><w:i/><w:color w:val="5B6672"/><w:sz w:val="20"/></w:rPr></w:style>
<w:style w:type="table" w:default="1" w:styleId="TableNormal"><w:name w:val="Normal Table"/><w:tblPr><w:tblInd w:w="0" w:type="dxa"/><w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="108" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style>
<w:style w:type="table" w:styleId="PWTable"><w:name w:val="Workbench Table"/><w:basedOn w:val="TableNormal"/><w:tblPr><w:tblBorders>${['top','left','bottom','right','insideH','insideV'].map(bdr).join('')}</w:tblBorders><w:tblCellMar><w:top w:w="50" w:type="dxa"/><w:left w:w="90" w:type="dxa"/><w:bottom w:w="50" w:type="dxa"/><w:right w:w="90" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style></w:styles>`;
  return zipStore([
    {name: '[Content_Types].xml', data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>`},
    {name: '_rels/.rels', data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>`},
    {name: 'word/_rels/document.xml.rels', data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/></Relationships>`},
    {name: 'word/document.xml', data: doc}, {name: 'word/styles.xml', data: styles}, {name: 'word/footer1.xml', data: footer}, {name: 'docProps/core.xml', data: coreXml(rep)}
  ], MIME.docx);
}

/* ---------- Excel (.xlsx) ---------- */
function buildXlsx(rep){
  const used = new Set();
  const sname = n => { const s = (String(n || 'Sheet').replace(/[\[\]:*?\/\\]/g, ' ').trim() || 'Sheet').slice(0, 31); let k = s, i = 2; while(used.has(k.toLowerCase())) k = s.slice(0, 27) + ' (' + i++ + ')'; used.add(k.toLowerCase()); return k; };
  const colL = i => { let s = ''; i++; while(i > 0){ const m = (i - 1) % 26; s = String.fromCharCode(65 + m) + s; i = Math.floor((i - 1) / 26); } return s; };
  const sheets = [];
  const summary = [{s: 3, v: rep.title}, {s: 2, v: rep.subtitle}, null];
  rep.sections.filter(s => !s.docOnly).forEach(s => {
    if(s.p && s.p.length){ if(s.h) summary.push({s: 4, v: s.h}); s.p.forEach(t => summary.push({s: 2, v: String(t)})); summary.push(null); }
    if(s.table) sheets.push({name: s.sheet || s.h || 'Table', cols: s.table.cols, rows: s.table.rows});
  });
  const cellXml = (c, ref, style) => {
    if(c && typeof c === 'object' && typeof c.v === 'number') return `<c r="${ref}" s="${c.fmt === 'money' ? 5 : style}"><v>${c.v}</v></c>`;
    if(typeof c === 'number' && isFinite(c)) return `<c r="${ref}" s="${style}"><v>${c}</v></c>`;
    const t = cellText(c); return t === '' ? '' : `<c r="${ref}" t="inlineStr" s="${style}"><is><t xml:space="preserve">${xesc(t.slice(0, 32000))}</t></is></c>`;
  };
  const sheetXml = sh => {
    const n = sh.cols.length, rows = sh.rows;
    const width = i => Math.min(70, Math.max(8, ...[sh.cols[i], ...rows.slice(0, 300).map(r => r[i])].map(v => Math.max(...cellText(v).split('\n').map(l => l.length))) ) * 1.05 + 2);
    const data = [`<row r="1">${sh.cols.map((c, i) => cellXml(c, colL(i) + 1, 1)).join('')}</row>`].concat(rows.map((r, ri) => `<row r="${ri + 2}">${sh.cols.map((_, i) => cellXml(r[i], colL(i) + (ri + 2), 2)).join('')}</row>`)).join('');
    return `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/><cols>${sh.cols.map((_, i) => `<col min="${i + 1}" max="${i + 1}" width="${width(i).toFixed(1)}" customWidth="1"/>`).join('')}</cols><sheetData>${data}</sheetData>${rows.length ? `<autoFilter ref="A1:${colL(n - 1)}${rows.length + 1}"/>` : ''}<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>`;
  };
  const summaryXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols><col min="1" max="1" width="120" customWidth="1"/></cols><sheetData>${summary.map((c, i) => c ? `<row r="${i + 1}">${cellXml(c.v, 'A' + (i + 1), c.s)}</row>` : '').join('')}</sheetData></worksheet>`;
  const all = [{name: sname('Summary'), xml: summaryXml}, ...sheets.map(s => ({name: sname(s.name), xml: sheetXml(s)}))];
  const styles = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0"/></numFmts><fonts count="4"><font><sz val="11"/><color rgb="FF101418"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="16"/><color rgb="FF101418"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="12"/><color rgb="FF101418"/><name val="Calibri"/><family val="2"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF101418"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FFE3E6EA"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`;
  return zipStore([
    {name: '[Content_Types].xml', data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>${all.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join('')}<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>`},
    {name: '_rels/.rels', data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>`},
    {name: 'xl/workbook.xml', data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView activeTab="${all.length > 1 ? 1 : 0}"/></bookViews><sheets>${all.map((s, i) => `<sheet name="${xesc(s.name)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join('')}</sheets><definedNames>${all.slice(1).map((s, i) => sheets[i].rows.length ? `<definedName name="_xlnm._FilterDatabase" localSheetId="${i + 1}" hidden="1">'${xesc(s.name.replace(/'/g, "''"))}'!$A$1:$${colL(sheets[i].cols.length - 1)}$${sheets[i].rows.length + 1}</definedName>` : '').join('')}</definedNames></workbook>`},
    {name: 'xl/_rels/workbook.xml.rels', data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${all.map((_, i) => `<Relationship Id="rId${i + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join('')}<Relationship Id="rId${all.length + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>`},
    {name: 'xl/styles.xml', data: styles},
    ...all.map((s, i) => ({name: `xl/worksheets/sheet${i + 1}.xml`, data: s.xml})),
    {name: 'docProps/core.xml', data: coreXml(rep)}
  ], MIME.xlsx);
}

/* ---------- PDF ---------- */
const PDF_MAP = {'→':'->','←':'<-','↔':'<->','✓':'Yes','✗':'No','⚠':'!','●':'*','≥':'>=','≤':'<=','×':'x','⟲':'','·':'·'};
const CP1252_EXTRA = '–—‘’“”•…€™';
const pdfSafe = s => cellText(s).replace(/[^\u0000-ÿ]/g, ch => PDF_MAP[ch] ?? (CP1252_EXTRA.includes(ch) ? ch : '?'));
async function buildPdf(rep){
  await loadScript(CDN.jspdf); await loadScript(CDN.autotable);
  const {jsPDF} = window.jspdf, doc = new jsPDF({orientation: rep.landscape ? 'landscape' : 'portrait', unit: 'pt', format: 'letter'});
  const W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight(), M = 46, maxW = W - 2 * M; let y = M;
  const INK = [16, 20, 24], SLATE = [91, 102, 114];
  const ensure = h => { if(y + h > H - M - 14){ doc.addPage(); y = M; } };
  const text = (t, size, style, color, gap) => { doc.setFont('helvetica', style); doc.setFontSize(size); doc.setTextColor(...color); doc.splitTextToSize(pdfSafe(t), maxW).forEach(l => { ensure(size * 1.35); doc.text(l, M, y + size); y += size * 1.35; }); y += gap; };
  text(rep.title, 20, 'bold', INK, 2); text(rep.subtitle, 9.5, 'normal', SLATE, 4);
  doc.setDrawColor(255, 216, 74); doc.setLineWidth(3); doc.line(M, y, W - M, y); y += 18;
  rep.sections.filter(s => !s.xlsxOnly).forEach(s => {
    if(s.h){ ensure(48); text(s.h, s.level === 1 ? 15 : 12, 'bold', INK, 4); }
    (s.p || []).forEach((t, i) => String(t).split('\n').forEach(line => text(line, s.meta && i === 0 ? 9 : 10, s.meta && i === 0 ? 'italic' : 'normal', s.meta && i === 0 ? SLATE : INK, 4)));
    if(s.table){
      if(!s.table.rows.length){ text(s.empty || 'None.', 9.5, 'italic', SLATE, 6); return; }
      const ws = s.table.widths || s.table.cols.map(() => 1), tot = ws.reduce((a, b) => a + b, 0);
      doc.autoTable({startY: y, head: [s.table.cols.map(pdfSafe)], body: s.table.rows.map(r => s.table.cols.map((_, i) => pdfSafe(r[i]))), margin: {left: M, right: M, top: M, bottom: M + 14},
        styles: {font: 'helvetica', fontSize: s.table.cols.length > 9 ? 7 : 8.5, cellPadding: 4, overflow: 'linebreak', textColor: INK, lineColor: [227, 230, 234], lineWidth: 0.5, valign: 'top'},
        headStyles: {fillColor: INK, textColor: 255, fontStyle: 'bold'}, alternateRowStyles: {fillColor: [246, 247, 249]},
        columnStyles: Object.fromEntries(ws.map((w, i) => [i, {cellWidth: maxW * w / tot}]))});
      y = doc.lastAutoTable.finalY + 18;
    }
  });
  const n = doc.getNumberOfPages(), foot = pdfSafe(`${rep.title} · ${P().facts.solNo || P().name}`);
  for(let i = 1; i <= n; i++){ doc.setPage(i); doc.setDrawColor(255, 216, 74); doc.setLineWidth(1); doc.line(M, H - 34, W - M, H - 34); doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor(...SLATE); doc.text(foot, M, H - 22); doc.text(`Page ${i} of ${n}`, W - M, H - 22, {align: 'right'}); }
  return doc.output('blob');
}
function reportHtml(rep){
  const tbl = tb => tb.rows.length ? `<table><thead><tr>${tb.cols.map(c => `<th>${esc(c)}</th>`).join('')}</tr></thead><tbody>${tb.rows.map(r => `<tr>${tb.cols.map((_, i) => `<td>${esc(cellText(r[i])).replace(/\n/g, '<br>')}</td>`).join('')}</tr>`).join('')}</tbody></table>` : '<p class="s">None.</p>';
  return `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${esc(rep.title)}</title><style>@page{size:letter ${rep.landscape ? 'landscape' : 'portrait'};margin:0.6in}body{font:10.5pt/1.45 Manrope,Calibri,Arial,sans-serif;color:#101418}h1{font-size:20pt;margin:0}.sub{color:#5b6672;border-bottom:3pt solid #ffd84a;padding-bottom:6pt;margin-bottom:14pt}h2{font-size:14pt;margin:16pt 0 6pt}h3{font-size:12pt;margin:12pt 0 4pt}table{border-collapse:collapse;width:100%;font-size:8.5pt;margin:4pt 0 12pt}th{background:#101418;color:#fff;text-align:left;padding:4pt}td{border-bottom:0.5pt solid #e3e6ea;padding:4pt;vertical-align:top}tr{page-break-inside:avoid}thead{display:table-header-group}.s{color:#5b6672;font-style:italic}</style></head><body><h1>${esc(rep.title)}</h1><div class="sub">${esc(rep.subtitle)}</div>${rep.sections.filter(s => !s.xlsxOnly).map(s => `${s.h ? `<h${s.level === 1 ? 2 : 3}>${esc(s.h)}</h${s.level === 1 ? 2 : 3}>` : ''}${(s.p || []).map((t, i) => `<p class="${s.meta && i === 0 ? 's' : ''}">${esc(t).replace(/\n/g, '<br>')}</p>`).join('')}${s.table ? tbl(s.table) : ''}`).join('')}</body></html>`;
}
function printReport(rep){
  const html = reportHtml(rep);
  const f = document.createElement('iframe'); f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'; document.body.appendChild(f);
  f.contentDocument.open(); f.contentDocument.write(html); f.contentDocument.close();
  setTimeout(() => { f.contentWindow.focus(); f.contentWindow.print(); setTimeout(() => f.remove(), 60000); }, 400);
}

/* ---------- Reports ---------- */
const repMeta = (p, what) => `${p.facts.solNo || p.name} · ${what} · generated ${new Date().toLocaleString([], {dateStyle: 'medium', timeStyle: 'short'})}${me() ? ' by ' + me().name : ''}`;
const linkOr = (p, id, r, secs) => reqLabel(p, id) || (secs.includes(r.section) ? r.paraRef : '');
function rMatrix(p, internal){
  const rows = p.reqs.filter(r => r.active).map(r => {
    const L = linkOr(p, r.lRef, r, ['L']), M = linkOr(p, r.mRef, r, ['M']), W = linkOr(p, r.pwsRef, r, ['C','PWS']);
    if(internal) return [reqLabel(p, r.id), r.paraRef, r.type + (r.disq ? ' (disqualifier)' : ''), r.text, L, M, W, r.location, userName(r.owner), r.status, r.evidence, r.notes];
    const n = p.outline.find(x => x.num === r.location);
    return [reqLabel(p, r.id), r.paraRef, r.text, L, M, W, n ? `${r.location} ${n.title}` : r.location];
  });
  return {title: internal ? 'Compliance Matrix (Internal)' : 'Compliance Matrix', subtitle: repMeta(p, `${rows.length} requirements`), landscape: true,
    sections: [{sheet: internal ? 'Internal Matrix' : 'Compliance Matrix', table: internal
      ? {cols: ['Req ID','Source','Type','Requirement','Section L','Section M','PWS','Location','Owner','Status','Evidence','Notes'], rows, widths: [5,5,7,30,5,5,5,6,8,7,10,9]}
      : {cols: ['Req ID','RFP ref','Requirement','Section L','Section M','PWS','Proposal location'], rows, widths: [6,6,44,7,7,7,18]}}]};
}
function rStatus(p){
  const s = stats(p), f = p.facts, g = gapCheck(p), dd = daysTo(f.dueDate);
  const cov = p.outline.filter(n => n.level === 0).map(v => { const pre = v.num.replace(/\.0$/, ''); const rs = p.reqs.filter(r => r.active && (r.location === v.num || r.location.startsWith(pre + '.'))); const d = rs.filter(r => ['Addressed','Verified'].includes(r.status)).length; return [v.title, rs.length, d, rs.length ? Math.round(d * 100 / rs.length) + '%' : '—']; });
  return {title: 'Proposal Status Report', subtitle: repMeta(p, 'status'), sections: [
    {h: 'Summary', level: 1, p: [`${p.name}${f.dueDate ? ` is due ${f.dueDate}${f.dueTime ? ' at ' + f.dueTime : ''}` : ''}${dd !== null ? ` (${dd} days from today)` : ''}. ${s.done} of ${s.total} active requirements (${s.cov}%) are addressed or verified; ${s.unassigned} are unassigned and ${s.rework} need rework after amendments. ${g.length} gap flag${g.length === 1 ? ' is' : 's are'} open.`]},
    {h: 'Key metrics', level: 2, sheet: 'Metrics', table: {cols: ['Metric','Value'], rows: [['Days to due date', dd ?? '—'], ['Active requirements', s.total], ['Addressed / verified', s.cov + '%'], ['Unassigned rows', s.unassigned], ['Section M orphans', p.outline.length ? s.orphanM : '—'], ['Open gap flags', g.length], ['Needs rework', s.rework], ['Pending amendments', p.amendments.filter(a => a.status === 'pending').length]], widths: [3, 1]}},
    {h: 'Key facts', level: 2, sheet: 'Key Facts', table: {cols: ['Fact','Value'], rows: Object.keys(FACT_LABELS).filter(k => f[k] && (k !== 'pageLimits' || f[k].length)).map(k => [FACT_LABELS[k], k === 'pageLimits' ? f[k].map(v => `${v.volume}: ${v.pages} pp`).join('; ') : String(f[k])]), widths: [1, 3]}},
    {h: 'Disqualifier checklist', level: 2, sheet: 'Disqualifiers', table: {cols: ['Req ID','Requirement','Status','Owner'], rows: s.disq.map(r => [reqLabel(p, r.id), r.text, r.status, userName(r.owner)]), widths: [1, 7, 1.5, 1.8]}},
    {h: 'Coverage by volume', level: 2, sheet: 'Coverage', table: {cols: ['Volume','Requirements','Addressed','Coverage'], rows: cov, widths: [4, 1.3, 1.3, 1.2]}, empty: 'Generate the outline to see coverage.'},
    {h: 'Schedule', level: 2, sheet: 'Schedule', table: {cols: ['Date','Milestone','Days from today'], rows: milestones(p).map(m => [fmtD(m.date), m.name, daysTo(m.date)]), widths: [1.4, 5, 1.4]}, empty: 'No due date set.'},
    {h: 'Gap flags by detector', level: 2, sheet: 'Gap Summary', table: {cols: ['Code','Detector','Open flags'], rows: Object.keys(GAPS).map(k => [k, GAPS[k], g.filter(x => x.code === k).length]), widths: [0.8, 5, 1.2]}}
  ]};
}
function rDraft(p){
  const wpp = +p.settings.wpp || 500, secs = [];
  secs.push({h: 'Outline', level: 1, sheet: 'Outline', table: {cols: ['No.','Section','Page budget','Est. pages','Owner','Requirements'], rows: p.outline.map(n => [n.num, n.title, n.pages ?? '', words(p.drafts[n.id]) ? +(words(p.drafts[n.id]) / wpp).toFixed(1) : 0, userName(n.owner), p.reqs.filter(r => r.active && r.location === n.num).length]), widths: [1, 6, 1.3, 1.2, 2, 1.4]}, empty: 'No outline yet.'});
  p.outline.forEach(n => {
    const t = (p.drafts[n.id] || '').trim(), rs = p.reqs.filter(r => r.active && r.location === n.num);
    secs.push({h: `${n.num} ${n.title}`, level: n.level === 0 ? 1 : 2, docOnly: true, meta: true,
      p: [`Page budget: ${n.pages ?? '—'} · Owner: ${userName(n.owner) || '—'}${rs.length ? ' · Addresses ' + rs.map(r => reqLabel(p, r.id)).join(', ') : ''}`, ...(t ? t.split(/\n\s*\n/) : n.level ? ['[Not yet drafted]'] : [])]});
  });
  secs.push({xlsxOnly: true, sheet: 'Drafts', table: {cols: ['No.','Section','Words','Draft text'], rows: p.outline.map(n => [n.num, n.title, words(p.drafts[n.id]), (p.drafts[n.id] || '').trim()])}});
  return {title: 'Proposal Draft', subtitle: repMeta(p, 'outline and draft volumes'), sections: secs};
}
function rGaps(p){
  const g = gapCheck(p), sev = {high: 'High', med: 'Medium', low: 'Low'};
  return {title: 'Gap Check Report', subtitle: repMeta(p, `${g.length} open flags`), sections: [
    {h: 'Summary', level: 1, sheet: 'By Detector', table: {cols: ['Code','Detector','Open flags'], rows: Object.keys(GAPS).map(k => [k, GAPS[k], g.filter(x => x.code === k).length]), widths: [0.8, 5, 1.2]}},
    {h: 'Findings', level: 1, sheet: 'Findings', table: {cols: ['Code','Section','Severity','Finding'], rows: g.map(x => { const n = p.outline.find(o => o.id === x.node); return [x.code, n ? `${n.num} ${n.title}` : 'Proposal-wide', sev[x.sev] || x.sev, x.msg + (x.quote ? `\n"${short(x.quote, 200)}"` : '')]; }), widths: [0.8, 3, 1.1, 8]}, empty: 'No open gap flags.'}
  ]};
}
function rAmend(p){
  const kind = {add: 'New requirement', update: 'Updated', retire: 'Retired'};
  const secs = [{h: 'Amendment log', level: 1, sheet: 'Amendment Log', table: {cols: ['Version','File','Status','Uploaded','Changes','Updates accepted','Acknowledged'], rows: p.amendments.map(a => [a.ver, a.name, a.status, fmtD(a.uploadedAt), a.changes.length, a.status === 'applied' ? `${a.actions.filter(x => x.applied).length} of ${a.actions.length}` : '—', a.status === 'applied' ? (a.ack ? 'Yes' : 'No') : '—']), widths: [1, 3.5, 1.2, 1.4, 1, 1.5, 1.3]}, empty: 'No amendments.'}];
  p.amendments.forEach(a => {
    secs.push({h: `${a.ver}: ${a.name}`, level: 2, p: a.factChanges.map(fc => `${FACT_LABELS[fc.key] || fc.key}: ${fc.old || '—'} → ${fc.new}`), docOnly: !a.factChanges.length});
    secs.push({sheet: `${a.ver} Updates`, table: {cols: ['Change','Solicitation ref','Req ID','Before','After','Applied'], rows: a.actions.map(x => [kind[x.kind], a.changes[x.ci].ref, reqLabel(p, x.reqId || x.newReqId) || '—', x.kind === 'add' ? '' : (x.oldText || x.text), x.kind === 'retire' ? '' : (x.newText || x.text), a.status === 'pending' ? 'Pending' : x.applied ? 'Yes' : 'No']), widths: [1.4, 1.2, 1, 5, 5, 1]}, empty: 'No requirement-level changes.'});
  });
  return {title: 'Amendment Report', subtitle: repMeta(p, `${p.amendments.length} amendment(s)`), landscape: true, sections: secs};
}
function rReviews(p){
  const cnt = []; ['Pink','Red','Gold'].forEach(c => FINDINGS.forEach(f => { const n = p.reviews.filter(r => r.color === c && r.finding === f).length; if(n) cnt.push([c, f, n]); }));
  return {title: 'Color Review Findings', subtitle: repMeta(p, `${p.reviews.length} findings`), sections: [
    {h: 'Summary', level: 1, sheet: 'Summary by Team', table: {cols: ['Team','Finding','Count'], rows: cnt, widths: [1, 2, 1]}, empty: 'No findings yet.'},
    {h: 'Findings', level: 1, sheet: 'Findings', table: {cols: ['Team','Section','Finding','Comment','Reviewer','Date'], rows: p.reviews.map(r => { const n = p.outline.find(o => o.id === r.node); return [r.color, n ? `${n.num} ${n.title}` : '', r.finding, r.comment, userName(r.by), fmtD(r.ts)]; }), widths: [0.8, 2.5, 1.5, 6, 1.6, 1.3]}, empty: 'No findings yet.'}
  ]};
}
function rPricing(p){
  const r = p.rates, c = priceCalc(p), tn = id => { const n = p.outline.find(o => o.id === id); return n ? `${n.num} ${n.title}` : ''; };
  return {title: 'Pricing Summary', subtitle: repMeta(p, p.facts.contractType || 'pricing'), sections: [
    {h: 'Total evaluated price', level: 1, p: [`${money(c.total)} across ${c.yrs} periods (base + ${c.yrs - 1} options). Wrap rate ${loadedRate(1, r).toFixed(3)}× (fringe ${r.fringe}%, overhead ${r.oh}%, G&A ${r.ga}%, fee ${r.fee}%, escalation ${r.esc}%/yr).`]},
    {h: 'Price by period', level: 2, sheet: 'By Period', table: {cols: ['Period','Price'], rows: [...c.byYear.map((v, i) => [i ? 'Option year ' + i : 'Base year', {v: Math.round(v), fmt: 'money'}]), ['Total', {v: Math.round(c.total), fmt: 'money'}]], widths: [2, 1]}},
    {h: 'Labor categories', level: 2, sheet: 'LCATs', table: {cols: ['Labor category','Level','Direct $/hr','Loaded $/hr','Hours/yr priced'], rows: p.lcats.map(l => [l.name, l.level, {v: +l.rate, fmt: 'money'}, {v: Math.round(loadedRate(l.rate, r) * 100) / 100, fmt: 'money'}, p.staffing.filter(s => s.lcat === l.id).reduce((a, b) => a + (+b.hours || 0), 0)]), widths: [3, 1.2, 1.3, 1.3, 1.4]}},
    {h: 'Staffing by task', level: 2, sheet: 'Staffing', table: {cols: ['Task','Labor category','Hours/yr','Loaded rate','Total (all years)'], rows: c.rows.map(s => [tn(s.task), s.l.name, +s.hours, {v: Math.round(s.ld * 100) / 100, fmt: 'money'}, {v: Math.round(s.tot), fmt: 'money'}]), widths: [4, 2.5, 1, 1.3, 1.6]}, empty: 'No staffing entered.'},
    {h: 'Cost / technical realism', level: 2, sheet: 'Realism', table: {cols: ['Task','Hours/yr','Senior+Principal share','Seniority claims in draft','Result'], rows: realism(p).map(x => [`${x.n.num} ${x.n.title}`, x.hrs, Math.round(x.share * 100) + '%', x.claims, x.flag || 'Consistent']), widths: [3.5, 1, 1.4, 1.4, 5]}}
  ]};
}
function rQa(p){
  return {title: 'Q&A Log', subtitle: repMeta(p, `${p.qa.length} questions`), sections: [
    {h: 'Questions and answers', level: 1, sheet: 'Q&A Log', table: {cols: ['Status','Question','Government answer','Affects'], rows: p.qa.map(q => [q.answer ? 'Answered' : q.status || 'Draft', q.question, q.answer, q.affects]), widths: [1, 5, 5, 1.3]}, empty: 'No questions logged.'},
    {h: 'Suggested clarification questions', level: 1, sheet: 'Suggested', table: {cols: ['Type','Question'], rows: p.baseline.length ? ambiguities(p).map(a => [a.kind, a.q]) : [], widths: [1.3, 8]}, empty: 'None detected.'}
  ]};
}
const REPORTS = [
  {id: 'status', file: 'Status_Report', title: 'Status report', desc: 'Summary, key metrics and facts, disqualifiers, coverage, schedule and gap counts. Good for leadership updates.', build: rStatus},
  {id: 'matrix-sub', file: 'Compliance_Matrix', title: 'Compliance matrix (submission)', desc: 'Requirement-to-location trace with Section L, M and PWS links. Internal columns removed.', build: p => rMatrix(p, false)},
  {id: 'matrix-int', file: 'Compliance_Matrix_INTERNAL', title: 'Compliance matrix (internal)', desc: 'Adds type, owner, status, evidence and notes for the proposal team.', build: p => rMatrix(p, true)},
  {id: 'draft', file: 'Proposal_Draft', title: 'Proposal draft', desc: 'Outline with page budgets, then every section\'s draft text and the requirements it addresses.', build: rDraft},
  {id: 'gaps', file: 'Gap_Report', title: 'Gap check report', desc: 'Every open gap flag by detector and section, with what to fix.', build: rGaps},
  {id: 'amend', file: 'Amendment_Report', title: 'Amendment report', desc: 'Amendment log, acknowledgments, key-date changes and each requirement update.', build: rAmend},
  {id: 'reviews', file: 'Review_Findings', title: 'Color review findings', desc: 'Pink, Red and Gold Team findings with counts by team and type.', build: rReviews},
  {id: 'pricing', file: 'Pricing_Summary', title: 'Pricing summary', desc: 'Total price by period, LCAT rates, staffing by task and the realism check.', build: rPricing},
  {id: 'qa', file: 'QA_Log', title: 'Q&A log', desc: 'Questions, Government answers and suggested clarification questions.', build: rQa},
  {id: 'package', file: 'Proposal_Package', title: 'Full proposal package', desc: 'Everything above in one file: status, internal matrix, draft, gaps, amendments, reviews, pricing and Q&A.', build: p => {
    const parts = [['Status', rStatus(p)], ['Matrix', rMatrix(p, true)], ['Draft', rDraft(p)], ['Gaps', rGaps(p)], ['Amend', rAmend(p)], ['Review', rReviews(p)], ['Price', rPricing(p)], ['Q&A', rQa(p)]];
    return {title: 'Proposal Package', subtitle: repMeta(p, 'full package'), landscape: true, sections: parts.flatMap(([pre, r]) => [{h: r.title, level: 1}, ...r.sections.map(s => ({...s, level: s.h ? 2 : s.level, sheet: s.sheet && !s.sheet.startsWith(pre) ? pre + ' - ' + s.sheet : s.sheet}))])};
  }}
];
function closeViewer(){ const v = document.getElementById('pdfview'); if(v){ if(v._url) setTimeout(() => URL.revokeObjectURL(v._url), 1000); v.remove(); document.removeEventListener('keydown', viewerKey); } }
function viewerKey(e){ if(e.key === 'Escape') closeViewer(); }
async function viewReport(id){
  const def = REPORTS.find(r => r.id === id); if(!def) return;
  if(!P().baseline.length && !confirm('No solicitation is loaded yet, so this report will be mostly empty. View anyway?')) return;
  const rep = def.build(P()), name = `${(P().facts.solNo || P().name).replace(/[^\w-]+/g, '_')}_${def.file}_${new Date().toISOString().slice(0, 10)}.pdf`;
  closeViewer();
  const v = document.createElement('div'); v.id = 'pdfview'; v.setAttribute('role', 'dialog'); v.setAttribute('aria-modal', 'true'); v.setAttribute('aria-label', def.title + ' preview');
  v.innerHTML = `<div class="pv-box"><div class="pv-head"><div><h3>${esc(def.title)}</h3><div class="small muted" id="pv-sub">Building PDF…</div></div><div class="row" id="pv-act"><button class="btn sm" onclick="closeViewer()">Close</button></div></div><div class="pv-body"><div class="pv-wait"><span class="spin"></span> Building preview…</div></div></div>`;
  v.addEventListener('click', e => { if(e.target === v) closeViewer(); });
  document.body.appendChild(v); document.addEventListener('keydown', viewerKey);
  let blob = null; try { blob = await buildPdf(rep); } catch(e){ console.warn(e); }
  if(!document.getElementById('pdfview')) return;   // closed while building
  const body = v.querySelector('.pv-body'), actions = v.querySelector('#pv-act'), sub = v.querySelector('#pv-sub');
  if(blob){
    const url = URL.createObjectURL(blob); v._url = url;
    sub.textContent = `${name} · ${(blob.size / 1024).toFixed(0)} KB`;
    body.innerHTML = `<iframe class="pv-frame" src="${url}#view=FitH" title="${esc(def.title)} PDF preview"></iframe>`;
    actions.innerHTML = `<a class="btn sm" href="${url}" target="_blank" rel="noopener">Open in new tab</a><button class="btn sm pri" id="pv-dl">Download PDF</button><button class="btn sm" onclick="closeViewer()">Close</button>`;
    v.querySelector('#pv-dl').onclick = () => { download(name, blob, MIME.pdf); toast(def.title + ' downloaded as PDF', 'ok'); };
  } else {
    sub.textContent = 'Print preview (the PDF library could not load — you may be offline)';
    body.innerHTML = `<iframe class="pv-frame pv-html" title="${esc(def.title)} preview"></iframe>`;
    body.querySelector('iframe').srcdoc = reportHtml(rep);
    actions.innerHTML = `<button class="btn sm pri" id="pv-print">Print / Save as PDF</button><button class="btn sm" onclick="closeViewer()">Close</button>`;
    v.querySelector('#pv-print').onclick = () => body.querySelector('iframe').contentWindow.print();
  }
  try { await API.call('report.exported', {id, fmt: 'view'}); } catch(e){}
}
async function exportReport(id, fmt){
  const def = REPORTS.find(r => r.id === id); if(!def) return;
  if(!P().baseline.length && !confirm('No solicitation is loaded yet, so this report will be mostly empty. Export anyway?')) return;
  const rep = def.build(P());
  const base = `${(P().facts.solNo || P().name).replace(/[^\w-]+/g, '_')}_${def.file}_${new Date().toISOString().slice(0, 10)}`;
  try {
    if(fmt === 'xlsx') download(base + '.xlsx', buildXlsx(rep), MIME.xlsx);
    else if(fmt === 'docx') download(base + '.docx', buildDocx(rep), MIME.docx);
    else {
      let blob = null; try { blob = await buildPdf(rep); } catch(e){ console.warn(e); }
      if(blob) download(base + '.pdf', blob, MIME.pdf);
      else { toast('The PDF library could not load (offline?). Opening the print dialog instead — choose "Save as PDF".'); printReport(rep); }
    }
    toast(`${def.title} exported as ${FMT[fmt]}`, 'ok');
  } catch(e){ toast('Export failed: ' + e.message, 'bad'); console.error(e); return; }
  try { await API.call('report.exported', {id, fmt}); } catch(e){}
}
const fmtButtons = (id, close) => `<button class="btn sm" onclick="${close ? 'closeModal();' : ''}viewReport('${id}')" title="Preview the PDF before downloading"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>View</button>` + ['pdf','docx','xlsx'].map(f => `<button class="btn sm ${f === 'pdf' ? 'pri' : ''}" onclick="${close ? 'closeModal();' : ''}exportReport('${id}','${f}')">${FMT[f]}</button>`).join('');
V.exports = p => `${pageHead('Exports', 'View any report as a PDF, or download it as PDF, Word or Excel. Every file reflects your latest changes.')}
  ${p.baseline.length ? '' : emptyState('No solicitation loaded yet. Reports will be mostly empty until you load one.')}
  <div class="grid g3" data-tour="exports">${REPORTS.map(r => `<div class="card"><h2>${esc(r.title)}</h2><p class="small muted" style="min-height:3.6em">${esc(r.desc)}</p><div class="row">${fmtButtons(r.id)}</div></div>`).join('')}</div>
  <p class="small muted"><b>View</b> opens the PDF in a preview window where you can download it or open it in a new tab. Word and Excel files are created in your browser and work offline. PDF uses a library from the internet; offline, View shows a print preview and PDF opens the print dialog (choose "Save as PDF").</p>`;

/* =========================================================================
   7. Sample data (fictional agency)
   ========================================================================= */
const SAMPLE_RFP = `SOLICITATION, OFFER AND AWARD
Department of Example Services (DES) - Office of Technology Modernization
Solicitation No. DES-27-R-0042
Enterprise Integration Support Services (EISS)

SECTION B - SUPPLIES OR SERVICES AND PRICES/COSTS
B.1 This is a hybrid Firm-Fixed-Price and Time-and-Materials contract. The period of performance consists of one 12-month base period and four 12-month option periods.
B.2 The Offeror shall price all CLINs in Attachment J-2, Price Schedule, using the labor categories defined in Attachment J-3.

SECTION C - DESCRIPTION/SPECIFICATIONS/PERFORMANCE WORK STATEMENT
C.1 Background. DES operates more than 40 mission applications on a hybrid AWS and on-premises environment and seeks an integrator to modernize and sustain them.
C.2 Scope. The Contractor shall provide enterprise integration, DevSecOps, and operations support for all DES mission applications.
C.3 Tasks
C.3.1 Program Management. The Contractor shall provide a Program Manager as the single point of contact for all contract matters. The Contractor shall deliver a Monthly Status Report no later than the 10th business day of each month. The Contractor shall maintain an Integrated Master Schedule updated biweekly.
C.3.2 Enterprise Integration and API Management. The Contractor shall design, build, and operate an enterprise API gateway supporting at least 200 APIs. The Contractor shall implement automated API security testing within the CI/CD pipeline.
C.3.3 DevSecOps and Cloud Operations. The Contractor shall operate CI/CD pipelines for all in-scope applications. The Contractor shall maintain 99.9 percent availability for production systems. The Contractor shall remediate critical vulnerabilities within 15 calendar days of discovery.
C.3.4 Transition. The Contractor shall complete transition-in within 60 calendar days of award with no disruption to operations. The Contractor shall deliver a Transition-Out Plan 90 days before contract expiration.

SECTION K - REPRESENTATIONS, CERTIFICATIONS, AND OTHER STATEMENTS OF OFFERORS
K.1 The Offeror shall complete all representations and certifications in SAM.gov and shall include a copy of its current SAM registration in Volume IV.
K.2 The Offeror must submit a signed Organizational Conflict of Interest (OCI) certification. Failure to submit the OCI certification will render the proposal unacceptable.

SECTION L - INSTRUCTIONS, CONDITIONS, AND NOTICES TO OFFERORS
L.1 General. Proposals are due no later than January 15, 2027 at 2:00 PM ET. Proposals shall be submitted electronically via the DES Procurement Portal. Questions shall be submitted in writing no later than December 18, 2026. This acquisition is a total small business set-aside under NAICS code 541512.
L.2 Proposal Organization. The proposal shall consist of four volumes: Volume I – Technical, Volume II – Management, Volume III – Past Performance, and Volume IV – Price.
L.2.1 Volume I shall not exceed 30 pages. Volume II shall not exceed 15 pages. Volume III shall not exceed 10 pages. Volume IV has no page limit.
L.3 Format. Text shall be 12-point Times New Roman, single-spaced, with 1-inch margins on all sides. Each page shall include a header with the solicitation number and the Offeror's name. Exhibits and appendices shall count toward page limits.
L.4 Volume I – Technical Instructions.
L.4.1 The Offeror shall describe its technical approach to each task in Section C.3, including methods, tools, and decision points.
L.4.2 The Offeror shall describe its approach to enterprise API management and integration, including security testing.
L.4.3 The Offeror shall describe its DevSecOps approach to maintaining availability and remediating vulnerabilities as appropriate.
L.4.4 The Offeror shall provide a sample Monthly Status Report as an appendix.
L.5 Volume II – Management Instructions.
L.5.1 The Offeror shall provide a staffing plan that identifies key personnel, their roles, qualifications, and availability.
L.5.2 The Offeror shall provide resumes for the Program Manager and Solution Architect, not to exceed two pages each.
L.5.3 The Offeror shall describe its transition-in approach and risk mitigation.
L.6 Volume III – Past Performance Instructions. The Offeror shall submit no more than three past performance references for contracts of similar size and scope performed within the last five years.
L.7 Volume IV – Price Instructions. The Offeror shall complete Attachment J-2 and shall provide a basis of estimate for each labor category and hours proposed.

SECTION M - EVALUATION FACTORS FOR AWARD
M.1 Basis for Award. The Government will award to the Offeror whose proposal represents the best value using a tradeoff process. Technical is more important than Management, which is more important than Past Performance. All non-price factors combined are significantly more important than price.
M.2 Factor 1 – Technical.
M.2.1 Subfactor 1 – Technical Approach. The Government will evaluate the degree to which the Offeror's approach demonstrates a clear understanding of each Section C.3 task and a feasible methodology.
M.2.2 Subfactor 2 – API Management and Integration. The Government will evaluate the Offeror's approach to enterprise API management, including scalability and security testing.
M.2.3 Subfactor 3 – Innovation. The Government will evaluate innovative tools or automation that reduce cost or risk to the Government.
M.3 Factor 2 – Management. The Government will evaluate the staffing plan, the qualifications and availability of key personnel, and the transition-in approach.
M.4 Factor 3 – Past Performance. The Government will evaluate the recency, relevancy, and quality of the Offeror's past performance.
M.5 Factor 4 – Price. The Government will evaluate price for reasonableness and realism. The Government will assess whether the proposed labor mix is consistent with the technical approach.
`;
function sampleAmendmentText(){
  return SAMPLE_RFP
    .replace('Solicitation No. DES-27-R-0042', 'Solicitation No. DES-27-R-0042 Amendment 0001')
    .replace('January 15, 2027 at 2:00 PM ET', 'January 22, 2027 at 2:00 PM ET')
    .replace('Volume I shall not exceed 30 pages', 'Volume I shall not exceed 35 pages')
    .replace('C.3.4 Transition.', 'C.3.5 Section 508 Accessibility. The Contractor shall ensure all delivered applications conform to the Revised Section 508 Standards. The Contractor shall deliver an Accessibility Conformance Report for each major release.\nC.3.4 Transition.')
    .replace(/L\.4\.4 The Offeror shall provide a sample Monthly Status Report as an appendix\.\n/, '')
    .replace('including scalability and security testing.', 'including scalability, API lifecycle governance, and automated security testing.');
}
async function loadDemo(){
  const p = P();
  if(p.baseline.length){ if(!confirm('This proposal already has a solicitation. Create a new proposal for the demo?')) return; await API.call('projects.create', {name: 'Demo — DES EISS'}); }
  const r = await act('docs.ingest', {name: 'DES-27-R-0042_RFP.txt', text: SAMPLE_RFP, kind: 'Base RFP', mode: 'full'});
  if(!r) return;
  await API.call('outline.generate', {});
  const q = P(); const U = n => (D().users.find(u => u.name === n) || {}).id || '';
  const byNum = n => q.outline.find(o => o.num === n) || {};
  q.outline.forEach(n => { if(n.level === 0) n.owner = /price/i.test(n.title) ? U('Jordan Diaz') : U('Pat Rivera'); else n.owner = n.isTask ? U('Alex Kim') : U('Sam Lee'); });
  q.reqs.forEach((x, i) => { x.owner = x.section === 'B' || /price|basis of estimate/i.test(x.text) ? U('Jordan Diaz') : ['C','PWS'].includes(x.section) ? U('Alex Kim') : x.section === 'K' ? U('Pat Rivera') : (i % 3 ? U('Sam Lee') : ''); });
  q.reqs.filter(x => x.section === 'L' && x.type === 'Format').forEach(x => x.status = 'Verified');
  q.reqs.filter(x => x.section === 'C').slice(0, 3).forEach(x => { x.status = 'Addressed'; x.evidence = 'PMO playbook; MSR on-time 36/36 months (CPARS 2024)'; });
  const pm = q.outline.find(o => o.isTask && /C\.3\.1/.test(o.taskRef)), api = q.outline.find(o => o.isTask && /C\.3\.2/.test(o.taskRef)), dev = q.outline.find(o => o.isTask && /C\.3\.3/.test(o.taskRef));
  if(pm) q.drafts[pm.id] = 'The Contractor shall provide a Program Manager as the single point of contact for all contract matters. The Contractor shall deliver a Monthly Status Report no later than the 10th business day of each month. Our proven processes and robust governance ensure success. Reports are prepared by our team and are reviewed by the Program Manager. Risks are tracked and are mitigated as needed.';
  if(api) q.drafts[api.id] = 'Our Solution Architect and two Senior Systems Engineers will stand up the Kong-based enterprise API gateway in the first 45 days, onboarding 60 APIs per quarter to reach 200 by month 10. Every merge request runs automated OWASP API Top 10 tests in the CI/CD pipeline; builds with critical findings are blocked. On a comparable Treasury program we cut API onboarding time from 21 days to 4 days. Our senior, certified architects bring seasoned expertise.';
  if(dev) q.drafts[dev.id] = 'Our DevSecOps lead will operate GitLab CI pipelines for all 40 applications with blue-green deployments, sustaining 99.95% availability over 30 months on a similar DHS program. Critical vulnerabilities are triaged within 24 hours and remediated in an average of 6 days. A 508 Accessibility Specialist reviews each release.';
  const L = n => (q.lcats.find(l => l.name === n) || {}).id;
  if(pm) q.staffing.push({id: uid('s'), task: pm.id, lcat: L('Program Manager'), hours: 1920});
  if(api){ q.staffing.push({id: uid('s'), task: api.id, lcat: L('Systems Engineer'), hours: 3840}); q.staffing.push({id: uid('s'), task: api.id, lcat: L('Junior Developer'), hours: 3840}); q.staffing.push({id: uid('s'), task: api.id, lcat: L('Solution Architect'), hours: 480}); }
  if(dev){ q.staffing.push({id: uid('s'), task: dev.id, lcat: L('Senior Systems Engineer'), hours: 1920}); q.staffing.push({id: uid('s'), task: dev.id, lcat: L('Systems Engineer'), hours: 1920}); }
  q.themes.push({id: uid('t'), title: 'Gateway onboarding acceleration', risk: 'Slow API onboarding delays modernization', proof: '21 → 4 days on a comparable Treasury program', node: api ? api.id : ''});
  q.themes.push({id: uid('t'), title: 'Zero-disruption transition', risk: 'Operational disruption during transition-in', proof: 'Transitioned 3 programs with no Sev-1 incidents', node: ''});
  q.reviews.push({id: uid('rv'), color: 'Pink', node: byNum('1.1').id || q.outline[1].id, finding: 'Weakness', comment: 'Program management section restates the PWS; no methods, tools or decision points. Evaluators will rate this Acceptable at best.', ts: now(), by: U('Morgan Shaw')});
  log(q, 'Demo data loaded', 'Owners, drafts, staffing, themes and a Pink Team finding');
  await API.call('project.touch', {}); location.hash = '#/dashboard'; render(); if(!Tour.on) toast('Demo loaded. Next: Documents → Upload sample Amendment 0001.', 'ok');
}
async function loadSampleAmendment(){ const r = await act('docs.ingest', {name: 'DES-27-R-0042_Amendment_0001.txt', text: sampleAmendmentText(), kind: 'Amendment', mode: 'full'}); if(r){ location.hash = '#/amendments'; toast(`Amendment 0001: ${r.amendment.changes.length} changes, ${r.amendment.actions.length} proposed updates`, 'ok'); } }

/* =========================================================================
   Sample proposal library (fictional federal agencies) — demos and training.
   Dates are computed relative to the day a sample is loaded.
   ========================================================================= */
const dPlus = n => { const d = new Date(); d.setDate(d.getDate() + n); return d.toLocaleDateString('en-US', {month: 'long', day: 'numeric', year: 'numeric'}); };
const FBS_RFP = () => `SOLICITATION, OFFER AND AWARD
Federal Benefits Service (FBS) - Office of the Chief Information Officer
Solicitation No. FBS-27-R-0108
Claims Processing Modernization and Cloud Operations (CPMCO)

SECTION B - SUPPLIES OR SERVICES AND PRICES/COSTS
B.1 This is a hybrid Firm-Fixed-Price and Time-and-Materials contract. The period of performance consists of one 12-month base period and four 12-month option periods.
B.2 The Offeror shall price CLINs 0001 through 0006 in Attachment J-2, Price Schedule, using the labor categories in Attachment J-3.
B.3 Travel shall be priced as a cost-reimbursable CLIN not to exceed $150,000 per year.

SECTION C - DESCRIPTION/SPECIFICATIONS/PERFORMANCE WORK STATEMENT
C.1 Background. FBS processes more than 4 million benefit claims each year on a 30-year-old mainframe claims system. FBS seeks a contractor to modernize claims processing onto a cloud-native platform while keeping current operations stable.
C.2 Scope. The Contractor shall provide program management, application modernization, cloud operations, data migration, accessibility, and transition services for the FBS claims portfolio.
C.3 Tasks
C.3.1 Program Management. The Contractor shall provide a Program Manager with authority to commit contractor resources. The Contractor shall deliver a Program Management Plan within 30 calendar days of award. The Contractor shall deliver a Monthly Status Report no later than the 10th business day of each month. The Contractor shall maintain an Integrated Master Schedule and risk register updated biweekly.
C.3.2 Claims Platform Modernization. The Contractor shall re-engineer the legacy COBOL claims adjudication modules into cloud-native microservices. The Contractor shall deliver working software in increments of no more than 30 calendar days. The Contractor shall achieve at least 80 percent automated unit test coverage for all new code.
C.3.3 Cloud Operations and Security. The Contractor shall operate the claims platform in AWS GovCloud at the FedRAMP High baseline. The Contractor shall maintain 99.9 percent availability for production systems. The Contractor shall support the Government in obtaining and maintaining an Authority to Operate.
C.3.4 Data Migration and Analytics. The Contractor shall migrate 25 years of claims history with zero loss of records. The Contractor shall reconcile migrated data against source systems and deliver a Data Reconciliation Report for each migration wave.
C.3.5 Accessibility and User Experience. The Contractor shall ensure all user interfaces conform to the Revised Section 508 Standards. The Contractor shall conduct usability testing with claims examiners before each major release.
C.3.6 Transition. The Contractor shall complete transition-in within 90 calendar days of award with no disruption to claims processing. The Contractor shall deliver a Transition-Out Plan 120 days before contract expiration.

SECTION K - REPRESENTATIONS, CERTIFICATIONS, AND OTHER STATEMENTS OF OFFERORS
K.1 The Offeror shall complete all representations and certifications in SAM.gov and shall include a copy of its current SAM registration in Volume IV.
K.2 The Offeror must be certified as a service-disabled veteran-owned small business at the time of proposal submission.
K.3 The Offeror must submit a signed Organizational Conflict of Interest (OCI) certification. Failure to submit the OCI certification will render the proposal unacceptable.

SECTION L - INSTRUCTIONS, CONDITIONS, AND NOTICES TO OFFERORS
L.1 General. Proposals are due no later than ${dPlus(48)} at 2:00 PM ET. Proposals shall be submitted electronically via the FBS Acquisition Portal. Questions shall be submitted in writing no later than ${dPlus(-3)}. This acquisition is a service-disabled veteran-owned small business set-aside under NAICS code 541511.
L.2 Proposal Organization. The proposal shall consist of four volumes: Volume I – Technical, Volume II – Management, Volume III – Past Performance, and Volume IV – Price.
L.2.1 Volume I shall not exceed 35 pages. Volume II shall not exceed 20 pages. Volume III shall not exceed 12 pages. Volume IV has no page limit.
L.3 Format. Text shall be 11-point Arial, single-spaced, with 1-inch margins on all sides. Each page shall include a header with the solicitation number and the Offeror's name. Exhibits and appendices shall count toward page limits.
L.4 Volume I – Technical Instructions.
L.4.1 The Offeror shall describe its technical approach to each task in Section C.3, including methods, tools, and decision points.
L.4.2 The Offeror shall describe its modernization methodology, including how it will decompose the legacy system and sequence releases.
L.4.3 The Offeror shall describe its data migration approach, including validation and rollback as necessary.
L.4.4 The Offeror shall provide a draft 12-month release roadmap as an exhibit.
L.5 Volume II – Management Instructions.
L.5.1 The Offeror shall provide a staffing plan that identifies key personnel, their roles, qualifications, and availability.
L.5.2 The Offeror shall provide resumes for the Program Manager, Chief Architect, and Data Migration Lead, not to exceed two pages each.
L.5.3 The Offeror shall describe its transition-in approach and risk mitigation.
L.6 Volume III – Past Performance Instructions. The Offeror shall submit no more than three past performance references for contracts of similar size and scope performed within the last five years.
L.7 Volume IV – Price Instructions. The Offeror shall complete Attachment J-2 and shall provide a basis of estimate for each labor category and hours proposed.

SECTION M - EVALUATION FACTORS FOR AWARD
M.1 Basis for Award. The Government will award to the Offeror whose proposal represents the best value using a tradeoff process. Technical is more important than Management, which is more important than Past Performance. All non-price factors combined are significantly more important than price.
M.2 Factor 1 – Technical.
M.2.1 Subfactor 1 – Technical Approach. The Government will evaluate the Offeror's understanding of each Section C.3 task and the feasibility of its methodology.
M.2.2 Subfactor 2 – Modernization Methodology. The Government will evaluate the soundness of the Offeror's approach to decomposing the legacy system and sequencing releases.
M.2.3 Subfactor 3 – Data Migration. The Government will evaluate the Offeror's approach to migrating and reconciling claims history with zero loss of records.
M.2.4 Subfactor 4 – Accessibility. The Government will evaluate the Offeror's approach to delivering accessible, examiner-centered user interfaces.
M.3 Factor 2 – Management. The Government will evaluate the staffing plan, the qualifications and availability of key personnel, and the transition-in approach.
M.4 Factor 3 – Past Performance. The Government will evaluate the recency, relevancy, and quality of the Offeror's past performance.
M.5 Factor 4 – Price. The Government will evaluate price for reasonableness and realism. The Government will assess whether the proposed labor mix is consistent with the technical approach.
`;
const OGI_RFQ = () => `REQUEST FOR QUOTATION
Office of Grants Integrity (OGI) - Office of Information Security
Solicitation No. OGI-27-Q-0031
Security Operations Center and Zero Trust Support Services (SOC-ZT)

SECTION B - SUPPLIES OR SERVICES AND PRICES/COSTS
B.1 This is a hybrid Labor-Hour and Firm-Fixed-Price order. The period of performance consists of one 12-month base period and two 12-month option periods.
B.2 The Offeror shall price 24x7 SOC operations as a firm-fixed-price monthly CLIN and all other tasks as labor-hour CLINs in Attachment J-2.

SECTION C - DESCRIPTION/SPECIFICATIONS/PERFORMANCE WORK STATEMENT
C.1 Background. OGI oversees $40 billion in annual grant funding and operates 60 systems that hold sensitive applicant data. OGI is implementing a zero trust architecture in line with OMB Memorandum M-22-09.
C.2 Scope. The Contractor shall provide security operations, incident response, vulnerability management, zero trust engineering, threat intelligence, and compliance reporting for all OGI systems.
C.3 Tasks
C.3.1 Security Operations Center. The Contractor shall staff and operate a 24x7x365 Security Operations Center. The Contractor shall triage high-severity alerts within 15 minutes. The Contractor shall maintain and tune SIEM detection rules monthly.
C.3.2 Incident Response. The Contractor shall contain confirmed incidents within 4 hours. The Contractor shall report major incidents to CISA within 1 hour of determination. The Contractor shall deliver an after-action report within 5 business days of each major incident.
C.3.3 Vulnerability Management and Continuous Monitoring. The Contractor shall scan all assets weekly and remediate critical vulnerabilities within 15 calendar days. The Contractor shall integrate vulnerability findings with the Continuous Diagnostics and Mitigation dashboard.
C.3.4 Zero Trust Engineering. The Contractor shall implement phishing-resistant multi-factor authentication for all users. The Contractor shall implement network micro-segmentation for high-value assets. The Contractor shall deliver a Zero Trust Implementation Roadmap within 60 calendar days of award.
C.3.5 Cyber Threat Intelligence. The Contractor shall deliver a weekly threat intelligence briefing tailored to grant-fraud and nation-state threats.
C.3.6 Reporting and Compliance. The Contractor shall deliver quarterly FISMA metrics and support annual independent assessments.

SECTION K - REPRESENTATIONS, CERTIFICATIONS, AND OTHER STATEMENTS OF OFFERORS
K.1 The Offeror shall complete all representations and certifications in SAM.gov.
K.2 Key personnel must hold an active Top Secret clearance at the time of quotation submission. Quotations without cleared key personnel will not be evaluated.

SECTION L - INSTRUCTIONS, CONDITIONS, AND NOTICES TO OFFERORS
L.1 General. Quotations are due no later than ${dPlus(6)} at 11:00 AM ET. Quotations shall be submitted electronically via the OGI Procurement Portal. Questions shall be submitted in writing no later than ${dPlus(-20)}. This acquisition is conducted using full and open competition under NAICS code 541519.
L.2 Quotation Organization. The quotation shall consist of four volumes: Volume I – Technical, Volume II – Management, Volume III – Past Performance, and Volume IV – Price.
L.2.1 Volume I shall not exceed 25 pages. Volume II shall not exceed 10 pages. Volume III shall not exceed 8 pages. Volume IV has no page limit.
L.3 Format. Text shall be 12-point Calibri, single-spaced, with 1-inch margins on all sides. Each page shall include a header with the solicitation number and the Offeror's name. Exhibits and appendices shall count toward page limits.
L.4 Volume I – Technical Instructions.
L.4.1 The Offeror shall describe its approach to 24x7 SOC operations and incident response, including staffing by shift.
L.4.2 The Offeror shall describe its zero trust engineering approach, including sequencing against the OMB M-22-09 pillars.
L.4.3 The Offeror shall describe its vulnerability management and continuous monitoring approach.
L.5 Volume II – Management Instructions.
L.5.1 The Offeror shall provide a staffing plan with key personnel, clearances, qualifications, and availability.
L.5.2 The Offeror shall describe its transition-in approach, including how it will assume SOC operations without a coverage gap.
L.6 Volume III – Past Performance Instructions. The Offeror shall submit no more than three past performance references for cybersecurity operations contracts performed within the last three years.
L.7 Volume IV – Price Instructions. The Offeror shall complete Attachment J-2 and shall provide a basis of estimate for each labor category.

SECTION M - EVALUATION FACTORS FOR AWARD
M.1 Basis for Award. The Government will award to the Offeror whose quotation represents the best value using a tradeoff process. Technical is more important than Management and Past Performance combined. All non-price factors combined are more important than price.
M.2 Factor 1 – Technical.
M.2.1 Subfactor 1 – SOC Operations and Incident Response. The Government will evaluate the Offeror's approach to continuous monitoring, alert triage, and incident containment.
M.2.2 Subfactor 2 – Zero Trust Engineering. The Government will evaluate the feasibility of the Offeror's zero trust roadmap and its alignment to the OMB M-22-09 pillars.
M.2.3 Subfactor 3 – Vulnerability Management. The Government will evaluate the Offeror's approach to vulnerability scanning, prioritization, and remediation.
M.3 Factor 2 – Management. The Government will evaluate the staffing plan, cleared key personnel, and transition approach.
M.4 Factor 3 – Past Performance. The Government will evaluate the recency, relevancy, and quality of the Offeror's past performance.
M.5 Factor 4 – Price. The Government will evaluate price for reasonableness. The Government will assess whether shift staffing is sufficient for 24x7 coverage.
`;
function sampleKit(q){
  const h = {
    U: n => (D().users.find(u => u.name === n) || {}).id || '',
    task: ref => q.outline.find(o => o.isTask && o.taskRef === ref),
    m: ref => q.outline.find(o => o.mParaRef === ref),
    vol: n => q.outline.find(o => o.level === 0 && String(o.volume) === n),
    L: n => (q.lcats.find(l => l.name === n) || {}).id,
    ago: d => new Date(Date.now() - d * 864e5).toISOString(),
    reqs: (secs, re) => q.reqs.filter(r => r.active && (!secs || secs.includes(r.section)) && (!re || re.test(r.paraRef + ' ' + r.text))),
    draft: (node, text) => { if(node) q.drafts[node.id] = text.trim().split('\n').map(l => l.trim()).join('\n'); },
    staff: (node, lcat, hours) => { if(node && h.L(lcat)) q.staffing.push({id: uid('s'), task: node.id, lcat: h.L(lcat), hours}); },
    status: (list, st, ev) => list.forEach(r => { r.status = st; if(ev) r.evidence = ev; }),
    review: (color, node, finding, comment, who, days) => { if(node) q.reviews.unshift({id: uid('rv'), color, node: node.id, finding, comment, ts: h.ago(days), by: h.U(who)}); },
    qa: (question, answer, affects, days) => q.qa.push({id: uid('q'), question, answer, status: answer ? 'Answered' : 'Submitted', affects, ts: h.ago(days), by: h.U('Pat Rivera')}),
    theme: (title, risk, proof, node) => q.themes.push({id: uid('t'), title, risk, proof, node: node ? node.id : ''}),
    ownAll: map => q.reqs.filter(r => r.active).forEach(r => { r.owner = h.U(map(r)); })
  };
  return h;
}
function setupFBS(q){
  const h = sampleKit(q);
  q.created = h.ago(24);
  q.lcats.push({id: uid('l'), name: 'Data Engineer', level: 'Mid', rate: 68}, {id: uid('l'), name: 'Cloud Security Engineer', level: 'Senior', rate: 92});
  q.outline.forEach(n => { n.owner = h.U(n.level === 0 ? (/price/i.test(n.title) ? 'Jordan Diaz' : n.volume === 'I' ? 'Sam Lee' : 'Pat Rivera') : n.isTask ? 'Alex Kim' : n.volume === 'I' ? 'Sam Lee' : 'Pat Rivera'); });
  h.ownAll(r => r.section === 'B' || /price|basis of estimate/i.test(r.text) ? 'Jordan Diaz' : ['C','PWS'].includes(r.section) ? 'Alex Kim' : r.section === 'K' ? 'Pat Rivera' : r.section === 'M' || /Volume I\b|technical|modernization|migration/i.test(r.text) ? 'Sam Lee' : 'Pat Rivera');
  h.reqs(['L'], /point|margin|header|exceed|count toward/i).forEach(r => r.status = 'Verified');
  h.status(h.reqs(['K'], /SAM|veteran/), 'Addressed', 'SAM registration current; VetCert certification on file');
  h.status(h.reqs(['C'], /^C\.3\.1/), 'Addressed', 'PMP template from VA claims program; MSR delivered on time 48/48 months');
  h.status(h.reqs(['C'], /^C\.3\.2/), 'Addressed', 'Strangler-fig pattern used on two benefits systems; 84% unit coverage');
  h.status(h.reqs(['C'], /^C\.3\.3/), 'Drafted');
  h.status(h.reqs(['C'], /^C\.3\.4/), 'Drafted');
  h.status(h.reqs(['M'], /M\.2\.[12]/), 'Addressed');
  const t1 = h.task('C.3.1'), t2 = h.task('C.3.2'), t3 = h.task('C.3.3'), t4 = h.task('C.3.4'), t5 = h.task('C.3.5');
  h.draft(h.m('M.2.1'), `Our team understands that FBS must modernize a 30-year-old claims system without slowing the 4 million claims examiners process each year. Our approach keeps today's mainframe stable while we move adjudication to cloud-native services one capability at a time.
  We organize the work in four integrated tracks: program management, platform modernization, cloud operations, and data migration. Each track has a named lead, shared release gates, and a single Integrated Master Schedule.`);
  h.draft(t1, `Our Program Manager, a certified PMP with 14 years of federal benefits experience, has authority to commit company resources without corporate approval. We deliver the Program Management Plan in 21 days, nine days ahead of the requirement, using the plan we built for a comparable claims program.
  We publish the Monthly Status Report by the 8th business day and update the Integrated Master Schedule and risk register every two weeks in a shared workspace. On our last benefits contract we delivered 48 of 48 monthly reports on time and closed 92% of risks before they became issues.`);
  h.draft(t2, `Our Solution Architect leads a strangler-fig modernization: we wrap the COBOL adjudication modules with APIs, then replace them service by service while both systems run in parallel. Each 3-week increment ends with a production-ready release and a demo to claims examiners.
  We enforce 85% automated unit test coverage in the pipeline, above the 80% requirement, and block merges that fall below it. On a comparable benefits system we retired 11 of 14 legacy modules in 18 months with zero unplanned claims downtime. Our senior architects and certified, expert engineers make every design decision.`);
  h.draft(t3, `Our Cloud Security Engineer operates the platform in AWS GovCloud at the FedRAMP High baseline using infrastructure as code, so every environment is reproducible and auditable. We monitor availability against a 99.95% internal target.
  We support the Authority to Operate with a continuously updated System Security Plan, monthly POA&M reviews, and evidence collected automatically from the pipeline.`);
  h.draft(t4, `The Contractor shall migrate 25 years of claims history with zero loss of records. The Contractor shall reconcile migrated data against source systems and deliver a Data Reconciliation Report for each migration wave. Our proven processes and robust tools ensure success. Data is validated and errors are corrected by the team as they are found.`);
  h.draft(h.m('M.2.2'), `We decompose the legacy system by business capability, not by code module, so each release delivers something examiners can use. We sequence releases by risk and value: intake and eligibility first, then adjudication rules, then payments, which has the most downstream dependencies.
  Our senior architects and expert engineers bring seasoned, certified modernization experience to every release decision.`);
  h.draft(h.m('M.3'), `Our staffing plan assigns a named lead to each PWS task. Key personnel are the Program Manager, Chief Architect and Data Migration Lead; all three are committed full time from day one. We transition in over 90 days in three phases (shadow, parallel, lead), with no change to claims processing.`);
  h.reqs(['M'], /^M\.2\.4/).forEach(r => { r.lRef = ''; });
  h.staff(t1, 'Program Manager', 1920); h.staff(t1, 'Business Analyst', 960);
  h.staff(t2, 'Solution Architect', 960); h.staff(t2, 'Systems Engineer', 3840); h.staff(t2, 'Junior Developer', 5760); h.staff(t2, 'QA/Test Analyst', 1920);
  h.staff(t3, 'Cloud Security Engineer', 1920); h.staff(t3, 'Systems Engineer', 1920);
  h.staff(t4, 'Data Engineer', 3840);
  h.staff(t5, '508 Accessibility Specialist', 960);
  q.rates = {...q.rates, fringe: 31, oh: 18, ga: 9, fee: 8, esc: 3, optYears: 4};
  h.theme('Strangler-fig modernization with zero claims downtime', 'A big-bang cutover could stop claims processing', 'Retired 11 of 14 legacy modules in 18 months with zero unplanned downtime', h.m('M.2.2'));
  h.theme('FedRAMP High operations on day one', 'ATO delays could hold up releases', 'Operated 3 FedRAMP High systems; ATO evidence automated from the pipeline', t3);
  h.theme('Examiner-centered design', 'New screens that slow examiners hurt claim backlogs', 'Usability testing cut task time 22% on a comparable system', null);
  h.review('Pink', t4, 'Weakness', 'Data migration section repeats the PWS word for word and offers no method, tools or validation approach. Evaluators will rate this Acceptable at best.', 'Morgan Shaw', 9);
  h.review('Pink', t2, 'Significant Strength', 'Strangler-fig approach with parallel run and a measurable track record. Keep the 11-of-14 metric prominent.', 'Morgan Shaw', 9);
  h.review('Red', h.m('M.2.2'), 'Risk', 'Methodology claims senior and expert staff, but the price volume is heavy on junior developers. Expect a realism concern.', 'Morgan Shaw', 2);
  h.review('Red', h.m('M.2.4') || h.vol('I'), 'Deficiency', 'Nothing addresses Subfactor 4 (Accessibility) yet. Section L has no instruction for it, so confirm with the CO where it belongs and draft it.', 'Pat Rivera', 2);
  h.qa('Can the 12-month release roadmap exhibit be submitted on 11x17 paper?', 'No. All pages must be 8.5x11. Amendment 0001 also changes the roadmap to 18 months.', 'L.4.4', 14);
  h.qa('Is Volume II limited to 20 pages including resumes?', 'Resumes are excluded. Amendment 0001 raises the Volume II limit to 25 pages.', 'L.2.1, L.5.2', 14);
  h.qa('Section M.2.4 evaluates accessibility, but Section L has no matching instruction. Where should offerors address it?', '', 'M.2.4', 4);
  mail(q, h.U('Alex Kim'), `[${q.name}] Pink Team: data migration needs a rewrite`, 'Morgan Shaw rated C.3.4 a Weakness. See Color Reviews.');
  mail(q, h.U('Jordan Diaz'), `[${q.name}] Red Team realism risk`, 'Senior claims in the methodology are not reflected in the labor mix.');
  log(q, 'Sample loaded', 'FBS claims modernization — Red Team stage');
}
function setupOGI(q){
  const h = sampleKit(q);
  q.created = h.ago(40);
  q.lcats = [['Program Manager','Principal',118],['Zero Trust Architect','Principal',128],['Incident Responder','Senior',98],['Threat Intelligence Analyst','Senior',92],['SOC Analyst Tier 2','Mid',74],['SOC Analyst Tier 1','Junior',56],['Vulnerability Analyst','Mid',78],['Compliance Analyst','Mid',70]].map(([name, level, rate]) => ({id: uid('l'), name, level, rate}));
  q.outline.forEach(n => { n.owner = h.U(n.level === 0 ? (/price/i.test(n.title) ? 'Jordan Diaz' : 'Pat Rivera') : n.isTask ? 'Alex Kim' : 'Sam Lee'); });
  h.ownAll(r => r.section === 'B' || /price|basis of estimate/i.test(r.text) ? 'Jordan Diaz' : ['C','PWS'].includes(r.section) ? 'Alex Kim' : r.section === 'K' ? 'Pat Rivera' : 'Sam Lee');
  h.status(q.reqs.filter(r => r.active), 'Verified', 'Gold Team verified');
  h.status(h.reqs(['C'], /^C\.3\.5/), 'Addressed', 'Weekly brief sample in appendix B');
  h.status(h.reqs(['M'], /M\.5/), 'Addressed');
  h.status(h.reqs(['L'], /^L\.7/), 'Drafted');
  const T = ref => h.task(ref);
  h.draft(h.m('M.2.1'), `Our SOC protects OGI's grant systems around the clock with a follow-the-sun model staffed from two cleared facilities. We combine SIEM analytics with automated playbooks so analysts spend their time on real threats, not noise.`);
  h.draft(T('C.3.1'), `We staff the SOC 24x7x365 with three shifts of two SOC Analyst Tier 1 staff and one SOC Analyst Tier 2 lead, backed by an on-call Incident Responder. Automated enrichment triages 70% of alerts before a person sees them.
  We acknowledge high-severity alerts in a median of 6 minutes, well inside the 15-minute requirement, and review every SIEM detection rule monthly with the Threat Intelligence Analyst. On a comparable civilian agency SOC we cut false positives 41% in the first quarter.`);
  h.draft(T('C.3.2'), `Our Incident Responders contain confirmed incidents in a median of 2.5 hours using pre-approved containment playbooks for the 12 most common attack patterns. We notify CISA within 45 minutes of a major-incident determination through a scripted reporting workflow.
  Each major incident closes with an after-action report in 3 business days that tracks lessons learned to completion.`);
  h.draft(T('C.3.3'), `Our Vulnerability Analysts scan every asset weekly with authenticated scans and prioritize findings by exploitability and asset value, not CVSS alone. We remediate critical vulnerabilities in an average of 9 days and feed every finding to the CDM dashboard through its API.`);
  h.draft(T('C.3.4'), `Our Zero Trust Architect sequences work across the five M-22-09 pillars, starting with identity because phishing-resistant MFA closes the most common attack path. We roll out FIDO2 authenticators to all 2,100 users in 120 days and micro-segment the 9 high-value assets first.
  We deliver the Zero Trust Implementation Roadmap in 45 days, 15 days early, with measurable milestones for each pillar.`);
  h.draft(T('C.3.5'), `Our Threat Intelligence Analyst publishes a weekly briefing that maps grant-fraud schemes and nation-state campaigns to OGI's own systems, with recommended detections the SOC adds that week.`);
  h.draft(T('C.3.6'), `Our Compliance Analyst produces quarterly FISMA metrics directly from SOC and CDM data, and prepares evidence packages so annual independent assessments finish on schedule. We supported 6 clean FISMA audits in the past 3 years.`);
  h.draft(h.m('M.2.2'), `Our zero trust roadmap is feasible because it reuses OGI's existing identity provider and CDM tooling. Each pillar has an owner, a 30-60-90 day milestone and a measurable exit criterion that OGI can verify.`);
  h.draft(h.m('M.2.3'), `We reduce exposure, not just finding counts: we track mean time to remediate by asset criticality and report it monthly. Our current civilian SOC reduced critical exposure windows 58% in one year.`);
  h.draft(h.vol('I'), `Volume I describes how our cleared team will run OGI's SOC, respond to incidents, manage vulnerabilities and deliver zero trust, organized to match Section M.`);
  h.draft(h.vol('II'), `Volume II presents our staffing plan, cleared key personnel and a transition approach with no SOC coverage gap.`);
  h.draft(h.vol('III'), `Volume III provides three recent, relevant cybersecurity operations references.`);
  h.draft(h.vol('IV'), `Volume IV contains the completed Attachment J-2, a basis of estimate for each labor category, and SAM.gov representations and certifications.`);
  h.draft(h.m('M.3'), `Our cleared team is ready on day one. Our three key personnel (Program Manager, Zero Trust Architect and Incident Response Lead) hold active Top Secret clearances and are committed full time. We assume SOC operations with a 30-day overlap so there is no coverage gap at cutover.`);
  h.draft(h.m('M.4'), `Three cybersecurity operations references from the past three years, each a 24x7 SOC for a civilian agency, all rated Exceptional or Very Good in CPARS.`);
  h.draft(h.m('M.5'), `Our price reflects 9 analyst seats per day across three shifts plus surge capacity, consistent with the staffing described in Volume I.`);
  h.staff(T('C.3.1'), 'SOC Analyst Tier 1', 17520); h.staff(T('C.3.1'), 'SOC Analyst Tier 2', 8760);
  h.staff(T('C.3.2'), 'Incident Responder', 3840);
  h.staff(T('C.3.3'), 'Vulnerability Analyst', 3840);
  h.staff(T('C.3.4'), 'Zero Trust Architect', 1920); h.staff(T('C.3.4'), 'SOC Analyst Tier 2', 960);
  h.staff(T('C.3.5'), 'Threat Intelligence Analyst', 1920);
  h.staff(T('C.3.6'), 'Compliance Analyst', 1920); h.staff(T('C.3.6'), 'Program Manager', 1920);
  q.rates = {...q.rates, fringe: 29, oh: 22, ga: 10, fee: 7, esc: 3, optYears: 2};
  h.theme('Median 6-minute alert acknowledgment', 'Slow triage lets intrusions spread', 'Median 6 minutes across 14 months on a civilian agency SOC', T('C.3.1'));
  h.theme('Phishing-resistant MFA in 120 days', 'Credential theft is the top attack path', 'FIDO2 rollout to 2,100 users in 120 days on a comparable agency', T('C.3.4'));
  h.theme('Cleared team ready on day one', 'Clearance delays could leave the SOC understaffed', 'All key personnel and 80% of analysts hold active TS clearances', h.m('M.3'));
  h.review('Pink', T('C.3.1'), 'Strength', 'Shift model and automated triage are clear and measurable.', 'Morgan Shaw', 21);
  h.review('Red', T('C.3.4'), 'Significant Strength', 'Pillar sequencing tied to M-22-09 with early roadmap delivery. Strong discriminator.', 'Morgan Shaw', 10);
  h.review('Red', h.m('M.5'), 'Weakness', 'Price narrative was thin. Resolved: added seat math (9 analysts per day) consistent with Volume I.', 'Morgan Shaw', 10);
  h.review('Gold', h.vol('I'), 'Strength', 'Volume I is compliant, within page limits, and every Section M subfactor has a clear home. Approved for production.', 'Pat Rivera', 1);
  h.review('Gold', T('C.3.5'), 'Risk', 'Weekly brief sample is referenced but the appendix is not final. Confirm it counts toward the page limit.', 'Pat Rivera', 1);
  h.qa('Must all SOC analysts hold Top Secret clearances, or only key personnel?', 'Only key personnel at submission. Analysts need a favorable Tier 2 investigation within 90 days of start.', 'K.2', 30);
  h.qa('May the Zero Trust Roadmap be delivered as a slide deck?', 'Yes, with a narrative summary of no more than 10 pages.', 'C.3.4', 30);
  h.qa('Is the 4-hour containment requirement measured from detection or from confirmation?', 'From confirmation of an incident.', 'C.3.2', 30);
  h.qa('Will the Government extend the due date to allow time for the new insider-threat requirement?', 'Yes. Amendment 0001 extends the due date by one week.', 'L.1', 22);
  log(q, 'Sample loaded', 'OGI SOC and Zero Trust RFQ — Gold Team stage');
}
const SAMPLES = [
  {id: 'des', name: 'Demo — DES Enterprise Integration (EISS)', agency: 'Department of Example Services', type: 'RFP · hybrid FFP/T&M · small business set-aside', stage: 'Early writing', desc: 'The short demo used by the guided tour: a few drafts, starter pricing and one Pink Team finding. Upload its sample amendment yourself.',
    exercises: ['Upload Amendment 0001 from Documents and apply it.', 'Fix the G1 and G3 flags in the program management draft.', 'Assign the unassigned matrix rows.']},
  {id: 'fbs', name: 'FBS Claims Modernization (CPMCO)', agency: 'Federal Benefits Service', type: 'RFP · hybrid FFP/T&M · SDVOSB set-aside · 5 years', stage: 'Red Team in progress', file: 'FBS-27-R-0108_RFP.txt', rfp: FBS_RFP,
    desc: 'A large application-modernization pursuit midway through writing: two amendments (one applied, one waiting for review), partial drafts, a realism problem and a Section M subfactor with no Section L instruction.',
    amendments: [
      {file: 'FBS-27-R-0108_Amendment_0001.txt', apply: true, ack: true, text: t => t.replace('Solicitation No. FBS-27-R-0108', 'Solicitation No. FBS-27-R-0108 Amendment 0001').replace(dPlus(48), dPlus(55)).replace('Volume II shall not exceed 20 pages', 'Volume II shall not exceed 25 pages').replace('a draft 12-month release roadmap', 'a draft 18-month release roadmap').replace('The Contractor shall support the Government in obtaining and maintaining an Authority to Operate.', 'The Contractor shall support the Government in obtaining and maintaining an Authority to Operate. The Contractor shall implement continuous monitoring in accordance with the FBS Information Security Continuous Monitoring strategy.')},
      {file: 'FBS-27-R-0108_Amendment_0002.txt', apply: false, text: t => t.replace('Amendment 0001', 'Amendment 0002').replace('Technical is more important than Management, which is more important than Past Performance.', 'Technical is more important than Management, which is equal in importance to Past Performance.').replace('the Program Manager, Chief Architect, and Data Migration Lead', 'the Program Manager, Chief Architect, Data Migration Lead, and Cloud Security Lead').replace('L.4.4 The Offeror shall provide a draft 18-month release roadmap as an exhibit.', 'L.4.4 The Offeror shall provide a draft 18-month release roadmap as an exhibit.\nL.4.5 The Offeror shall describe its approach to accessibility, including Section 508 conformance testing and usability testing with claims examiners.')}
    ], setup: setupFBS,
    exercises: ['Review Amendment 0002 on the Amendments page: what changed in Section M, and which rows need new owners?', 'Rewrite the data migration draft (1.x C.3.4) to clear the G1 and G3 flags the Pink Team found.', 'Resolve the Red Team realism risk: rebalance senior hours in Pricing or soften the claims in the methodology.', 'Find the Section M subfactor with no home and no Section L instruction, then draft it.', 'Place the floating "Examiner-centered design" theme in an evaluated section.']},
  {id: 'ogi', name: 'OGI SOC & Zero Trust (SOC-ZT)', agency: 'Office of Grants Integrity', type: 'RFQ · hybrid LH/FFP · full and open · 3 years', stage: 'Gold Team, nearly final', file: 'OGI-27-Q-0031_RFQ.txt', rfp: OGI_RFQ,
    desc: 'A cybersecurity operations quote days from submission: amendment applied and acknowledged, every section drafted with proof points, staffing priced by shift, Q&A answered and Gold Team findings recorded.',
    amendments: [
      {file: 'OGI-27-Q-0031_Amendment_0001.txt', apply: true, ack: true, text: t => t.replace('Solicitation No. OGI-27-Q-0031', 'Solicitation No. OGI-27-Q-0031 Amendment 0001').replace(dPlus(6), dPlus(13)).replace('Volume II shall not exceed 10 pages', 'Volume II shall not exceed 12 pages').replace('The Contractor shall maintain and tune SIEM detection rules monthly.', 'The Contractor shall maintain and tune SIEM detection rules monthly. The Contractor shall provide a dedicated insider-threat analyst during business hours.')}
    ], setup: setupOGI,
    exercises: ['Run the final pre-flight: open the Dashboard and confirm every disqualifier is green.', 'Clear the last open items (the Gold Team risk on C.3.5 and the drafted price instruction).', 'Export the submission compliance matrix and the full proposal package (Exports page).', 'Find where the amendment\'s new insider-threat requirement is answered, and add it if it is not.']}
];
async function loadSampleProposal(id){
  if(id === 'des') return loadDemo();
  const S = SAMPLES.find(s => s.id === id); if(!S) return;
  if(!can('ingest')){ toast('Only an Admin or Proposal Manager can load sample proposals.', 'bad'); return; }
  if(D().projects.some(p => p.name === S.name) && !confirm(`"${S.name}" is already loaded. Load another copy?`)) return;
  try {
    toast('Loading ' + S.name + '…');
    await API.call('projects.create', {name: S.name});
    let text = S.rfp();
    await API.call('docs.ingest', {name: S.file, text, kind: 'Base RFP', mode: 'full'});
    await API.call('outline.generate', {});
    for(const a of S.amendments){
      text = a.text(text);
      const r = await API.call('docs.ingest', {name: a.file, text, kind: 'Amendment', mode: 'full'});
      if(a.apply){ await API.call('amend.apply', {id: r.amendment.id, selected: r.amendment.actions.map(x => x.id)}); if(a.ack) await API.call('amend.ack', {id: r.amendment.id, ack: true}); }
    }
    S.setup(P());
    await API.call('project.touch', {});
    location.hash = '#/dashboard'; render();
    if(!Tour.on) toast(`${S.name} loaded (${S.stage}). See Help → Training samples for exercises.`, 'ok');
  } catch(e){ toast('Could not load the sample: ' + e.message, 'bad'); console.error(e); render(); }
}
const sampleCards = (withExercises) => `<div class="grid g3" style="align-items:stretch">${SAMPLES.map(S => `<div class="card" style="display:flex;flex-direction:column"><div class="row sb" style="align-items:center"><span class="chip ${S.id === 'ogi' ? 'ok' : S.id === 'fbs' ? 'warn' : ''}">${esc(S.stage)}</span></div>
  <h2 style="margin-top:8px">${esc(S.name)}</h2><p class="small muted" style="margin:0 0 6px">${esc(S.agency)} · ${esc(S.type)}</p><p class="small">${esc(S.desc)}</p>
  ${withExercises ? `<details style="margin-bottom:12px"><summary class="small"><b>Training exercises (${S.exercises.length})</b></summary><ol class="small">${S.exercises.map(x => `<li>${esc(x)}</li>`).join('')}</ol></details>` : ''}
  ${can('ingest') ? `<button class="btn pri sm" style="margin-top:auto;align-self:flex-start" onclick="loadSampleProposal('${S.id}')">Load this sample</button>` : '<p class="small muted">Ask an Admin or Proposal Manager to load samples.</p>'}</div>`).join('')}</div>
  <p class="small muted">Sample agencies, solicitations and people are fictional. Each sample loads as its own proposal; switch between them with the proposal picker in the header. Dates are set relative to today.</p>`;

/* =========================================================================
   8. Boot
   ========================================================================= */
(async () => {
  try { await Store.load(); }
  catch(e){ $('#root').innerHTML = `<div class="login"><h1>Can't reach the server</h1><p class="sub">${esc(e.message)}</p></div>`; return; }
  render();
})();
</script>
</body>
</html>

HTML;

main($HTML);
