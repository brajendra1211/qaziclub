<?php
/**
 * QAZI CLUB CRM — admin panel (front controller). Served via public_html/crm/index.php.
 * Session login (username + password), CSRF on every POST, lockout on failed logins.
 */

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/spam.php';
require __DIR__ . '/../lib/mail.php';

// ---------------------------------------------------------------- headers
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, max-age=0');

// ---------------------------------------------------------------- session
$sessDir = CRM_ROOT . '/sessions';
if (!is_dir($sessDir)) {
    @mkdir($sessDir, 0700, true);
}
ini_set('session.save_path', $sessDir);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', '43200');
ini_set('session.gc_probability', '1');
ini_set('session.gc_divisor', '50');
session_name('QZCRM');
session_set_cookie_params(['lifetime' => 0, 'path' => '/crm/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

const IDLE_TIMEOUT = 3600;      // 1 hour without activity
const ABSOLUTE_TIMEOUT = 43200; // 12 hours max session

// ---------------------------------------------------------------- helpers
function q(string $k, string $def = ''): string
{
    $v = $_GET[$k] ?? $def;
    return is_string($v) ? trim($v) : $def;
}
function pv(string $k, string $def = ''): string
{
    $v = $_POST[$k] ?? $def;
    return is_string($v) ? trim($v) : $def;
}
function url(array $params): string
{
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null && $v !== false);
    return './' . ($params ? '?' . http_build_query($params) : '');
}
function redirect(string $to): never
{
    if (!preg_match('~^\./(\?.*)?$~', $to)) {
        $to = './';
    }
    header('Location: ' . $to, true, 303);
    exit;
}
function back_url(): string
{
    $b = pv('back');
    return preg_match('~^\./(\?[^\r\n]*)?$~', $b) ? $b : './';
}
function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = [$type, $msg];
}
function take_flash(): string
{
    $out = '';
    foreach ($_SESSION['flash'] ?? [] as [$t, $m]) {
        $out .= '<div class="flash flash-' . h($t) . '" role="status">' . h($m) . '<button type="button" class="flash-x" aria-label="Dismiss">×</button></div>';
    }
    unset($_SESSION['flash']);
    return $out;
}
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}
function csrf_check(): void
{
    $t = (string)($_POST['csrf'] ?? '');
    if ($t === '' || !hash_equals(csrf_token(), $t)) {
        http_response_code(400);
        exit('Security token expired. Please go back, refresh the page and try again.');
    }
}
function uah(): string
{
    return hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
}
function pw_version(int $uid): string
{
    return setting('pwv_' . $uid) ?: '1';
}
function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $t = time();
    $expired = ($t - (int)($_SESSION['last'] ?? 0)) > IDLE_TIMEOUT
        || ($t - (int)($_SESSION['born'] ?? 0)) > ABSOLUTE_TIMEOUT
        || !hash_equals((string)($_SESSION['uah'] ?? ''), uah());
    if (!$expired) {
        $st = db()->prepare('SELECT id, username, last_login_at, last_login_ip, role, display_name, phone, twofa, is_active FROM users WHERE id = :id');
        $st->execute([':id' => (int)$_SESSION['uid']]);
        $u = $st->fetch();
        if ($u && (int)$u['is_active'] === 1 && hash_equals(pw_version((int)$u['id']), (string)($_SESSION['pwv'] ?? ''))) {
            $_SESSION['last'] = $t;
            return $u;
        }
    }
    $_SESSION = [];
    session_regenerate_id(true);
    flash('info', 'Your session ended. Please log in again.');
    return null;
}
function pw_algo()
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}
function login_lock_seconds(string $ip, string $username): int
{
    $since = date('Y-m-d H:i:s', time() - 900);
    $st = db()->prepare("SELECT COUNT(*) c, MAX(created_at) m FROM login_attempts
        WHERE ip = :ip AND success = 0 AND created_at >= :s
          AND id > (SELECT COALESCE(MAX(id), 0) FROM login_attempts WHERE ip = :ip2 AND success = 1)");
    $st->execute([':ip' => $ip, ':ip2' => $ip, ':s' => $since]);
    $r = $st->fetch();
    if ((int)$r['c'] >= 5) {
        return max(1, 900 - (time() - strtotime((string)$r['m'])));
    }
    $st = db()->prepare('SELECT COUNT(*) c, MAX(created_at) m FROM login_attempts WHERE username = :u AND success = 0 AND created_at >= :s');
    $st->execute([':u' => $username, ':s' => $since]);
    $r = $st->fetch();
    if ((int)$r['c'] >= 15) {
        return max(1, 900 - (time() - strtotime((string)$r['m'])));
    }
    return 0;
}
function status_pill(string $s): string
{
    return '<span class="pill st-' . h($s) . '">' . h(LEAD_STATUSES[$s] ?? ucfirst($s)) . '</span>';
}
function priority_pill(string $p): string
{
    if ($p === '' || $p === 'normal') {
        return '';
    }
    return '<span class="pill pr-' . h($p) . '">' . h(PRIORITIES[$p] ?? $p) . '</span>';
}
function fmt_dt(?string $d): string
{
    if (!$d) {
        return '—';
    }
    $t = strtotime($d);
    return $t ? date('d M Y, h:i A', $t) : h($d);
}
function fmt_d(?string $d): string
{
    if (!$d) {
        return '—';
    }
    $t = strtotime($d);
    return $t ? date('d M Y', $t) : h($d);
}
function ago(?string $d): string
{
    $t = $d ? strtotime($d) : false;
    if (!$t) {
        return '';
    }
    $s = time() - $t;
    if ($s < 60) return 'just now';
    if ($s < 3600) return floor($s / 60) . 'm ago';
    if ($s < 86400) return floor($s / 3600) . 'h ago';
    if ($s < 86400 * 30) return floor($s / 86400) . 'd ago';
    return date('d M Y', $t);
}
function inr($v): string
{
    $v = (float)$v;
    return $v > 0 ? '₹' . number_format($v, 0, '.', ',') : '—';
}
function select_opts(array $opts, string $cur, string $blank = ''): string
{
    $o = $blank !== '' ? '<option value="">' . h($blank) . '</option>' : '';
    foreach ($opts as $k => $v) {
        $o .= '<option value="' . h($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . h($v) . '</option>';
    }
    return $o;
}
function scalar(string $sql, array $p = [])
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
}
function rows(string $sql, array $p = []): array
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}
function today(): string
{
    return date('Y-m-d');
}

// ---------------------------------------------------------------- lead query builder
function lead_filters_from_get(): array
{
    return [
        'view' => q('view', 'inbox'), 'q' => q('q'), 'status' => q('status'), 'category' => q('category'),
        'priority' => q('priority'), 'from' => q('from'), 'to' => q('to'), 'suspect' => q('suspect'),
        'sort' => q('sort'), 'per' => q('per'), 'temp' => q('temp'),
    ];
}
function lead_where(array $f): array
{
    $w = [];
    $p = [];
    switch ($f['view'] ?? 'inbox') {
        case 'spam':      $w[] = "is_deleted = 0 AND status = 'spam'"; break;
        case 'trash':     $w[] = 'is_deleted = 1'; break;
        case 'followups': $w[] = "is_deleted = 0 AND status NOT IN ('spam','booked','completed','lost','closed') AND follow_up_date <> ''"; break;
        case 'booked':    $w[] = "is_deleted = 0 AND status IN ('booked','completed')"; break;
        case 'all':       $w[] = 'is_deleted = 0'; break;
        default:          $w[] = "is_deleted = 0 AND status <> 'spam'";
    }
    if (($s = $f['status'] ?? '') !== '' && isset(LEAD_STATUSES[$s])) {
        $w[] = 'status = :status';
        $p[':status'] = $s;
    }
    if (($c = $f['category'] ?? '') !== '') {
        $w[] = 'category = :cat';
        $p[':cat'] = $c;
    }
    if (in_array($f['temp'] ?? '', ['hot', 'warm', 'cold'], true)) {
        $w[] = 'lead_temp = :temp';
        $p[':temp'] = $f['temp'];
    }
    if (($pr = $f['priority'] ?? '') !== '' && isset(PRIORITIES[$pr])) {
        $w[] = 'priority = :pri';
        $p[':pri'] = $pr;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from'] ?? '')) {
        $w[] = 'created_at >= :from';
        $p[':from'] = $f['from'] . ' 00:00:00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['to'] ?? '')) {
        $w[] = 'created_at <= :to';
        $p[':to'] = $f['to'] . ' 23:59:59';
    }
    if (!empty($f['suspect'])) {
        $w[] = "spam_score >= :sus AND status <> 'spam'";
        $p[':sus'] = setting_int('suspect_threshold');
    }
    if (($qq = $f['q'] ?? '') !== '') {
        $like = '%' . $qq . '%';
        $w[] = '(name LIKE :q1 OR email LIKE :q2 OR phone LIKE :q3 OR city LIKE :q4 OR message LIKE :q5 OR notes LIKE :q6 OR CAST(id AS TEXT) = :q7)';
        $p += [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like, ':q5' => $like, ':q6' => $like, ':q7' => ltrim($qq, '#')];
    }
    $sorts = [
        'new' => 'id DESC',
        'old' => 'id ASC',
        'event' => "CASE WHEN event_date = '' OR event_date IS NULL THEN 1 ELSE 0 END, event_date ASC",
        'followup' => "CASE WHEN follow_up_date = '' THEN 1 ELSE 0 END, follow_up_date ASC, id DESC",
        'priority' => "CASE priority WHEN 'hot' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END, id DESC",
        'score' => 'spam_score DESC, id DESC',
        'hot' => "CASE WHEN lead_temp = '' THEN 1 ELSE 0 END, lead_score DESC, id DESC",
    ];
    $sort = $f['sort'] ?? '';
    if (!isset($sorts[$sort])) {
        $sort = ($f['view'] ?? '') === 'followups' ? 'followup' : 'new';
    }
    return ['WHERE ' . implode(' AND ', $w), $p, $sorts[$sort]];
}
function sidebar_counts(): array
{
    return [
        'inbox' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = 'new'"),
        'contacted' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = 'contacted'"),
        'followups' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status NOT IN ('spam','booked','completed','lost','closed') AND follow_up_date <> '' AND follow_up_date <= :t", [':t' => today()]),
        'spam' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = 'spam'"),
        'trash' => (int)scalar('SELECT COUNT(*) FROM inquiries WHERE is_deleted = 1'),
    ];
}

// ---------------------------------------------------------------- layout
function layout(string $title, string $body, string $active, ?array $user): void
{
    $flash = take_flash();
    if (!$user) {
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' · QAZI CLUB CRM</title>'
            . '<link rel="stylesheet" href="assets/panel.css?v=8"></head><body class="auth-body">' . $flash . $body
            . '<script src="assets/panel.js?v=8"></script></body></html>';
        return;
    }
    $c = sidebar_counts();
    $admin = is_admin($user);
    $nav = [
        ['dashboard', url([]), 'Dashboard', 0],
        ['leads', url(['p' => 'leads']), 'Leads inbox', $c['inbox']],
        ['contacted', url(['p' => 'leads', 'view' => 'all', 'status' => 'contacted']), 'Contacted', $c['contacted']],
        ['followups', url(['p' => 'leads', 'view' => 'followups']), 'Follow-ups', $c['followups']],
        ['chats', url(['p' => 'chats']), 'Live chats (AI)', ai_inbox_count()],
        ['board', url(['p' => 'board']), 'Pipeline board', 0],
        ['calendar', url(['p' => 'calendar']), 'Calendar', 0],
        ['booked', url(['p' => 'leads', 'view' => 'booked']), 'Booked', 0],
        ['spam', url(['p' => 'leads', 'view' => 'spam']), 'Spam / junk', $c['spam']],
        ['trash', url(['p' => 'leads', 'view' => 'trash']), 'Trash', $c['trash']],
        ['-', '', 'Manage', 0],
        ['ai', url(['p' => 'ai']), 'AI assistant', 0],
        ['reports', url(['p' => 'reports']), 'Reports', 0],
        ['team', url(['p' => 'team']), 'Team & access', 0],
        ['website', url(['p' => 'website']), 'Website hero', 0],
        ['settings', url(['p' => 'settings']), 'Settings & WhatsApp', 0],
        ['security', url(['p' => 'security']), 'Security', 0],
    ];
    $links = '';
    foreach ($nav as [$key, $href, $label, $badge]) {
        if ($key === '-') {
            $links .= '<div class="nav-sep">' . h($label) . '</div>';
            continue;
        }
        if (!$admin && in_array($key, ADMIN_PAGES, true)) {
            continue;
        }
        $links .= '<a class="nav-link' . ($active === $key ? ' active' : '') . '" href="' . h($href) . '"><span>' . h($label) . '</span>'
            . ($badge > 0 ? '<span class="badge' . ($key === 'spam' || $key === 'trash' || $key === 'contacted' ? ' badge-mute' : '') . '">' . $badge . '</span>' : '') . '</a>';
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' · QAZI CLUB CRM</title>'
        . '<link rel="stylesheet" href="assets/panel.css?v=8"></head><body>'
        . '<div class="shell"><aside class="side" id="side"><div class="brand"><div class="brand-mark">Q</div><div><div class="brand-name">QAZI CLUB</div><div class="brand-sub">Artist CRM</div></div></div>'
        . '<nav>' . $links . '</nav>'
        . '<div class="side-foot"><a href="https://qaziclub.com/" target="_blank" rel="noopener">View website ↗</a></div></aside>'
        . '<div class="main"><header class="top"><button type="button" class="menu-btn" data-toggle="side" aria-label="Menu">☰</button>'
        . '<form class="top-search" method="get" action="./"><input type="hidden" name="p" value="leads"><input type="hidden" name="view" value="all">'
        . '<input type="search" name="q" placeholder="Search name, phone, email, city, #id…" aria-label="Search leads"></form>'
        . '<div class="top-user"><span class="muted">' . h($user['username']) . '</span>'
        . '<form method="post" action="./?p=logout">' . csrf_field() . '<button class="btn btn-ghost btn-sm" type="submit">Log out</button></form></div></header>'
        . '<main class="content">' . $flash . $body . '</main></div></div>'
        . '<script src="assets/panel.js?v=8"></script></body></html>';
}

require __DIR__ . '/features.php';
require __DIR__ . '/ai_admin.php';
require_once __DIR__ . '/../lib/scoring.php';

// ================================================================ ROUTER
$p = q('p', 'dashboard');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// ---------- 2-step verification (between password and session)
if ($p === '2fa' && empty($_SESSION['uid'])) {
    twofa_page();
    exit;
}

// ---------- login
if ($p === 'login' || ($p !== 'logout' && empty($_SESSION['uid']))) {
    if ($isPost && $p === 'login') {
        csrf_check();
        $ip = client_ip();
        $username = mb_substr(pv('username'), 0, 60);
        $password = (string)($_POST['password'] ?? '');
        $lock = login_lock_seconds($ip, $username);
        if ($lock > 0) {
            flash('error', 'Too many failed attempts. Try again in ' . max(1, (int)ceil($lock / 60)) . ' minute(s).');
            redirect('./?p=login');
        }
        $st = db()->prepare('SELECT * FROM users WHERE username = :u');
        $st->execute([':u' => $username]);
        $u = $st->fetch();
        // Verify against a real hash even for unknown users so timing does not reveal valid usernames.
        $hash = $u ? (string)$u['pass_hash'] : password_hash(bin2hex(random_bytes(8)), pw_algo());
        $ok = password_verify($password, $hash) && (bool)$u;
        db()->prepare('INSERT INTO login_attempts (ip, username, success, created_at, user_agent) VALUES (:ip, :u, :s, :t, :ua)')
            ->execute([':ip' => $ip, ':u' => $username, ':s' => $ok ? 1 : 0, ':t' => now(), ':ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300)]);
        if (!$ok) {
            usleep(700000);
            audit($username ?: '?', 'login_failed');
            flash('error', 'Invalid username or password.');
            redirect('./?p=login');
        }
        if ((int)$u['is_active'] !== 1) {
            audit($username, 'login_inactive');
            flash('error', 'This account is disabled. Contact the admin.');
            redirect('./?p=login');
        }
        if (password_needs_rehash((string)$u['pass_hash'], pw_algo())) {
            db()->prepare('UPDATE users SET pass_hash = :h WHERE id = :id')->execute([':h' => password_hash($password, pw_algo()), ':id' => $u['id']]);
        }
        if ((int)$u['twofa'] === 1 && (string)$u['phone'] !== '') {
            session_regenerate_id(true);
            $r = wa_otp_send((string)$u['phone'], (string)$u['username']);
            $_SESSION = ['pending' => ['uid' => (int)$u['id'], 'at' => time(), 'sent' => time(), 'tries' => 0], 'csrf' => bin2hex(random_bytes(32))];
            if (!$r['ok']) {
                flash('error', 'Could not send the WhatsApp code (' . $r['error'] . '). Use a backup code.');
            }
            redirect('./?p=2fa');
        }
        complete_login($u);
    }
    $body = '<div class="auth-card"><div class="auth-lock">🔒</div><h1>QAZI CLUB CRM</h1><p class="muted">Restricted area · authorised staff only</p>'
        . '<form method="post" action="./?p=login" class="stack" autocomplete="on">' . csrf_field()
        . '<label>Username<input name="username" required autocomplete="username" maxlength="60" autofocus></label>'
        . '<label>Password<input type="password" name="password" required autocomplete="current-password"></label>'
        . '<button class="btn btn-gold btn-block" type="submit">Sign in</button></form>'
        . '<p class="tiny muted">5 wrong attempts lock this network for 15 minutes. All logins are recorded.</p>'
        . '<a class="tiny" href="https://qaziclub.com/">← Back to QaziClub.com</a></div>';
    layout('Sign in', $body, '', null);
    exit;
}

// ---------- logout
if ($p === 'logout') {
    if (!$isPost) {
        redirect('./');
    }
    csrf_check();
    audit((string)($_SESSION['uid'] ?? '?'), 'logout');
    $_SESSION = [];
    session_regenerate_id(true);
    flash('info', 'You have been logged out.');
    redirect('./?p=login');
}

$user = current_user();
if (!$user) {
    redirect('./?p=login');
}
$actor = (string)$user['username'];

// ================================================================ POST ACTIONS
if ($isPost) {
    csrf_check();
    $do = pv('do');
    $pdo = db();
    if ((in_array($do, ADMIN_ACTIONS, true) || in_array($do, AI_ADMIN_ACTIONS, true) || ($do === 'bulk' && in_array(pv('op'), ['purge', 'block'], true))) && !is_admin($user)) {
        flash('error', 'Only an admin can do that.');
        redirect(back_url());
    }
    feat_post($do, $user, $actor); // v2 actions (redirect/exit when handled)
    ai_admin_post($do, $user, $actor); // v3 AI assistant + live chat actions
    switch ($do) {

        case 'lead_update': {
            $id = (int)pv('id');
            $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
            if (!$L) { flash('error', 'Lead not found.'); redirect(back_url()); }
            $new = [
                'status' => isset(LEAD_STATUSES[pv('status')]) ? pv('status') : (string)$L['status'],
                'priority' => isset(PRIORITIES[pv('priority')]) ? pv('priority') : (string)$L['priority'],
                'follow_up_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', pv('follow_up_date')) ? pv('follow_up_date') : '',
                'deal_value' => max(0, round((float)str_replace(',', '', pv('deal_value', '0')), 2)),
                'assigned_to' => mb_substr(pv('assigned_to'), 0, 60),
            ];
            $labels = ['status' => 'Status', 'priority' => 'Priority', 'follow_up_date' => 'Follow-up', 'deal_value' => 'Deal value', 'assigned_to' => 'Assigned to'];
            $changes = [];
            foreach ($new as $k => $v) {
                $old = (string)($L[$k] ?? '');
                if ($k === 'deal_value') {
                    if ((float)$old !== (float)$v) $changes[] = 'Deal value: ' . inr($old) . ' → ' . inr($v);
                    continue;
                }
                if ($old !== (string)$v) {
                    $fmt = fn($x) => $x === '' ? '—' : ($k === 'status' ? (LEAD_STATUSES[$x] ?? $x) : ($k === 'priority' ? (PRIORITIES[$x] ?? $x) : $x));
                    $changes[] = $labels[$k] . ': ' . $fmt($old) . ' → ' . $fmt((string)$v);
                }
            }
            if ($changes) {
                $pdo->prepare('UPDATE inquiries SET status = :s, priority = :p, follow_up_date = :f, deal_value = :d, assigned_to = :a, updated_at = :u WHERE id = :id')
                    ->execute([':s' => $new['status'], ':p' => $new['priority'], ':f' => $new['follow_up_date'], ':d' => $new['deal_value'], ':a' => $new['assigned_to'], ':u' => now(), ':id' => $id]);
                log_activity($id, $actor, 'update', implode('; ', $changes));
            }
            $note = mb_substr(pv('note'), 0, 5000);
            if ($note !== '') {
                log_activity($id, $actor, 'note', $note);
                $pdo->prepare('UPDATE inquiries SET updated_at = :u WHERE id = :id')->execute([':u' => now(), ':id' => $id]);
            }
            if (($L['status'] === 'new' && $new['status'] !== 'new') || $note !== '') {
                mark_first_response($id);
            }
            $warn = '';
            if (in_array($new['status'], ['booked', 'negotiation'], true) && ($cl = date_clashes((string)$L['event_date'], $id))) {
                $warn = ' ⚠ Date clash: #' . $cl[0]['id'] . ' ' . $cl[0]['name'] . ' is ' . (LEAD_STATUSES[$cl[0]['status']] ?? '') . ' on the same date.';
            }
            flash($warn ? 'error' : 'ok', ($changes || $note !== '' ? 'Lead #' . $id . ' saved.' : 'Nothing changed.') . $warn);
            redirect(back_url());
        }

        case 'lead_contact_log': {
            $id = (int)pv('id');
            $kind = pv('kind');
            $map = ['call' => 'Called', 'whatsapp' => 'WhatsApp sent', 'email' => 'Email sent'];
            if ($id && isset($map[$kind])) {
                log_activity($id, $actor, 'contact', $map[$kind]);
                mark_first_response($id);
                $pdo->prepare("UPDATE inquiries SET status = CASE WHEN status = 'new' THEN 'contacted' ELSE status END, updated_at = :u WHERE id = :id")
                    ->execute([':u' => now(), ':id' => $id]);
                flash('ok', $map[$kind] . ' — logged on lead #' . $id . '.');
            }
            redirect(back_url());
        }

        case 'lead_block': {
            $id = (int)pv('id');
            $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
            if ($L) {
                $ins = $pdo->prepare('INSERT OR IGNORE INTO blocklist (kind, value, note, created_at) VALUES (:k, :v, :n, :t)');
                $added = [];
                foreach (['ip' => (string)$L['ip_address'], 'email' => strtolower((string)$L['email']), 'phone' => phone_digits((string)$L['phone'])] as $k => $v) {
                    if ($v !== '' && $v !== 'unknown') {
                        $ins->execute([':k' => $k, ':v' => $v, ':n' => 'From lead #' . $id, ':t' => now()]);
                        $added[] = $k;
                    }
                }
                $pdo->prepare("UPDATE inquiries SET status = 'spam', updated_at = :u WHERE id = :id")->execute([':u' => now(), ':id' => $id]);
                log_activity($id, $actor, 'spam', 'Sender blocked (' . implode(', ', $added) . ') and moved to Spam');
                audit($actor, 'block_sender', 'lead #' . $id);
                if ($L['status'] !== 'spam') junk_count('manual_spam');
                flash('ok', 'Sender of lead #' . $id . ' blocked. Future submissions from them go straight to Spam.');
            }
            redirect(back_url());
        }

        case 'lead_rescore': {
            $id = (int)pv('id');
            $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
            if ($L) {
                [$score, $why, $dup] = lead_spam_score($L, ['ip' => (string)$L['ip_address'], 'check_mx' => true], $pdo);
                $pdo->prepare('UPDATE inquiries SET spam_score = :s, spam_reasons = :r, is_duplicate = :d WHERE id = :id')
                    ->execute([':s' => $score, ':r' => implode("\n", $why), ':d' => $dup ? 1 : 0, ':id' => $id]);
                flash('ok', 'Junk score re-checked: ' . $score . '.');
            }
            redirect(back_url());
        }

        case 'bulk': {
            $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($x) => $x > 0))), 0, 1000);
            $op = pv('op');
            if (!$ids || $op === '') {
                flash('error', 'Select at least one lead and an action.');
                redirect(back_url());
            }
            $in = implode(',', $ids); // integers only
            $n = count($ids);
            $t = now();
            if (str_starts_with($op, 'status:') && isset(LEAD_STATUSES[substr($op, 7)])) {
                $s = substr($op, 7);
                if ($s === 'spam') {
                    $newSpam = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE id IN ($in) AND status <> 'spam'");
                    if ($newSpam > 0) junk_count('manual_spam', $newSpam);
                }
                $pdo->prepare("UPDATE inquiries SET status = :s, updated_at = :t WHERE id IN ($in)")->execute([':s' => $s, ':t' => $t]);
                foreach ($ids as $i) log_activity($i, $actor, 'update', 'Status → ' . LEAD_STATUSES[$s] . ' (bulk)');
                flash('ok', "$n lead(s) set to " . LEAD_STATUSES[$s] . '.');
            } elseif (str_starts_with($op, 'priority:') && isset(PRIORITIES[substr($op, 9)])) {
                $pr = substr($op, 9);
                $pdo->prepare("UPDATE inquiries SET priority = :p, updated_at = :t WHERE id IN ($in)")->execute([':p' => $pr, ':t' => $t]);
                flash('ok', "$n lead(s) set to " . PRIORITIES[$pr] . ' priority.');
            } elseif ($op === 'notspam') {
                $pdo->exec("UPDATE inquiries SET status = 'new', updated_at = '$t' WHERE id IN ($in) AND status = 'spam'");
                foreach ($ids as $i) log_activity($i, $actor, 'update', 'Marked as NOT spam');
                flash('ok', "$n lead(s) moved back to the inbox.");
            } elseif ($op === 'trash') {
                $pdo->exec("UPDATE inquiries SET is_deleted = 1, deleted_at = '$t' WHERE id IN ($in)");
                flash('ok', "$n lead(s) moved to Trash (restorable for " . setting_int('trash_retention_days') . ' days).');
            } elseif ($op === 'restore') {
                $pdo->exec("UPDATE inquiries SET is_deleted = 0, deleted_at = '' WHERE id IN ($in)");
                flash('ok', "$n lead(s) restored.");
            } elseif ($op === 'purge') {
                $cnt = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE id IN ($in) AND (is_deleted = 1 OR status = 'spam')");
                $pdo->exec("DELETE FROM activity WHERE lead_id IN (SELECT id FROM inquiries WHERE id IN ($in) AND (is_deleted = 1 OR status = 'spam'))");
                $pdo->exec("DELETE FROM payments WHERE lead_id IN (SELECT id FROM inquiries WHERE id IN ($in) AND (is_deleted = 1 OR status = 'spam'))");
                $pdo->exec("DELETE FROM wa_log WHERE lead_id IN (SELECT id FROM inquiries WHERE id IN ($in) AND (is_deleted = 1 OR status = 'spam'))");
                $pdo->exec("DELETE FROM inquiries WHERE id IN ($in) AND (is_deleted = 1 OR status = 'spam')");
                audit($actor, 'purge', "$cnt leads");
                flash('ok', "$cnt lead(s) permanently deleted.");
            } elseif ($op === 'block') {
                $ins = $pdo->prepare('INSERT OR IGNORE INTO blocklist (kind, value, note, created_at) VALUES (:k, :v, :n, :t)');
                foreach (rows("SELECT id, ip_address, email, phone FROM inquiries WHERE id IN ($in)") as $L) {
                    foreach (['ip' => (string)$L['ip_address'], 'email' => strtolower((string)$L['email']), 'phone' => phone_digits((string)$L['phone'])] as $k => $v) {
                        if ($v !== '') $ins->execute([':k' => $k, ':v' => $v, ':n' => 'Bulk block lead #' . $L['id'], ':t' => $t]);
                    }
                }
                $newSpam = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE id IN ($in) AND status <> 'spam'");
                if ($newSpam > 0) junk_count('manual_spam', $newSpam);
                $pdo->exec("UPDATE inquiries SET status = 'spam', updated_at = '$t' WHERE id IN ($in)");
                audit($actor, 'bulk_block', "$n leads");
                flash('ok', "$n sender(s) blocked and moved to Spam.");
            } else {
                flash('error', 'Unknown action.');
            }
            redirect(back_url());
        }

        case 'hero_save': {
            $hero = hero_read();
            $texts = [];
            $tin = is_array($_POST['texts'] ?? null) ? $_POST['texts'] : [];
            foreach (['title', 'tagline', 'celebrityBadge', 'bio', 'ctaText', 'ctaLink', 'rockstarSlogan', 'punchline'] as $k) {
                $texts[$k] = mb_substr(trim(is_string($tin[$k] ?? null) ? $tin[$k] : ''), 0, $k === 'bio' ? 1200 : 200);
            }
            if ($texts['ctaLink'] !== '' && !preg_match('~^(/[^\s]*|https://[^\s]+)$~', $texts['ctaLink'])) {
                $texts['ctaLink'] = '/book-me';
            }
            $slides = [];
            foreach ((array)($_POST['slides'] ?? []) as $s) {
                if (!is_array($s) || !empty($s['remove'])) continue;
                $img = trim((string)($s['image'] ?? ''));
                if ($img === '' || !preg_match('~^/images/[A-Za-z0-9_\-/.]+\.(jpe?g|png|webp|avif)$~i', $img) || str_contains($img, '..')) continue;
                $col = trim((string)($s['accentColor'] ?? '#D8AE56'));
                $slides[] = [
                    'caption' => mb_substr(trim((string)($s['caption'] ?? '')), 0, 160),
                    'id' => count($slides) + 1,
                    'accentColor' => preg_match('/^#[0-9a-f]{6}$/i', $col) ? $col : '#D8AE56',
                    'image' => $img,
                ];
            }
            if (!$slides) {
                flash('error', 'At least one slide with a valid image is required. Nothing saved.');
                redirect(back_url());
            }
            $hero['texts'] = $texts;
            $hero['slides'] = $slides;
            if (hero_write($hero)) {
                audit($actor, 'hero_save', count($slides) . ' slides');
                flash('ok', 'Homepage hero updated. Refresh the website to see it.');
            } else {
                flash('error', 'Could not write hero config files (permissions).');
            }
            redirect(back_url());
        }

        case 'hero_upload': {
            $f = $_FILES['image'] ?? null;
            if (!$f || !is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
                flash('error', 'Upload failed (no file, or file larger than the server limit).');
                redirect(back_url());
            }
            if ((int)$f['size'] > 8 * 1024 * 1024) {
                flash('error', 'Image must be under 8 MB.');
                redirect(back_url());
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$f['tmp_name']);
            $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/avif' => 'avif'];
            if (!isset($exts[$mime]) || ($mime !== 'image/avif' && @getimagesize((string)$f['tmp_name']) === false)) {
                flash('error', 'Only real JPG, PNG, WEBP or AVIF images are allowed.');
                redirect(back_url());
            }
            $dir = SITE_ROOT . '/images/hero';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $name = 'hero_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $exts[$mime];
            if (!move_uploaded_file((string)$f['tmp_name'], $dir . '/' . $name)) {
                flash('error', 'Could not save the image on the server.');
                redirect(back_url());
            }
            @chmod($dir . '/' . $name, 0644);
            $hero = hero_read();
            $idx = pv('slide');
            $urlImg = '/images/hero/' . $name;
            if ($idx !== 'new' && isset($hero['slides'][(int)$idx])) {
                $hero['slides'][(int)$idx]['image'] = $urlImg;
            } else {
                $hero['slides'][] = ['caption' => 'New slide', 'id' => count($hero['slides'] ?? []) + 1, 'accentColor' => '#D8AE56', 'image' => $urlImg];
            }
            hero_write($hero);
            audit($actor, 'hero_upload', $urlImg);
            flash('ok', 'Image uploaded and placed on the slide.');
            redirect(back_url());
        }

        case 'settings_save': {
            $email = pv('notify_email');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash('error', 'Notification email is not valid.');
                redirect(back_url());
            }
            $spamT = min(200, max(20, (int)pv('spam_threshold', '60')));
            $vals = [
                'notify_email' => $email,
                'notify_mode' => in_array(pv('notify_mode'), ['all', 'contact', 'off'], true) ? pv('notify_mode') : 'all',
                'spam_threshold' => (string)$spamT,
                'suspect_threshold' => (string)min($spamT - 1, max(5, (int)pv('suspect_threshold', '30'))),
                'rate_limit_hour' => (string)min(100, max(1, (int)pv('rate_limit_hour', '5'))),
                'rate_limit_day' => (string)min(500, max(1, (int)pv('rate_limit_day', '20'))),
                'spam_retention_days' => (string)min(365, max(0, (int)pv('spam_retention_days', '30'))),
                'trash_retention_days' => (string)min(365, max(0, (int)pv('trash_retention_days', '30'))),
                'spam_keywords' => implode("\n", array_slice(array_values(array_unique(array_filter(array_map(fn($x) => mb_strtolower(trim($x)), explode("\n", str_replace("\r", '', (string)($_POST['spam_keywords'] ?? '')))), fn($x) => $x !== '' && mb_strlen($x) <= 60))), 0, 300)),
            ];
            foreach ($vals as $k => $v) save_setting($k, $v);
            audit($actor, 'settings_save');
            flash('ok', 'Settings saved.');
            redirect(back_url());
        }

        case 'block_add': {
            $kind = pv('kind');
            $val = mb_strtolower(pv('value'));
            if ($kind === 'phone') $val = phone_digits($val);
            if (in_array($kind, ['ip', 'email', 'domain', 'phone', 'keyword'], true) && $val !== '' && mb_strlen($val) <= 120) {
                $pdo->prepare('INSERT OR IGNORE INTO blocklist (kind, value, note, created_at) VALUES (:k, :v, :n, :t)')
                    ->execute([':k' => $kind, ':v' => $val, ':n' => mb_substr(pv('note'), 0, 120), ':t' => now()]);
                audit($actor, 'block_add', "$kind=$val");
                flash('ok', 'Added to blocklist.');
            } else {
                flash('error', 'Choose a type and enter a value.');
            }
            redirect(back_url());
        }

        case 'block_remove': {
            $pdo->prepare('DELETE FROM blocklist WHERE id = :id')->execute([':id' => (int)pv('id')]);
            audit($actor, 'block_remove', pv('id'));
            flash('ok', 'Removed from blocklist.');
            redirect(back_url());
        }

        case 'rescore_all': {
            $th = setting_int('spam_threshold');
            $moved = 0;
            $total = 0;
            $upd = $pdo->prepare('UPDATE inquiries SET spam_score = :s, spam_reasons = :r, is_duplicate = :d, status = :st WHERE id = :id');
            foreach (rows('SELECT * FROM inquiries WHERE is_deleted = 0 ORDER BY id ASC') as $L) {
                [$score, $why, $dup] = lead_spam_score($L, ['ip' => (string)$L['ip_address'], 'check_mx' => true], $pdo);
                $st = (string)$L['status'];
                if ($st === 'new' && $score >= $th) {
                    $st = 'spam';
                    $moved++;
                    log_activity((int)$L['id'], 'system', 'spam', 'Moved to Spam by re-check (score ' . $score . ')');
                }
                $upd->execute([':s' => $score, ':r' => implode("\n", $why), ':d' => $dup ? 1 : 0, ':st' => $st, ':id' => $L['id']]);
                $total++;
            }
            audit($actor, 'rescore_all', "$total checked, $moved moved");
            flash('ok', "Re-checked $total leads. $moved untouched 'New' lead(s) moved to Spam.");
            redirect(back_url());
        }

        case 'purge_spam': {
            $all = pv('scope') === 'all';
            $days = setting_int('spam_retention_days');
            $cond = $all ? "status = 'spam'" : "status = 'spam' AND created_at < :c";
            $prm = $all ? [] : [':c' => date('Y-m-d H:i:s', time() - max(1, $days) * 86400)];
            $cnt = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE $cond", $prm);
            backup_db('prepurge');
            $pdo->prepare("DELETE FROM activity WHERE lead_id IN (SELECT id FROM inquiries WHERE $cond)")->execute($prm);
            $pdo->prepare("DELETE FROM payments WHERE lead_id IN (SELECT id FROM inquiries WHERE $cond)")->execute($prm);
            $pdo->prepare("DELETE FROM wa_log WHERE lead_id IN (SELECT id FROM inquiries WHERE $cond)")->execute($prm);
            $pdo->prepare("DELETE FROM inquiries WHERE $cond")->execute($prm);
            audit($actor, 'purge_spam', "$cnt");
            flash('ok', "$cnt spam lead(s) permanently deleted (a backup was taken first).");
            redirect(back_url());
        }

        case 'backup_now': {
            $f = backup_db('manual');
            prune_backups(20);
            audit($actor, 'backup_now', basename($f));
            flash($f ? 'ok' : 'error', $f ? 'Backup saved: ' . basename($f) : 'Backup failed.');
            redirect(back_url());
        }

        case 'test_email': {
            $ok = send_lead_notification(['name' => 'CRM Test', 'email' => 'test@qaziclub.com', 'phone' => '+91 99999 99999', 'category' => 'Test notification', 'message' => 'If you can read this, lead notifications are working.', 'source' => 'CRM settings'], 0);
            flash($ok ? 'ok' : 'error', $ok ? 'Test email handed to the mail server for ' . setting('notify_email') . '.' : 'Mail server refused the message.');
            redirect(back_url());
        }

        case 'password_change': {
            $cur = (string)($_POST['current'] ?? '');
            $new = (string)($_POST['new'] ?? '');
            $conf = (string)($_POST['confirm'] ?? '');
            $row = rows('SELECT * FROM users WHERE id = :id', [':id' => $user['id']])[0];
            if (!password_verify($cur, (string)$row['pass_hash'])) {
                audit($actor, 'password_change_failed');
                flash('error', 'Current password is wrong.');
            } elseif (mb_strlen($new) < 12) {
                flash('error', 'New password must be at least 12 characters.');
            } elseif ($new !== $conf) {
                flash('error', 'New passwords do not match.');
            } elseif (stripos($new, (string)$row['username']) !== false || stripos($new, 'qazi') !== false) {
                flash('error', 'Password must not contain the username or "qazi".');
            } else {
                $pdo->prepare('UPDATE users SET pass_hash = :h WHERE id = :id')->execute([':h' => password_hash($new, pw_algo()), ':id' => $user['id']]);
                $v = (string)((int)pw_version((int)$user['id']) + 1);
                save_setting('pwv_' . $user['id'], $v);
                session_regenerate_id(true);
                $_SESSION['pwv'] = $v;
                audit($actor, 'password_changed');
                flash('ok', 'Password changed. All other devices were logged out.');
            }
            redirect(back_url());
        }

        case 'logout_others': {
            $v = (string)((int)pw_version((int)$user['id']) + 1);
            save_setting('pwv_' . $user['id'], $v);
            session_regenerate_id(true);
            $_SESSION['pwv'] = $v;
            audit($actor, 'logout_others');
            flash('ok', 'All other sessions were logged out.');
            redirect(back_url());
        }
    }
    flash('error', 'Unknown action.');
    redirect('./');
}

// ================================================================ ROLE GATE + v2 PAGES
if (in_array($p, ADMIN_PAGES, true) && !is_admin($user)) {
    flash('error', 'That page is for admins only.');
    redirect('./');
}
switch ($p) {
    case 'calendar': page_calendar($user); exit;
    case 'board': page_board($user); exit;
    case 'reports': page_reports($user); exit;
    case 'team': page_team($user); exit;
    case 'quote': page_quote($user); exit;
    case 'ai': page_ai($user); exit;
    case 'chats': page_chats($user); exit;
}

// ================================================================ CSV EXPORT
if ($p === 'export') {
    [$where, $prm, $order] = lead_where(lead_filters_from_get());
    $list = rows("SELECT * FROM inquiries $where ORDER BY $order", $prm);
    $notes = [];
    foreach (rows("SELECT lead_id, created_at, body FROM activity WHERE type IN ('note','contact') ORDER BY id ASC") as $a) {
        $notes[(int)$a['lead_id']][] = substr((string)$a['created_at'], 0, 16) . ' ' . $a['body'];
    }
    audit($actor, 'export_csv', count($list) . ' rows');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=QaziClub_Leads_' . date('Y-m-d_His') . '.csv');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    fputcsv($o, ['ID', 'Received', 'Status', 'Priority', 'Name', 'Phone', 'Email', 'City', 'Category', 'Source', 'Event date', 'Slot', 'Guests', 'Budget', 'Deal value', 'Follow-up', 'Assigned', 'Message', 'Notes', 'Junk score', 'IP']);
    foreach ($list as $r) {
        $n = trim((string)$r['notes'] . ' | ' . implode(' | ', $notes[(int)$r['id']] ?? []), ' |');
        fputcsv($o, array_map($safe, [$r['id'], $r['created_at'], LEAD_STATUSES[$r['status']] ?? $r['status'], $r['priority'], $r['name'], $r['phone'], $r['email'], $r['city'], $r['category'], $r['source'], $r['event_date'], $r['slot_or_duration'], $r['expected_guests'], $r['budget'], $r['deal_value'], $r['follow_up_date'], $r['assigned_to'], $r['message'], $n, $r['spam_score'], $r['ip_address']]));
    }
    fclose($o);
    exit;
}

// ================================================================ PAGES
$back = './' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
$backField = '<input type="hidden" name="back" value="' . h($back) . '">';

// ---------------------------------------------------------------- dashboard
if ($p === 'dashboard') {
    $t0 = today() . ' 00:00:00';
    $active = "is_deleted = 0 AND status <> 'spam'";
    $k = [
        'active' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE $active"),
        'new' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = 'new'"),
        'today' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE $active AND created_at >= :t", [':t' => $t0]),
        'week' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE $active AND created_at >= :t", [':t' => date('Y-m-d H:i:s', time() - 7 * 86400)]),
        'booked' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status IN ('booked','completed')"),
        'pipeline' => (float)scalar("SELECT COALESCE(SUM(deal_value),0) FROM inquiries WHERE is_deleted = 0 AND status IN ('negotiation','follow_up','contacted')"),
        'won' => (float)scalar("SELECT COALESCE(SUM(deal_value),0) FROM inquiries WHERE is_deleted = 0 AND status IN ('booked','completed')"),
        'spam30' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE status = 'spam' AND created_at >= :t", [':t' => date('Y-m-d H:i:s', time() - 30 * 86400)]),
        'due' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status NOT IN ('spam','booked','completed','lost','closed') AND follow_up_date <> '' AND follow_up_date <= :t", [':t' => today()]),
        'untouched' => (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = 'new' AND created_at < :t", [':t' => date('Y-m-d H:i:s', time() - 86400)]),
    ];
    $conv = $k['active'] > 0 ? round($k['booked'] * 100 / $k['active'], 1) : 0;

    // 30-day chart
    $days = [];
    for ($i = 29; $i >= 0; $i--) $days[date('Y-m-d', strtotime("-$i day"))] = [0, 0];
    foreach (rows("SELECT substr(created_at,1,10) d, SUM(CASE WHEN status = 'spam' THEN 1 ELSE 0 END) s, SUM(CASE WHEN status <> 'spam' THEN 1 ELSE 0 END) r FROM inquiries WHERE created_at >= :t GROUP BY d", [':t' => array_key_first($days) . ' 00:00:00']) as $r) {
        if (isset($days[$r['d']])) $days[$r['d']] = [(int)$r['r'], (int)$r['s']];
    }
    $max = max(1, ...array_map(fn($x) => $x[0] + $x[1], array_values($days)));
    $svg = '<svg class="chart" viewBox="0 0 620 190" role="img" aria-label="Leads per day, last 30 days">';
    for ($g = 0; $g <= 4; $g++) {
        $y = 10 + $g * 35;
        $svg .= '<line class="grid" x1="30" x2="615" y1="' . $y . '" y2="' . $y . '"/><text class="axis" x="24" y="' . ($y + 4) . '" text-anchor="end">' . round($max * (4 - $g) / 4) . '</text>';
    }
    $i = 0;
    foreach ($days as $d => [$real, $spam]) {
        $x = 34 + $i * 19.4;
        $hr = $real / $max * 140;
        $hs = $spam / $max * 140;
        $label = date('d M', strtotime($d)) . ": $real real" . ($spam ? ", $spam spam" : '');
        $svg .= '<g><title>' . h($label) . '</title>';
        if ($hs > 0) $svg .= '<rect class="bar-spam" x="' . $x . '" y="' . round(150 - $hr - $hs, 1) . '" width="14" height="' . round($hs, 1) . '" rx="2"/>';
        if ($hr > 0) $svg .= '<rect class="bar-real" x="' . $x . '" y="' . round(150 - $hr, 1) . '" width="14" height="' . round($hr, 1) . '" rx="2"/>';
        $svg .= '<rect class="bar-hit" x="' . ($x - 2) . '" y="10" width="18" height="140"/></g>';
        if ($i % 5 === 0 || $i === 29) $svg .= '<text class="axis" x="' . ($x + 7) . '" y="168" text-anchor="middle">' . date('d M', strtotime($d)) . '</text>';
        $i++;
    }
    $svg .= '</svg>';

    $cats = rows("SELECT category, COUNT(*) c FROM inquiries WHERE $active GROUP BY category ORDER BY c DESC LIMIT 8");
    $cmax = max(1, ...array_map(fn($r) => (int)$r['c'], $cats ?: [['c' => 1]]));
    $catHtml = '';
    foreach ($cats as $c) {
        $catHtml .= '<li><a href="' . h(url(['p' => 'leads', 'category' => $c['category']])) . '">' . h($c['category'] ?: '—') . '</a><progress max="' . $cmax . '" value="' . (int)$c['c'] . '"></progress><b>' . (int)$c['c'] . '</b></li>';
    }
    $stHtml = '';
    $stc = [];
    foreach (rows("SELECT status, COUNT(*) c FROM inquiries WHERE is_deleted = 0 GROUP BY status") as $r) $stc[$r['status']] = (int)$r['c'];
    $smax = max(1, ...array_values($stc ?: [1]));
    foreach (LEAD_STATUSES as $sk => $sl) {
        $stHtml .= '<li><a href="' . h(url(['p' => 'leads', 'view' => $sk === 'spam' ? 'spam' : 'all', 'status' => $sk === 'spam' ? '' : $sk])) . '">' . status_pill($sk) . '</a><progress class="pg-' . $sk . '" max="' . $smax . '" value="' . ($stc[$sk] ?? 0) . '"></progress><b>' . ($stc[$sk] ?? 0) . '</b></li>';
    }

    $up = rows("SELECT id, name, category, event_date, city, status FROM inquiries WHERE is_deleted = 0 AND status NOT IN ('spam','lost') AND event_date >= :a AND event_date <= :b ORDER BY event_date ASC LIMIT 8", [':a' => today(), ':b' => date('Y-m-d', strtotime('+90 days'))]);
    $upHtml = '';
    foreach ($up as $r) {
        $upHtml .= '<li><a href="' . h(url(['p' => 'lead', 'id' => $r['id']])) . '"><span class="date-chip">' . h(date('d M', strtotime((string)$r['event_date']))) . '</span><span><b>' . h($r['name'] ?: 'Unnamed') . '</b><br><span class="muted tiny">' . h($r['category']) . ($r['city'] ? ' · ' . h($r['city']) : '') . '</span></span>' . status_pill((string)$r['status']) . '</a></li>';
    }
    $fu = rows("SELECT id, name, follow_up_date, category, status FROM inquiries WHERE is_deleted = 0 AND status NOT IN ('spam','booked','completed','lost','closed') AND follow_up_date <> '' AND follow_up_date <= :t ORDER BY follow_up_date ASC LIMIT 8", [':t' => date('Y-m-d', strtotime('+2 days'))]);
    $fuHtml = '';
    foreach ($fu as $r) {
        $late = (string)$r['follow_up_date'] < today();
        $fuHtml .= '<li><a href="' . h(url(['p' => 'lead', 'id' => $r['id']])) . '"><span class="date-chip' . ($late ? ' late' : '') . '">' . h(date('d M', strtotime((string)$r['follow_up_date']))) . '</span><span><b>' . h($r['name'] ?: 'Unnamed') . '</b><br><span class="muted tiny">' . h($r['category']) . '</span></span>' . status_pill((string)$r['status']) . '</a></li>';
    }
    $recent = rows("SELECT id, name, category, created_at, status, priority, spam_score FROM inquiries WHERE $active ORDER BY id DESC LIMIT 8");
    $recHtml = '';
    foreach ($recent as $r) {
        $recHtml .= '<li><a href="' . h(url(['p' => 'lead', 'id' => $r['id']])) . '"><span class="avatar">' . h(mb_strtoupper(mb_substr((string)($r['name'] ?: '?'), 0, 1))) . '</span><span><b>' . h($r['name'] ?: 'Unnamed') . '</b> ' . priority_pill((string)$r['priority']) . '<br><span class="muted tiny">' . h($r['category']) . ' · ' . h(ago((string)$r['created_at'])) . '</span></span>' . status_pill((string)$r['status']) . '</a></li>';
    }
    $prev = $_SESSION['prev_login'] ?? ['', ''];
    $alerts = '';
    if ($k['untouched'] > 0) $alerts .= '<a class="alert alert-warn" href="' . h(url(['p' => 'leads', 'status' => 'new', 'sort' => 'old'])) . '"><b>' . $k['untouched'] . '</b> new lead(s) waiting more than 24 hours for a reply →</a>';
    if ($k['due'] > 0) $alerts .= '<a class="alert alert-info" href="' . h(url(['p' => 'leads', 'view' => 'followups'])) . '"><b>' . $k['due'] . '</b> follow-up(s) due today or overdue →</a>';

    $body = '<div class="page-head"><div><h1>Dashboard</h1><p class="muted">Namaste ' . h($actor) . ' · ' . date('l, d M Y') . ($prev[0] ? ' · last login ' . h(fmt_dt($prev[0])) . ' from ' . h($prev[1]) : '') . '</p></div>'
        . '<a class="btn btn-gold" href="' . h(url(['p' => 'leads'])) . '">Open inbox</a></div>' . $alerts
        . '<div class="kpis">'
        . '<a class="kpi" href="' . h(url(['p' => 'leads', 'status' => 'new'])) . '"><span>New / unhandled</span><b>' . $k['new'] . '</b><small>' . $k['today'] . ' today · ' . $k['week'] . ' this week</small></a>'
        . '<a class="kpi" href="' . h(url(['p' => 'leads'])) . '"><span>Active leads</span><b>' . $k['active'] . '</b><small>spam excluded</small></a>'
        . '<a class="kpi" href="' . h(url(['p' => 'leads', 'view' => 'booked'])) . '"><span>Booked</span><b>' . $k['booked'] . '</b><small>' . $conv . '% conversion · ' . inr($k['won']) . '</small></a>'
        . '<div class="kpi"><span>Open pipeline</span><b>' . inr($k['pipeline']) . '</b><small>contacted → negotiation</small></div>'
        . '<a class="kpi" href="' . h(url(['p' => 'leads', 'view' => 'followups'])) . '"><span>Follow-ups due</span><b>' . $k['due'] . '</b><small>today or overdue</small></a>'
        . '<a class="kpi" href="' . h(url(['p' => 'leads', 'view' => 'all', 'temp' => 'hot', 'sort' => 'hot'])) . '"><span>🔥 Hot leads</span><b>' . (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND lead_temp = 'hot'") . '</b><small>' . (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND lead_temp = 'warm'") . ' warm · act on these first</small></a>'
        . dash_money_kpis()
        . ai_dash_kpi()
        . (function () { $j = junk_totals(); return '<a class="kpi kpi-shield" href="' . h(url(['p' => 'leads', 'view' => 'spam'])) . '"><span>🛡 Total junk blocked</span><b>' . number_format($j['all']) . '</b><small>' . number_format($j['today']) . ' today · ' . number_format($j['d30']) . ' in 30 days</small></a>'; })()
        . '<a class="kpi kpi-mute" href="' . h(url(['p' => 'settings'])) . '#whatsapp"><span>WhatsApp</span><b>' . (wa_configured() ? '✓ On' : 'Off') . '</b><small>' . (wa_configured() ? (int)scalar("SELECT COUNT(*) FROM wa_log WHERE ok = 1 AND created_at >= :t", [':t' => today() . ' 00:00:00']) . ' sent today' : 'add API key in Settings') . '</small></a>'
        . '</div>'
        . '<div class="card"><div class="card-head"><h2>Leads per day · last 30 days</h2><span class="legend"><i class="lg-real"></i>Real <i class="lg-spam"></i>Spam</span></div>' . $svg . '</div>'
        . dash_hot_card()
        . '<div class="grid2">'
        . '<div class="card"><h2>Pipeline by status</h2><ul class="barlist">' . $stHtml . '</ul></div>'
        . '<div class="card"><h2>Top categories</h2><ul class="barlist">' . ($catHtml ?: '<li class="muted">No leads yet</li>') . '</ul></div>'
        . '<div class="card"><h2>Upcoming events (90 days)</h2><ul class="mini-list">' . ($upHtml ?: '<li class="muted empty">No upcoming events</li>') . '</ul></div>'
        . '<div class="card"><h2>Follow-ups due</h2><ul class="mini-list">' . ($fuHtml ?: '<li class="muted empty">Nothing due — great!</li>') . '</ul></div>'
        . '</div>'
        . '<div class="card"><div class="card-head"><h2>Latest leads</h2><a href="' . h(url(['p' => 'leads'])) . '">View all →</a></div><ul class="mini-list">' . ($recHtml ?: '<li class="muted empty">No leads yet</li>') . '</ul></div>';
    layout('Dashboard', $body, 'dashboard', $user);
    exit;
}

// ---------------------------------------------------------------- leads list
if ($p === 'leads') {
    $f = lead_filters_from_get();
    $view = in_array($f['view'], ['inbox', 'followups', 'booked', 'all', 'spam', 'trash'], true) ? $f['view'] : 'inbox';
    $f['view'] = $view;
    [$where, $prm, $order] = lead_where($f);
    $per = in_array((int)$f['per'], [25, 50, 100], true) ? (int)$f['per'] : 25;
    $total = (int)scalar("SELECT COUNT(*) FROM inquiries $where", $prm);
    $pages = max(1, (int)ceil($total / $per));
    $page = min($pages, max(1, (int)q('page', '1')));
    $list = rows("SELECT * FROM inquiries $where ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per), $prm);
    $sus = setting_int('suspect_threshold');

    $tabs = ['inbox' => 'Inbox', 'followups' => 'Follow-ups', 'booked' => 'Booked', 'all' => 'All', 'spam' => 'Spam', 'trash' => 'Trash'];
    $tabHtml = '';
    foreach ($tabs as $tk => $tl) {
        [$w2, $p2] = lead_where(['view' => $tk]);
        $tabHtml .= '<a class="tab' . ($tk === $view ? ' active' : '') . '" href="' . h(url(['p' => 'leads', 'view' => $tk])) . '">' . h($tl) . ' <span>' . (int)scalar("SELECT COUNT(*) FROM inquiries $w2", $p2) . '</span></a>';
    }
    // One-click status buttons (counts across all non-deleted leads)
    $stCounts = [];
    foreach (rows('SELECT status, COUNT(*) c FROM inquiries WHERE is_deleted = 0 GROUP BY status') as $r) $stCounts[$r['status']] = (int)$r['c'];
    $chipHtml = '<a class="st-chip' . ($f['status'] === '' ? ' active' : '') . '" href="' . h(url(['p' => 'leads', 'view' => $view === 'spam' || $view === 'trash' ? 'inbox' : $view])) . '">All statuses</a>';
    foreach (LEAD_STATUSES as $sk => $sl) {
        if ($sk === 'spam') continue;
        $n = $stCounts[$sk] ?? 0;
        if ($n === 0 && in_array($sk, ['closed'], true)) continue;
        $chipHtml .= '<a class="st-chip st-chip-' . h($sk) . ($f['status'] === $sk ? ' active' : '') . '" href="' . h(url(['p' => 'leads', 'view' => 'all', 'status' => $sk])) . '">' . h($sl) . ' <span>' . $n . '</span></a>';
    }
    $catOpts = [];
    foreach (rows("SELECT DISTINCT category FROM inquiries WHERE category <> '' ORDER BY category") as $c) $catOpts[$c['category']] = $c['category'];
    $sortOpts = ['new' => 'Newest first', 'hot' => '🔥 Hottest first', 'old' => 'Oldest first', 'event' => 'Event date', 'followup' => 'Follow-up date', 'priority' => 'Priority', 'score' => 'Junk score'];

    $filters = '<form class="filters" method="get" action="./"><input type="hidden" name="p" value="leads"><input type="hidden" name="view" value="' . h($view) . '">'
        . '<input type="search" name="q" value="' . h($f['q']) . '" placeholder="Search name, phone, email, city, message…">'
        . '<select name="status" data-autosubmit>' . select_opts(LEAD_STATUSES, $f['status'], 'Any status') . '</select>'
        . '<select name="category" data-autosubmit>' . select_opts($catOpts, $f['category'], 'Any category') . '</select>'
        . '<select name="priority" data-autosubmit>' . select_opts(PRIORITIES, $f['priority'], 'Any priority') . '</select>'
        . '<select name="temp" data-autosubmit>' . select_opts(SCORE_TEMPS, $f['temp'], 'Any temperature') . '</select>'
        . '<label class="inline">From <input type="date" name="from" value="' . h($f['from']) . '"></label>'
        . '<label class="inline">To <input type="date" name="to" value="' . h($f['to']) . '"></label>'
        . '<select name="sort" data-autosubmit>' . select_opts($sortOpts, $f['sort'] ?: ($view === 'followups' ? 'followup' : 'new')) . '</select>'
        . '<select name="per" data-autosubmit>' . select_opts(['25' => '25 / page', '50' => '50 / page', '100' => '100 / page'], (string)$per) . '</select>'
        . '<label class="inline chk"><input type="checkbox" name="suspect" value="1"' . ($f['suspect'] ? ' checked' : '') . ' data-autosubmit> Suspicious only</label>'
        . '<button class="btn btn-sm" type="submit">Apply</button><a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'leads', 'view' => $view])) . '">Reset</a>'
        . (is_admin($user) ? '<a class="btn btn-ghost btn-sm" href="' . h(url(array_merge(['p' => 'export'], $f))) . '">⬇ Export CSV</a>' : '') . '</form>';

    $ops = '<option value="">Bulk action…</option><optgroup label="Set status">';
    foreach (LEAD_STATUSES as $sk => $sl) if ($sk !== 'spam') $ops .= '<option value="status:' . $sk . '">' . h($sl) . '</option>';
    $ops .= '</optgroup><optgroup label="Set priority">';
    foreach (PRIORITIES as $pk => $pl) $ops .= '<option value="priority:' . $pk . '">' . h($pl) . '</option>';
    $ops .= '</optgroup><optgroup label="Junk">';
    $ops .= $view === 'spam' ? '<option value="notspam">Not spam → inbox</option>' : '<option value="status:spam">Mark as spam</option>';
    $ops .= '<option value="block" data-confirm="Block these senders (IP, phone, email) and move to spam?">Block sender + spam</option></optgroup><optgroup label="Delete">';
    $ops .= $view === 'trash' ? '<option value="restore">Restore</option>' : '<option value="trash">Move to trash</option>';
    if ($view === 'trash' || $view === 'spam') $ops .= '<option value="purge" data-confirm="Permanently delete the selected leads? This cannot be undone.">Delete permanently</option>';
    $ops .= '</optgroup>';

    $tr = '';
    foreach ($list as $r) {
        $flags = '';
        if ((int)$r['spam_score'] >= $sus && $r['status'] !== 'spam') $flags .= '<span class="pill pill-warn" title="' . h((string)$r['spam_reasons']) . '">⚠ ' . (int)$r['spam_score'] . '</span>';
        if ($r['status'] === 'spam') $flags .= '<span class="pill pill-mute" title="' . h((string)$r['spam_reasons']) . '">score ' . (int)$r['spam_score'] . '</span>';
        if ((int)$r['is_duplicate']) $flags .= '<span class="pill pill-mute">duplicate</span>';
        $fuCell = '';
        if ((string)$r['follow_up_date'] !== '') {
            $late = (string)$r['follow_up_date'] < today() && !in_array($r['status'], CLOSED_STATUSES, true);
            $fuCell = '<div class="tiny' . ($late ? ' txt-danger' : ' muted') . '">↻ ' . h(fmt_d((string)$r['follow_up_date'])) . '</div>';
        }
        $link = h(url(['p' => 'lead', 'id' => $r['id'], 'view' => $view]));
        $phone = (string)$r['phone'];
        $tr .= '<tr data-href="' . $link . '"><td class="cb"><input type="checkbox" name="ids[]" value="' . (int)$r['id'] . '" form="bulk" aria-label="Select lead ' . (int)$r['id'] . '"></td>'
            . '<td class="muted tiny">#' . (int)$r['id'] . '<br>' . h(ago((string)$r['created_at'])) . '</td>'
            . '<td><a class="lead-name" href="' . $link . '">' . h($r['name'] ?: 'Unnamed') . '</a> ' . temp_badge((string)$r['lead_temp'], (int)$r['lead_score']) . ' ' . priority_pill((string)$r['priority']) . ' ' . $flags . '<div class="tiny muted">' . h($r['city']) . '</div></td>'
            . '<td class="tiny">' . ($phone !== '' ? '<a href="tel:' . h(preg_replace('/[^\d+]/', '', $phone)) . '">' . h($phone) . '</a>' : '') . '<br><span class="muted">' . h($r['email']) . '</span></td>'
            . '<td class="tiny">' . h($r['category']) . '<div class="muted">' . h($r['source']) . '</div></td>'
            . '<td class="tiny">' . h(fmt_d((string)$r['event_date'])) . $fuCell . '</td>'
            . '<td>' . status_pill((string)$r['status']) . ((float)$r['deal_value'] > 0 ? '<div class="tiny muted">' . inr($r['deal_value']) . '</div>' : '') . '</td>'
            . '<td class="actions">' . ($phone !== '' ? '<a class="icon-btn wa" href="' . h(wa_link($phone)) . '" target="_blank" rel="noopener" title="WhatsApp">WA</a>' : '') . '<a class="icon-btn" href="' . $link . '" title="Open">→</a></td></tr>';
    }
    if ($tr === '') {
        $tr = '<tr><td colspan="8" class="empty">' . ($view === 'spam' ? 'No junk here — the filters are keeping the inbox clean. 🎉' : 'No leads match these filters.') . '</td></tr>';
    }
    $pager = '';
    if ($pages > 1) {
        $pager = '<nav class="pager">';
        $base = array_merge(['p' => 'leads'], $f);
        if ($page > 1) $pager .= '<a href="' . h(url($base + ['page' => $page - 1])) . '">‹ Prev</a>';
        for ($i = max(1, $page - 3); $i <= min($pages, $page + 3); $i++) {
            $pager .= $i === $page ? '<span class="cur">' . $i . '</span>' : '<a href="' . h(url($base + ['page' => $i])) . '">' . $i . '</a>';
        }
        if ($page < $pages) $pager .= '<a href="' . h(url($base + ['page' => $page + 1])) . '">Next ›</a>';
        $pager .= '</nav>';
    }
    $titles = ['inbox' => 'Leads inbox', 'followups' => 'Follow-ups', 'booked' => 'Booked events', 'all' => 'All leads', 'spam' => 'Spam / junk', 'trash' => 'Trash'];
    $hint = $view === 'spam' ? junk_report_card() . '<p class="muted">Leads with a junk score ≥ ' . setting_int('spam_threshold') . ' land here automatically and do not send email alerts. Spam is auto-deleted after ' . setting_int('spam_retention_days') . ' days. Hover a score to see why.</p>'
        : ($view === 'trash' ? '<p class="muted">Trashed leads are permanently deleted after ' . setting_int('trash_retention_days') . ' days.</p>' : '');
    $heading = $f['status'] !== '' && isset(LEAD_STATUSES[$f['status']]) ? LEAD_STATUSES[$f['status']] . ' leads' : $titles[$view];
    $body = '<div class="page-head"><div><h1>' . h($heading) . '</h1><p class="muted">' . $total . ' lead(s)' . ($f['q'] !== '' ? ' matching “' . h($f['q']) . '”' : '') . '</p></div></div>' . $hint
        . '<div class="tabs">' . $tabHtml . '</div><div class="st-chips">' . $chipHtml . '</div>' . $filters
        . '<form id="bulk" method="post" action="./" class="bulkbar">' . csrf_field() . $backField . '<input type="hidden" name="do" value="bulk">'
        . '<label class="inline chk"><input type="checkbox" data-checkall> All on page</label><select name="op" required>' . $ops . '</select><button class="btn btn-sm" type="submit">Apply to selected</button><span class="muted tiny" data-selcount></span></form>'
        . '<div class="table-wrap"><table class="leads"><thead><tr><th></th><th>#</th><th>Client</th><th>Contact</th><th>Category / source</th><th>Event</th><th>Status</th><th></th></tr></thead><tbody>' . $tr . '</tbody></table></div>' . $pager;
    $navKey = $f['status'] === 'contacted' ? 'contacted' : ($view === 'inbox' ? 'leads' : $view);
    layout($f['status'] !== '' && isset(LEAD_STATUSES[$f['status']]) ? LEAD_STATUSES[$f['status']] . ' leads' : $titles[$view], $body, $navKey, $user);
    exit;
}

// ---------------------------------------------------------------- single lead
if ($p === 'lead') {
    $id = (int)q('id');
    $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
    if ($L && (int)$L['score_dirty'] === 1) {
        score_lead($id, false); // instant rule update; AI opinion refreshes on the next scoring run
        $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
    }
    if (!$L) {
        http_response_code(404);
        layout('Not found', '<div class="card empty">Lead #' . $id . ' not found. <a href="./?p=leads">Back to inbox</a></div>', 'leads', $user);
        exit;
    }
    $view = q('view', 'inbox');
    $newer = scalar('SELECT MIN(id) FROM inquiries WHERE is_deleted = :d AND id > :id', [':d' => (int)$L['is_deleted'], ':id' => $id]);
    $older = scalar('SELECT MAX(id) FROM inquiries WHERE is_deleted = :d AND id < :id', [':d' => (int)$L['is_deleted'], ':id' => $id]);
    $acts = rows('SELECT * FROM activity WHERE lead_id = :id ORDER BY id DESC', [':id' => $id]);
    $phone = (string)$L['phone'];
    $first = trim(explode(' ', (string)$L['name'])[0] ?? '');
    $waText = 'Namaste' . ($first !== '' ? ' ' . $first : '') . ', this is the Qazi Touqeer management team regarding your ' . ($L['category'] ?: 'booking') . ' inquiry on QaziClub.com.';
    $mailSubject = 'Re: ' . ($L['category'] ?: 'Your inquiry') . ' — Qazi Touqeer Management';

    $info = [
        'Phone / WhatsApp' => $phone !== '' ? '<a href="tel:' . h(preg_replace('/[^\d+]/', '', $phone)) . '">' . h($phone) . '</a> <button type="button" class="copy" data-copy="' . h($phone) . '">copy</button>' : '—',
        'Email' => $L['email'] ? '<a href="mailto:' . h($L['email']) . '">' . h($L['email']) . '</a> <button type="button" class="copy" data-copy="' . h($L['email']) . '">copy</button>' : '—',
        'City' => h($L['city'] ?: '—'),
        'Category' => h($L['category'] ?: '—'),
        'Source' => h($L['source'] ?: '—'),
        'Event date' => h(fmt_d((string)$L['event_date'])) . ((string)$L['event_date'] !== '' && strtotime((string)$L['event_date']) ? ' <span class="muted tiny">(' . h(date('l', strtotime((string)$L['event_date']))) . ')</span>' : ''),
        'Slot / duration' => h($L['slot_or_duration'] ?: '—'),
        'Expected guests' => h($L['expected_guests'] ?: '—'),
        'Budget currency' => h($L['budget'] ?: '—'),
        'Received' => h(fmt_dt((string)$L['created_at'])) . ' <span class="muted tiny">' . h(ago((string)$L['created_at'])) . '</span>',
        'IP address' => h($L['ip_address'] ?: '—'),
    ];
    $lg = json_decode((string)($L['geo'] ?? ''), true) ?: [];
    if (!empty($lg['geo']) || !empty($lg['device'])) {
        $gg = (array)($lg['geo'] ?? []);
        $info['Location (from IP)'] = h(geo_label($gg)) . (!empty($gg['isp']) ? ' <span class="muted tiny">' . h($gg['isp']) . '</span>' : '') . (!empty($gg['datacenter']) ? ' <span class="pill pr-hot">datacenter / VPN</span>' : '');
        $info['Device'] = h(device_label((array)($lg['device'] ?? [])));
    }
    if ((int)($L['chat_session_id'] ?? 0) > 0) {
        $info['Website chat'] = '<a href="' . h(url(['p' => 'chats', 'id' => (int)$L['chat_session_id']])) . '">Open chat #' . (int)$L['chat_session_id'] . ' →</a>';
    }
    $infoHtml = '';
    foreach ($info as $k => $v) $infoHtml .= '<dt>' . h($k) . '</dt><dd>' . $v . '</dd>';

    $reasons = array_filter(explode("\n", (string)$L['spam_reasons']));
    $score = (int)$L['spam_score'];
    $scoreCls = $score >= setting_int('spam_threshold') ? 'danger' : ($score >= setting_int('suspect_threshold') ? 'warn' : 'ok');
    $junk = '<div class="card"><div class="card-head"><h2>Junk check</h2><span class="score score-' . $scoreCls . '">' . $score . '</span></div>'
        . ($reasons ? '<ul class="reasons">' . implode('', array_map(fn($x) => '<li>' . h($x) . '</li>', $reasons)) . '</ul>' : '<p class="muted">No warning signs found.</p>')
        . ((string)$L['user_agent'] !== '' ? '<p class="tiny muted">Device: ' . h(mb_substr((string)$L['user_agent'], 0, 160)) . '</p>' : '')
        . '<div class="btn-row"><form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="lead_rescore"><input type="hidden" name="id" value="' . $id . '"><button class="btn btn-ghost btn-sm">Re-check</button></form>'
        . ($L['status'] === 'spam'
            ? '<form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="bulk"><input type="hidden" name="op" value="notspam"><input type="hidden" name="ids[]" value="' . $id . '"><button class="btn btn-sm">Not spam</button></form>'
            : '<form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="bulk"><input type="hidden" name="op" value="status:spam"><input type="hidden" name="ids[]" value="' . $id . '"><button class="btn btn-ghost btn-sm">Mark spam</button></form>')
        . '<form method="post" action="./" data-confirm="Block this sender (IP, phone, email)? Their future submissions will go straight to Spam.">' . csrf_field() . $backField . '<input type="hidden" name="do" value="lead_block"><input type="hidden" name="id" value="' . $id . '"><button class="btn btn-danger btn-sm">Block sender</button></form>'
        . '</div></div>';

    $tl = '';
    foreach ($acts as $a) {
        $tl .= '<li class="tl-' . h($a['type']) . '"><div class="tl-meta"><b>' . h($a['actor']) . '</b> · ' . h(fmt_dt((string)$a['created_at'])) . '</div><div class="tl-body">' . nl2br(h($a['body'])) . '</div></li>';
    }
    if ((string)$L['notes'] !== '') {
        $tl .= '<li class="tl-note"><div class="tl-meta"><b>Earlier note</b></div><div class="tl-body">' . nl2br(h($L['notes'])) . '</div></li>';
    }

    $contactForms = '';
    foreach (['call' => ['Call', 'tel:' . preg_replace('/[^\d+]/', '', $phone)], 'whatsapp' => ['WhatsApp', wa_link($phone, $waText)], 'email' => ['Email', 'mailto:' . $L['email'] . '?subject=' . rawurlencode($mailSubject)]] as $kind => [$lbl, $href]) {
        if (($kind !== 'email' && $phone === '') || ($kind === 'email' && !$L['email'])) continue;
        $contactForms .= '<a class="btn ' . ($kind === 'whatsapp' ? 'btn-wa' : 'btn-ghost') . '" href="' . h($href) . '"' . ($kind === 'whatsapp' ? ' target="_blank" rel="noopener"' : '') . ' data-log="' . $kind . '">' . h($lbl) . '</a>';
    }
    $logForm = '<form method="post" action="./" id="contactlog" class="hidden">' . csrf_field() . $backField . '<input type="hidden" name="do" value="lead_contact_log"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="kind" value=""></form>';

    $delForm = (int)$L['is_deleted']
        ? '<form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="bulk"><input type="hidden" name="op" value="restore"><input type="hidden" name="ids[]" value="' . $id . '"><button class="btn btn-ghost btn-sm">Restore from trash</button></form>'
        : '<form method="post" action="./" data-confirm="Move this lead to trash?">' . csrf_field() . '<input type="hidden" name="back" value="' . h(url(['p' => 'leads', 'view' => $view])) . '"><input type="hidden" name="do" value="bulk"><input type="hidden" name="op" value="trash"><input type="hidden" name="ids[]" value="' . $id . '"><button class="btn btn-ghost btn-sm">Move to trash</button></form>';

    $body = '<div class="page-head"><div><a class="muted tiny" href="' . h(url(['p' => 'leads', 'view' => $view])) . '">← Back to list</a><h1>' . h($L['name'] ?: 'Unnamed lead') . ' <span class="muted">#' . $id . '</span></h1>'
        . '<p>' . status_pill((string)$L['status']) . ' ' . priority_pill((string)$L['priority']) . ((int)$L['is_duplicate'] ? ' <span class="pill pill-mute">duplicate</span>' : '') . ((int)$L['is_deleted'] ? ' <span class="pill pill-mute">in trash</span>' : '') . '</p></div>'
        . '<div class="btn-row">' . ($newer ? '<a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'lead', 'id' => $newer, 'view' => $view])) . '">‹ Newer</a>' : '') . ($older ? '<a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'lead', 'id' => $older, 'view' => $view])) . '">Older ›</a>' : '') . '</div></div>'
        . '<div class="contact-bar">' . $contactForms . '<a class="btn btn-ghost" href="' . h(url(['p' => 'quote', 'id' => $id])) . '" target="_blank" rel="noopener">🧾 Quotation</a></div>' . $logForm
        . lead_clash_html($L)
        . '<div class="lead-grid"><div>'
        . '<div class="card"><h2>Inquiry details</h2><dl class="info">' . $infoHtml . '</dl></div>'
        . '<div class="card"><h2>Message</h2><div class="message">' . (trim((string)$L['message']) !== '' ? nl2br(h($L['message'])) : '<span class="muted">No message</span>') . '</div></div>'
        . lead_wa_card($L, $backField)
        . lead_payments_card($L, $backField, $user)
        . $junk . '</div><div>'
        . lead_score_card($L, $backField)
        . '<div class="card"><h2>Update lead</h2><form method="post" action="./" class="stack">' . csrf_field() . $backField . '<input type="hidden" name="do" value="lead_update"><input type="hidden" name="id" value="' . $id . '">'
        . '<div class="row2"><label>Status<select name="status">' . select_opts(LEAD_STATUSES, (string)$L['status']) . '</select></label><label>Priority<select name="priority">' . select_opts(PRIORITIES, (string)$L['priority'] ?: 'normal') . '</select></label></div>'
        . '<div class="row2"><label>Follow-up date<input type="date" name="follow_up_date" value="' . h($L['follow_up_date']) . '"></label><label>Deal value (₹)<input type="number" name="deal_value" min="0" step="1" value="' . h((float)$L['deal_value'] > 0 ? (string)(0 + $L['deal_value']) : '') . '" placeholder="0"></label></div>'
        . '<label>Assigned to<select name="assigned_to">' . user_options((string)$L['assigned_to']) . '</select></label>'
        . '<label>Add a note<textarea name="note" rows="3" maxlength="5000" placeholder="Call summary, quote sent, client requirement…"></textarea></label>'
        . '<div class="quick-fu"><span class="tiny muted">Quick follow-up:</span> <button type="button" class="chip" data-fu="1">Tomorrow</button><button type="button" class="chip" data-fu="3">+3 days</button><button type="button" class="chip" data-fu="7">+1 week</button><button type="button" class="chip" data-fu="0">Clear</button></div>'
        . '<button class="btn btn-gold" type="submit">Save</button></form></div>'
        . '<div class="card"><h2>Activity timeline</h2><ul class="timeline">' . ($tl ?: '<li class="muted">No activity yet.</li>') . '</ul></div>'
        . '<div class="btn-row end">' . $delForm . '</div>'
        . '</div></div>';
    layout('Lead #' . $id, $body, $view === 'inbox' ? 'leads' : $view, $user);
    exit;
}

// ---------------------------------------------------------------- website hero
if ($p === 'website') {
    $hero = hero_read();
    $t = $hero['texts'] ?? [];
    $fields = ['title' => 'Title', 'tagline' => 'Tagline', 'celebrityBadge' => 'Celebrity badge line', 'ctaText' => 'Button text', 'ctaLink' => 'Button link', 'rockstarSlogan' => 'Rockstar slogan', 'punchline' => 'Punchline'];
    $tx = '';
    foreach ($fields as $k => $lbl) $tx .= '<label>' . h($lbl) . '<input name="texts[' . $k . ']" maxlength="200" value="' . h($t[$k] ?? '') . '"></label>';
    $tx .= '<label>Bio<textarea name="texts[bio]" rows="4" maxlength="1200">' . h($t['bio'] ?? '') . '</textarea></label>';
    $sl = '';
    foreach (array_values($hero['slides'] ?? []) as $i => $s) {
        $sl .= '<div class="slide"><img src="' . h($s['image'] ?? '') . '" alt="" loading="lazy"><div class="stack">'
            . '<label>Caption<input name="slides[' . $i . '][caption]" maxlength="160" value="' . h($s['caption'] ?? '') . '"></label>'
            . '<div class="row2"><label>Accent colour<input type="color" name="slides[' . $i . '][accentColor]" value="' . h(preg_match('/^#[0-9a-f]{6}$/i', (string)($s['accentColor'] ?? '')) ? $s['accentColor'] : '#D8AE56') . '"></label>'
            . '<label>Image path<input name="slides[' . $i . '][image]" value="' . h($s['image'] ?? '') . '"></label></div>'
            . '<label class="inline chk"><input type="checkbox" name="slides[' . $i . '][remove]" value="1"> Remove this slide</label></div></div>';
    }
    $slideOpts = '';
    foreach (array_values($hero['slides'] ?? []) as $i => $s) $slideOpts .= '<option value="' . $i . '">Replace image of slide ' . ($i + 1) . ' — ' . h(mb_substr((string)($s['caption'] ?? ''), 0, 40)) . '</option>';
    $body = '<div class="page-head"><div><h1>Website hero</h1><p class="muted">Edit the homepage headline and slider. Changes go live immediately.</p></div><a class="btn btn-ghost" href="https://qaziclub.com/" target="_blank" rel="noopener">Open website ↗</a></div>'
        . site_contact_card($backField)
        . '<div class="card"><h2>Upload a new slide image</h2><form method="post" action="./" enctype="multipart/form-data" class="row-form">' . csrf_field() . $backField . '<input type="hidden" name="do" value="hero_upload">'
        . '<select name="slide"><option value="new">Add as a new slide</option>' . $slideOpts . '</select><input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/avif" required><button class="btn" type="submit">Upload</button></form><p class="tiny muted">JPG, PNG, WEBP or AVIF · max 8 MB · files are verified as real images.</p></div>'
        . '<form method="post" action="./" class="stack">' . csrf_field() . $backField . '<input type="hidden" name="do" value="hero_save">'
        . '<div class="card"><h2>Texts</h2><div class="stack">' . $tx . '</div></div>'
        . '<div class="card"><h2>Slides</h2><div class="slides">' . $sl . '</div></div>'
        . '<div class="btn-row end"><button class="btn btn-gold" type="submit">Save hero</button></div></form>';
    layout('Website hero', $body, 'website', $user);
    exit;
}

// ---------------------------------------------------------------- settings
if ($p === 'settings') {
    $bl = rows('SELECT * FROM blocklist ORDER BY id DESC LIMIT 300');
    $blHtml = '';
    foreach ($bl as $b) {
        $blHtml .= '<tr><td><span class="pill pill-mute">' . h($b['kind']) . '</span></td><td class="mono">' . h($b['value']) . '</td><td class="tiny muted">' . h($b['note']) . '</td><td class="tiny muted">' . h(fmt_d((string)$b['created_at'])) . '</td><td><form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="block_remove"><input type="hidden" name="id" value="' . (int)$b['id'] . '"><button class="btn btn-ghost btn-sm">Remove</button></form></td></tr>';
    }
    $backups = glob(CRM_BACKUPS . '/crm_*.sqlite') ?: [];
    rsort($backups);
    $bk = '';
    foreach (array_slice($backups, 0, 6) as $b) $bk .= '<li class="mono tiny">' . h(basename($b)) . ' · ' . round(filesize($b) / 1024) . ' KB</li>';
    $spamCount = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE status = 'spam'");
    $body = '<div class="page-head"><div><h1>Settings</h1><p class="muted">WhatsApp, alerts, junk filtering, quick replies and the blocklist.</p></div></div>'
        . settings_wa_card($backField)
        . settings_snippets_card($backField)
        . '<form method="post" action="./" class="grid2">' . csrf_field() . $backField . '<input type="hidden" name="do" value="settings_save">'
        . '<div class="card"><h2>Lead alerts</h2><div class="stack">'
        . '<label>Send new-lead emails to<input type="email" name="notify_email" value="' . h(setting('notify_email')) . '"></label>'
        . '<label>When to email<select name="notify_mode">' . select_opts(['all' => 'Every real lead (spam never emails)', 'contact' => 'Only contact / footer forms', 'off' => 'Never'], setting('notify_mode')) . '</select></label>'
        . '</div></div>'
        . '<div class="card"><h2>Junk filter</h2><div class="stack">'
        . '<div class="row2"><label>Spam score threshold<input type="number" name="spam_threshold" min="20" max="200" value="' . setting_int('spam_threshold') . '"></label>'
        . '<label>“Suspicious” badge from<input type="number" name="suspect_threshold" min="5" max="199" value="' . setting_int('suspect_threshold') . '"></label></div>'
        . '<div class="row2"><label>Max submissions / IP / hour<input type="number" name="rate_limit_hour" min="1" max="100" value="' . setting_int('rate_limit_hour') . '"></label>'
        . '<label>Max submissions / IP / day<input type="number" name="rate_limit_day" min="1" max="500" value="' . setting_int('rate_limit_day') . '"></label></div>'
        . '<div class="row2"><label>Auto-delete spam after (days, 0 = never)<input type="number" name="spam_retention_days" min="0" max="365" value="' . setting_int('spam_retention_days') . '"></label>'
        . '<label>Auto-delete trash after (days, 0 = never)<input type="number" name="trash_retention_days" min="0" max="365" value="' . setting_int('trash_retention_days') . '"></label></div>'
        . '</div></div>'
        . '<div class="card span2"><h2>Spam keywords</h2><p class="tiny muted">One per line. A lead whose name, city or message contains any of these gets +35 junk points.</p><textarea name="spam_keywords" rows="6">' . h(setting('spam_keywords')) . '</textarea>'
        . '<div class="btn-row end"><button class="btn btn-gold" type="submit">Save settings</button></div></div>'
        . '</form>'
        . '<div class="card"><h2>Blocklist</h2><p class="tiny muted">Anything listed here scores +100 and goes straight to Spam. Use “Block sender” on a lead to add its IP, phone and email in one click.</p>'
        . '<form method="post" action="./" class="row-form">' . csrf_field() . $backField . '<input type="hidden" name="do" value="block_add"><select name="kind">' . select_opts(['ip' => 'IP address', 'phone' => 'Phone', 'email' => 'Email', 'domain' => 'Email domain', 'keyword' => 'Keyword'], 'ip') . '</select><input name="value" placeholder="Value" required maxlength="120"><input name="note" placeholder="Note (optional)" maxlength="120"><button class="btn btn-sm">Add</button></form>'
        . '<div class="table-wrap"><table><thead><tr><th>Type</th><th>Value</th><th>Note</th><th>Added</th><th></th></tr></thead><tbody>' . ($blHtml ?: '<tr><td colspan="5" class="empty">Blocklist is empty.</td></tr>') . '</tbody></table></div></div>'
        . '<div class="grid2"><div class="card"><h2>Maintenance</h2><div class="stack">'
        . '<form method="post" action="./" data-confirm="Re-check every lead with the current rules? Untouched New leads above the threshold will move to Spam.">' . csrf_field() . $backField . '<input type="hidden" name="do" value="rescore_all"><button class="btn btn-ghost btn-block">Re-check all leads for junk</button></form>'
        . '<form method="post" action="./" data-confirm="Permanently delete ALL ' . $spamCount . ' spam leads? A backup is taken first.">' . csrf_field() . $backField . '<input type="hidden" name="do" value="purge_spam"><input type="hidden" name="scope" value="all"><button class="btn btn-danger btn-block">Empty spam folder now (' . $spamCount . ')</button></form>'
        . '<form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="test_email"><button class="btn btn-ghost btn-block">Send a test alert email</button></form>'
        . '</div></div>'
        . '<div class="card"><h2>Backups</h2><p class="tiny muted">Automatic daily backup at 3:15 AM (last 14 kept), stored outside the website folder.</p><ul class="plain">' . ($bk ?: '<li class="muted">No backups yet</li>') . '</ul>'
        . '<form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="backup_now"><button class="btn btn-ghost">Back up now</button></form></div></div>';
    layout('Settings', $body, 'settings', $user);
    exit;
}

// ---------------------------------------------------------------- security
if ($p === 'security') {
    $la = rows('SELECT * FROM login_attempts ORDER BY id DESC LIMIT 30');
    $laHtml = '';
    foreach ($la as $a) {
        $laHtml .= '<tr><td class="tiny">' . h(fmt_dt((string)$a['created_at'])) . '</td><td>' . ((int)$a['success'] ? '<span class="pill st-booked">Success</span>' : '<span class="pill st-lost">Failed</span>') . '</td><td class="mono tiny">' . h($a['username']) . '</td><td class="mono tiny">' . h($a['ip']) . '</td><td class="tiny muted">' . h(mb_substr((string)$a['user_agent'], 0, 70)) . '</td></tr>';
    }
    $au = rows('SELECT * FROM audit_log ORDER BY id DESC LIMIT 60');
    $auHtml = '';
    foreach ($au as $a) {
        $auHtml .= '<tr><td class="tiny">' . h(fmt_dt((string)$a['created_at'])) . '</td><td class="mono tiny">' . h($a['actor']) . '</td><td>' . h($a['action']) . '</td><td class="tiny muted">' . h($a['detail']) . '</td><td class="mono tiny">' . h($a['ip']) . '</td></tr>';
    }
    $fails24 = (int)scalar('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND created_at >= :t', [':t' => date('Y-m-d H:i:s', time() - 86400)]);
    $body = '<div class="page-head"><div><h1>Security</h1><p class="muted">Signed in as <b>' . h($actor) . '</b> from ' . h(client_ip()) . ' · sessions expire after 1 hour idle / 12 hours max.</p></div></div>'
        . ($fails24 >= 5 ? '<div class="alert alert-warn"><b>' . $fails24 . '</b> failed login attempts in the last 24 hours. If these were not you, keep a strong password — attackers are locked out after 5 tries.</div>' : '')
        . '<div class="grid2"><div class="card"><h2>Change password</h2><form method="post" action="./" class="stack" autocomplete="off">' . csrf_field() . $backField . '<input type="hidden" name="do" value="password_change">'
        . '<label>Current password<input type="password" name="current" required autocomplete="current-password"></label>'
        . '<label>New password (min 12 characters)<input type="password" name="new" required minlength="12" autocomplete="new-password"></label>'
        . '<label>Confirm new password<input type="password" name="confirm" required minlength="12" autocomplete="new-password"></label>'
        . '<button class="btn btn-gold" type="submit">Change password</button></form></div>'
        . '<div class="card"><h2>Sessions</h2><p class="muted">Lost a phone or used a shared computer? Sign everyone else out.</p><form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="logout_others"><button class="btn btn-ghost">Log out all other devices</button></form>'
        . '<h3>What protects this panel</h3><ul class="plain tiny"><li>✔ Username + hashed password (no shared PIN)</li><li>✔ 15-minute lockout after 5 failed logins</li><li>✔ Secure, HTTP-only, same-site session cookie</li><li>✔ CSRF token on every action</li><li>✔ Database stored outside the public website</li><li>✔ Optional 2-step login with a WhatsApp code</li><li>✔ Every login and admin action is logged</li></ul></div></div>'
        . security_2fa_card($user, $backField);
    if (!is_admin($user)) {
        layout('Security', $body, 'security', $user);
        exit;
    }
    $body .= '<div class="card"><h2>Recent logins</h2><div class="table-wrap"><table><thead><tr><th>When</th><th>Result</th><th>User</th><th>IP</th><th>Device</th></tr></thead><tbody>' . ($laHtml ?: '<tr><td colspan="5" class="empty">No logins yet</td></tr>') . '</tbody></table></div></div>'
        . '<div class="card"><h2>Audit log</h2><div class="table-wrap"><table><thead><tr><th>When</th><th>User</th><th>Action</th><th>Detail</th><th>IP</th></tr></thead><tbody>' . ($auHtml ?: '<tr><td colspan="5" class="empty">Nothing yet</td></tr>') . '</tbody></table></div></div>';
    layout('Security', $body, 'security', $user);
    exit;
}

redirect('./');
