<?php
/**
 * QAZI CLUB CRM — shared bootstrap (lives OUTSIDE public_html).
 * DB, migrations, settings, helpers.
 */

date_default_timezone_set('Asia/Kolkata');

define('CRM_ROOT', dirname(__DIR__));
define('CRM_DATA', CRM_ROOT . '/data');
define('CRM_DB', CRM_DATA . '/crm.sqlite');
define('CRM_BACKUPS', CRM_DATA . '/backups');
define('SITE_ROOT', '/home/qaziclub/public_html');
define('HERO_FILES', [SITE_ROOT . '/api/data/hero_config.json', SITE_ROOT . '/data/hero_config.json']);

const LEAD_STATUSES = [
    'new'         => 'New',
    'contacted'   => 'Contacted',
    'follow_up'   => 'Follow-up',
    'negotiation' => 'Negotiation',
    'booked'      => 'Booked',
    'completed'   => 'Completed',
    'lost'        => 'Lost',
    'closed'      => 'Closed (old CRM)',
    'spam'        => 'Spam',
];
const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'hot' => 'Hot'];
const CLOSED_STATUSES = ['booked', 'completed', 'lost', 'closed', 'spam'];

const DEFAULT_SETTINGS = [
    'notify_email'       => 'info@qaziclub.com',
    'notify_mode'        => 'all',          // all | contact | off
    'spam_threshold'     => '60',
    'suspect_threshold'  => '30',
    'rate_limit_hour'    => '5',
    'rate_limit_day'     => '20',
    'spam_retention_days'=> '30',
    'trash_retention_days'=> '30',
    'spam_keywords'      => "seo\nbacklink\nguest post\nranking\ndigital marketing\nweb design\nwebsite design\ncrypto\nbitcoin\nforex\ncasino\nbetting\nloan\nviagra\ninvestment plan\nlead generation\nsmm panel\nfollowers",
];

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (!is_dir(CRM_DATA)) {
        @mkdir(CRM_DATA, 0750, true);
    }
    $pdo = new PDO('sqlite:' . CRM_DB);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($v >= 1) {
        return;
    }
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS inquiries (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source TEXT, name TEXT, email TEXT, phone TEXT, city TEXT, category TEXT,
        event_date TEXT, slot_or_duration TEXT, expected_guests TEXT, budget TEXT,
        message TEXT, status TEXT DEFAULT 'new', notes TEXT DEFAULT '',
        ip_address TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $cols = array_column($pdo->query('PRAGMA table_info(inquiries)')->fetchAll(), 'name');
    $add = [
        'priority'       => "TEXT DEFAULT 'normal'",
        'follow_up_date' => "TEXT DEFAULT ''",
        'deal_value'     => 'REAL DEFAULT 0',
        'assigned_to'    => "TEXT DEFAULT ''",
        'spam_score'     => 'INTEGER DEFAULT 0',
        'spam_reasons'   => "TEXT DEFAULT ''",
        'is_duplicate'   => 'INTEGER DEFAULT 0',
        'is_deleted'     => 'INTEGER DEFAULT 0',
        'deleted_at'     => "TEXT DEFAULT ''",
        'updated_at'     => "TEXT DEFAULT ''",
        'user_agent'     => "TEXT DEFAULT ''",
        'referer'        => "TEXT DEFAULT ''",
    ];
    foreach ($add as $c => $def) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE inquiries ADD COLUMN $c $def");
        }
    }
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_inq_status ON inquiries(status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_inq_created ON inquiries(created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_inq_ip ON inquiries(ip_address)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_inq_phone ON inquiries(phone)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_inq_email ON inquiries(email)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_inq_deleted ON inquiries(is_deleted)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS activity (
        id INTEGER PRIMARY KEY AUTOINCREMENT, lead_id INTEGER NOT NULL,
        created_at TEXT NOT NULL, actor TEXT NOT NULL, type TEXT NOT NULL, body TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_act_lead ON activity(lead_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, pass_hash TEXT NOT NULL,
        created_at TEXT NOT NULL, last_login_at TEXT DEFAULT '', last_login_ip TEXT DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL, username TEXT NOT NULL,
        success INTEGER NOT NULL, created_at TEXT NOT NULL, user_agent TEXT DEFAULT '')");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_login_ip ON login_attempts(ip, created_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL, actor TEXT NOT NULL,
        ip TEXT NOT NULL, action TEXT NOT NULL, detail TEXT DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS blocklist (
        id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, value TEXT NOT NULL,
        note TEXT DEFAULT '', created_at TEXT NOT NULL, UNIQUE(kind, value))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)");
    $pdo->exec('PRAGMA user_version = 1');
    $pdo->commit();
}

function setting(string $k): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (db()->query('SELECT k, v FROM settings') as $r) {
            $cache[$r['k']] = $r['v'];
        }
    }
    return $cache[$k] ?? (DEFAULT_SETTINGS[$k] ?? '');
}

function setting_int(string $k): int
{
    return (int)setting($k);
}

function save_setting(string $k, string $v): void
{
    $st = db()->prepare('INSERT INTO settings (k, v) VALUES (:k, :v) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
    $st->execute([':k' => $k, ':v' => $v]);
}

function h($s): string
{
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function phone_digits(string $p): string
{
    return preg_replace('/\D+/', '', $p) ?? '';
}

function wa_link(string $phone, string $text = ''): string
{
    $d = phone_digits($phone);
    if (strlen($d) === 10) {
        $d = '91' . $d;
    } elseif (strlen($d) === 11 && $d[0] === '0') {
        $d = '91' . substr($d, 1);
    }
    return 'https://wa.me/' . $d . ($text !== '' ? '?text=' . rawurlencode($text) : '');
}

function audit(string $actor, string $action, string $detail = ''): void
{
    try {
        $st = db()->prepare('INSERT INTO audit_log (created_at, actor, ip, action, detail) VALUES (:t, :a, :ip, :ac, :d)');
        $st->execute([':t' => now(), ':a' => $actor, ':ip' => client_ip(), ':ac' => $action, ':d' => mb_substr($detail, 0, 1000)]);
    } catch (Throwable $e) {
        // never break a request because of audit logging
    }
}

function log_activity(int $leadId, string $actor, string $type, string $body): void
{
    $st = db()->prepare('INSERT INTO activity (lead_id, created_at, actor, type, body) VALUES (:l, :t, :a, :ty, :b)');
    $st->execute([':l' => $leadId, ':t' => now(), ':a' => $actor, ':ty' => $type, ':b' => mb_substr($body, 0, 5000)]);
}

function hero_read(): array
{
    foreach (HERO_FILES as $f) {
        if (is_file($f)) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j)) {
                return $j;
            }
        }
    }
    return ['slides' => [], 'texts' => []];
}

function hero_write(array $hero): bool
{
    $json = json_encode($hero, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ok = true;
    foreach (HERO_FILES as $f) {
        $dir = dirname($f);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $f . '.tmp';
        if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $f)) {
            $ok = false;
        }
    }
    return $ok;
}

/** Make a consistent copy of the DB. Returns the backup path or '' on failure. */
function backup_db(string $label = 'auto'): string
{
    if (!is_dir(CRM_BACKUPS)) {
        @mkdir(CRM_BACKUPS, 0750, true);
    }
    $dest = CRM_BACKUPS . '/crm_' . date('Ymd_His') . '_' . preg_replace('/[^a-z0-9]/', '', $label) . '.sqlite';
    try {
        $st = db()->prepare('VACUUM INTO :d');
        $st->execute([':d' => $dest]);
    } catch (Throwable $e) {
        db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        if (!@copy(CRM_DB, $dest)) {
            return '';
        }
    }
    @chmod($dest, 0640);
    return $dest;
}

function prune_backups(int $keep = 14): void
{
    $files = glob(CRM_BACKUPS . '/crm_*.sqlite') ?: [];
    rsort($files);
    foreach (array_slice($files, $keep) as $f) {
        @unlink($f);
    }
}
