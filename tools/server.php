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
