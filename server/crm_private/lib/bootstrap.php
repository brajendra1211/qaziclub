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
    // WhatsApp (ABWPL API) — key is stored only in the private DB, never sent to the browser
    'wa_enabled'         => '0',
    'wa_base_url'        => 'https://abwpl.com/api/public',
    'wa_api_key'         => '',
    'wa_admin_numbers'   => '',
    'wa_resolve_ip'      => '',
    'wa_alert_new_lead'  => '1',
    'wa_autoreply'       => '0',
    'wa_autoreply_mode'  => 'text',          // text | template
    'wa_autoreply_text'  => "Namaste {name} 🙏 Thank you for contacting Qazi Touqeer's official team. We have received your {category} inquiry and will get back to you shortly.",
    'wa_autoreply_template' => '',
    'wa_autoreply_params'=> '{name},{category}',
    'wa_daily_digest'    => '1',
    'wa_templates_cache' => '',
    // AI website assistant (Claude API) — key stored only in the private DB
    'ai_enabled'         => '0',
    'ai_api_key'         => '',
    'ai_model'           => 'claude-sonnet-5-5',
    'ai_effort'          => 'low',
    'ai_persona'         => 'Zoya',
    'ai_greeting'        => "Namaste! 🙏 I'm Zoya, the virtual assistant for Qazi Touqeer's official team. Planning an event, checking a date or have a question? I'm here to help.",
    'ai_chips'           => "🎤 Book Qazi for an event\n📅 Check a date\n💰 Fees & packages\n🤝 Brand collaboration\n🙋 Talk to the team",
    'ai_rules'           => "Never quote a fixed fee or price range; say the team shares a tailored quote after understanding the event.\nNever promise a date is confirmed; availability is indicative until the team confirms and an advance is received.\nFans who just want to say hi are welcome — be warm, share social links, but don't push a booking.",
    'ai_contact_whatsapp'=> '',
    'chat_takeback_secs' => '60',            // AI answers if the team hasn't replied within this many seconds (0 = never)
    'score_ai_daily_cap' => '150',
    // Website: mobile contact bar + booking popup (edited in CRM → Website)
    'site_bar'           => '1',
    'site_topbar'        => '1',
    'site_popup'         => '1',
    'site_desktop_book'  => '1',
    'site_phone'         => '',
    'site_whatsapp'      => '',
    'site_email'         => 'qazi@artistarena.in',           // max AI lead-scoring calls per day (rules always run)
    'ai_daily_cap'       => '400',
    'ai_session_cap'     => '30',
    'ai_site_knowledge'  => '',
    'ai_site_knowledge_at' => '',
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
    if ($v < 1) {
        migrate_v1($pdo);
    }
    if ($v < 2) {
        migrate_v2($pdo);
    }
    if ($v < 3) {
        migrate_v3($pdo);
    }
    if ($v < 4) {
        migrate_v4($pdo);
    }
    if ($v < 5) {
        migrate_v5($pdo);
    }
    if ($v < 6) {
        migrate_v6($pdo);
    }
}

/** v6: permanent junk-protection counters (survive spam auto-deletion). */
function migrate_v6(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS junk_stats (day TEXT NOT NULL, kind TEXT NOT NULL, n INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (day, kind))");
    // Seed history: the 12,739-lead bot flood removed on 26 Nov 2026, current spam leads, and junk chats.
    $pdo->exec("INSERT OR IGNORE INTO junk_stats (day, kind, n) VALUES ('2026-11-26', 'bot_cleanup', 12739)");
    $pdo->exec("INSERT OR IGNORE INTO junk_stats (day, kind, n)
        SELECT substr(created_at, 1, 10), CASE WHEN source = 'AI Chat Assistant' THEN 'chat_lead_spam' ELSE 'form_spam' END, COUNT(*)
        FROM inquiries WHERE status = 'spam' GROUP BY 1, 2");
    $pdo->exec("INSERT OR IGNORE INTO junk_stats (day, kind, n)
        SELECT substr(created_at, 1, 10), 'chat_flagged', COUNT(*) FROM chat_sessions WHERE is_test = 0 AND verdict <> '' GROUP BY 1");
    $pdo->exec('PRAGMA user_version = 6');
    $pdo->commit();
}

const JUNK_KINDS = [
    'form_spam' => 'Website form spam (auto-detected)',
    'rate_limited' => 'Form floods stopped at the door (rate limit)',
    'chat_flagged' => 'Junk chats flagged by the AI',
    'chat_junk_reply' => 'Junk/blocked chat messages answered without AI',
    'chat_rate_limited' => 'Chat floods stopped (rate limit)',
    'chat_lead_spam' => 'Junk leads from chat sent to Spam',
    'manual_spam' => 'Marked spam / blocked by the team',
    'bot_cleanup' => 'Bot flood cleaned up (26 Nov 2026)',
];

/** Count one blocked junk event. Never throws. */
function junk_count(string $kind, int $n = 1): void
{
    try {
        db()->prepare('INSERT INTO junk_stats (day, kind, n) VALUES (:d, :k, :n) ON CONFLICT(day, kind) DO UPDATE SET n = n + excluded.n')
            ->execute([':d' => date('Y-m-d'), ':k' => $kind, ':n' => $n]);
    } catch (Throwable $e) {
        // counting must never break a request
    }
}

/** Totals: ['all' => int, 'today', 'd7', 'd30', 'by_kind' => [kind => all-time n]]. */
function junk_totals(): array
{
    $pdo = db();
    $sum = function (string $since) use ($pdo): int {
        $st = $pdo->prepare('SELECT COALESCE(SUM(n), 0) FROM junk_stats WHERE day >= :d');
        $st->execute([':d' => $since]);
        return (int)$st->fetchColumn();
    };
    $by = [];
    foreach ($pdo->query('SELECT kind, SUM(n) n FROM junk_stats GROUP BY kind ORDER BY n DESC') as $r) $by[$r['kind']] = (int)$r['n'];
    return ['all' => array_sum($by), 'today' => $sum(date('Y-m-d')), 'd7' => $sum(date('Y-m-d', strtotime('-6 days'))), 'd30' => $sum(date('Y-m-d', strtotime('-29 days'))), 'by_kind' => $by];
}

/** v5: lead scoring (Hot / Warm / Cold). */
function migrate_v5(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(inquiries)')->fetchAll(), 'name');
    foreach ([
        'lead_score' => 'INTEGER DEFAULT 0', 'lead_temp' => "TEXT DEFAULT ''", 'score_reason' => "TEXT DEFAULT ''", 'score_next' => "TEXT DEFAULT ''",
        'score_parts' => "TEXT DEFAULT ''", 'scored_at' => "TEXT DEFAULT ''", 'ai_score' => 'INTEGER DEFAULT -1', 'ai_scored_at' => "TEXT DEFAULT ''",
        'score_dirty' => 'INTEGER DEFAULT 1',
    ] as $c => $def) {
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE inquiries ADD COLUMN $c $def");
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS ix_inq_score ON inquiries(lead_score)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS ix_inq_dirty ON inquiries(score_dirty)');
    $pdo->exec('PRAGMA user_version = 5');
    $pdo->commit();
}

/** v4: full visitor tracing, AI/human hand-off timing, lead geo/device. */
function migrate_v4(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(chat_sessions)')->fetchAll(), 'name');
    foreach ([
        'visitor_id' => "TEXT DEFAULT ''", 'visits' => 'INTEGER DEFAULT 1', 'geo' => "TEXT DEFAULT ''", 'device' => "TEXT DEFAULT ''",
        'client' => "TEXT DEFAULT ''", 'pages' => "TEXT DEFAULT '[]'", 'last_seen' => "TEXT DEFAULT ''", 'admin_seen' => "TEXT DEFAULT ''",
        'pending_since' => "TEXT DEFAULT ''", 'summary' => "TEXT DEFAULT ''", 'is_datacenter' => 'INTEGER DEFAULT 0',
    ] as $c => $def) {
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE chat_sessions ADD COLUMN $c $def");
    }
    $mcols = array_column($pdo->query('PRAGMA table_info(chat_messages)')->fetchAll(), 'name');
    if (!in_array('page', $mcols, true)) $pdo->exec("ALTER TABLE chat_messages ADD COLUMN page TEXT DEFAULT ''");
    $icols = array_column($pdo->query('PRAGMA table_info(inquiries)')->fetchAll(), 'name');
    if (!in_array('geo', $icols, true)) $pdo->exec("ALTER TABLE inquiries ADD COLUMN geo TEXT DEFAULT ''");
    if (!in_array('chat_session_id', $icols, true)) $pdo->exec("ALTER TABLE inquiries ADD COLUMN chat_session_id INTEGER DEFAULT 0");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_chat_vid ON chat_sessions(visitor_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_chat_seen ON chat_sessions(last_seen)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER NOT NULL, created_at TEXT NOT NULL, type TEXT NOT NULL, data TEXT DEFAULT '')");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_chatev_sess ON chat_events(session_id)");
    $pdo->exec('PRAGMA user_version = 4');
    $pdo->commit();
}

/** v3: AI website assistant — chat sessions, messages, knowledge base, usage. */
function migrate_v3(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL, last_at TEXT NOT NULL,
        ip TEXT DEFAULT '', user_agent TEXT DEFAULT '', page TEXT DEFAULT '', mode TEXT DEFAULT 'bot',
        verdict TEXT DEFAULT '', verdict_reason TEXT DEFAULT '', needs_human INTEGER DEFAULT 0, lead_id INTEGER DEFAULT 0,
        user_msgs INTEGER DEFAULT 0, admin_unread INTEGER DEFAULT 0, is_test INTEGER DEFAULT 0,
        system_snapshot TEXT DEFAULT '', api_history TEXT DEFAULT '[]', visitor_name TEXT DEFAULT '')");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_chat_last ON chat_sessions(last_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_chat_ip ON chat_sessions(ip, created_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER NOT NULL, created_at TEXT NOT NULL,
        role TEXT NOT NULL, body TEXT NOT NULL, actor TEXT DEFAULT '', meta TEXT DEFAULT '')");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_chatmsg_sess ON chat_messages(session_id, id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kb_entries (
        id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL DEFAULT 'fact', title TEXT NOT NULL, content TEXT NOT NULL,
        enabled INTEGER DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, actor TEXT DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_usage (
        id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL, session_id INTEGER DEFAULT 0, model TEXT NOT NULL,
        input_tokens INTEGER DEFAULT 0, output_tokens INTEGER DEFAULT 0, cache_read INTEGER DEFAULT 0, cache_write INTEGER DEFAULT 0,
        stop_reason TEXT DEFAULT '', ok INTEGER DEFAULT 1, error TEXT DEFAULT '')");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_aiu_time ON ai_usage(created_at)");
    $pdo->exec('PRAGMA user_version = 3');
    $pdo->commit();
}

/** v2: WhatsApp log, payments, quick replies, team roles, 2FA, response-time tracking. */
function migrate_v2(PDO $pdo): void
{
    $pdo->beginTransaction();
    $ucols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    foreach ([
        'role' => "TEXT DEFAULT 'admin'", 'display_name' => "TEXT DEFAULT ''", 'phone' => "TEXT DEFAULT ''",
        'twofa' => 'INTEGER DEFAULT 0', 'backup_codes' => "TEXT DEFAULT ''", 'is_active' => 'INTEGER DEFAULT 1',
    ] as $c => $def) {
        if (!in_array($c, $ucols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN $c $def");
        }
    }
    $icols = array_column($pdo->query('PRAGMA table_info(inquiries)')->fetchAll(), 'name');
    if (!in_array('first_response_at', $icols, true)) {
        $pdo->exec("ALTER TABLE inquiries ADD COLUMN first_response_at TEXT DEFAULT ''");
    }
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_inq_event ON inquiries(event_date)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL, lead_id INTEGER DEFAULT 0,
        phone TEXT NOT NULL, kind TEXT NOT NULL, purpose TEXT NOT NULL, body TEXT DEFAULT '',
        ok INTEGER NOT NULL, http_code INTEGER DEFAULT 0, response TEXT DEFAULT '', actor TEXT DEFAULT '')");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_wa_lead ON wa_log(lead_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT, lead_id INTEGER NOT NULL, amount REAL NOT NULL,
        paid_on TEXT NOT NULL, mode TEXT DEFAULT '', reference TEXT DEFAULT '', note TEXT DEFAULT '',
        created_at TEXT NOT NULL, actor TEXT DEFAULT '')");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_pay_lead ON payments(lead_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS snippets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, body TEXT NOT NULL, created_at TEXT NOT NULL)");
    if ((int)$pdo->query('SELECT COUNT(*) FROM snippets')->fetchColumn() === 0) {
        $ins = $pdo->prepare('INSERT INTO snippets (title, body, created_at) VALUES (:t, :b, :c)');
        foreach ([
            'Thanks + availability check' => "Namaste {name} 🙏\nThank you for your {category} inquiry for Qazi Touqeer. We are checking availability for {event_date} and will share details shortly.\n— Qazi Club Management",
            'Ask event details' => "Namaste {name}, to share the best quote please send: venue & city, event timing, expected audience and any special requirements. 🎤",
            'Quote shared' => "Hi {name}, the performance fee for your event on {event_date} ({city}) is {fee}. A 50% advance confirms the date. Shall we block it for you?",
            'Follow-up nudge' => "Hi {name}, just following up on your {category} inquiry. Dates are filling fast — would you like us to hold {event_date}?",
            'Booking confirmed' => "🎉 Booking confirmed! Qazi Touqeer is locked for {event_date}. Our team will coordinate the technical rider and travel. Thank you, {name}!",
        ] as $t => $b) {
            $ins->execute([':t' => $t, ':b' => $b, ':c' => now()]);
        }
    }
    // Backfill first response time from existing activity
    $pdo->exec("UPDATE inquiries SET first_response_at = COALESCE((SELECT MIN(a.created_at) FROM activity a
        WHERE a.lead_id = inquiries.id AND a.actor <> 'system'), '') WHERE first_response_at = '' OR first_response_at IS NULL");
    $pdo->exec('PRAGMA user_version = 2');
    $pdo->commit();
}

function migrate_v1(PDO $pdo): void
{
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
    if (!isset($GLOBALS['_crm_settings'])) {
        $GLOBALS['_crm_settings'] = [];
        foreach (db()->query('SELECT k, v FROM settings') as $r) {
            $GLOBALS['_crm_settings'][$r['k']] = $r['v'];
        }
    }
    return $GLOBALS['_crm_settings'][$k] ?? (DEFAULT_SETTINGS[$k] ?? '');
}

function setting_int(string $k): int
{
    return (int)setting($k);
}

function save_setting(string $k, string $v): void
{
    $st = db()->prepare('INSERT INTO settings (k, v) VALUES (:k, :v) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
    $st->execute([':k' => $k, ':v' => $v]);
    if (isset($GLOBALS['_crm_settings'])) {
        $GLOBALS['_crm_settings'][$k] = $v;
    }
}

function h($s): string
{
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * The visitor's real IP. Behind Cloudflare, REMOTE_ADDR is a Cloudflare edge IP, so we use the
 * CF-Connecting-IP header — but only when the request really comes from a Cloudflare range
 * (otherwise anyone could fake the header to dodge rate limits and blocks).
 */
function client_ip(): string
{
    static $ip = null;
    if ($ip !== null) return $ip;
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $cf = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    $ip = ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) && is_cloudflare_ip($remote)) ? $cf : $remote;
    return $ip;
}

/** Cloudflare edge ranges: refreshed monthly into data/cf_ips.txt (bin/geo_update.php); built-in list as fallback. */
function cloudflare_ranges(): array
{
    static $ranges = null;
    if ($ranges !== null) return $ranges;
    $f = CRM_DATA . '/cf_ips.txt';
    $list = is_file($f) ? array_values(array_filter(array_map('trim', file($f) ?: []), fn($l) => str_contains($l, '/'))) : [];
    if (count($list) < 10) {
        $list = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
            '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
    }
    return $ranges = $list;
}

function is_cloudflare_ip(string $ip): bool
{
    foreach (cloudflare_ranges() as $cidr) {
        if (ip_in_cidr($ip, $cidr)) return true;
    }
    return false;
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
    $a = @inet_pton($ip);
    $b = @inet_pton((string)$net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bits = $bits === null ? strlen($a) * 8 : (int)$bits;
    $bytes = intdiv($bits, 8);
    $rem = $bits % 8;
    if ($bytes > 0 && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($rem === 0) return true;
    $mask = chr((0xFF << (8 - $rem)) & 0xFF);
    return ((ord($a[$bytes]) & ord($mask)) === (ord($b[$bytes]) & ord($mask)));
}

/** Refresh Cloudflare's published IP ranges (called by the monthly cron). */
function cloudflare_ranges_update(): string
{
    $all = [];
    foreach (['https://www.cloudflare.com/ips-v4', 'https://www.cloudflare.com/ips-v6'] as $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FAILONERROR => true]);
        $txt = curl_exec($ch);
        curl_close($ch);
        foreach (preg_split('/\s+/', (string)$txt) as $l) if (preg_match('~^[0-9a-f:.]+/\d+$~i', $l)) $all[] = $l;
    }
    if (count($all) < 10) return 'cloudflare ranges: download failed (kept old list)';
    file_put_contents(CRM_DATA . '/cf_ips.txt', implode("\n", $all) . "\n");
    return 'cloudflare ranges: ' . count($all) . ' saved';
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
    // any change on a lead → re-score it (rules instantly on view, AI on the next scoring run)
    try {
        db()->prepare('UPDATE inquiries SET score_dirty = 1 WHERE id = :l')->execute([':l' => $leadId]);
    } catch (Throwable $e) {
        // column may not exist before the v5 migration runs
    }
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
