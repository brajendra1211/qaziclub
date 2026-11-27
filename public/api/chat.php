<?php
/**
 * QAZI CLUB — website chat endpoint for the AI assistant.
 *  GET  ?action=config                       → widget config (no secrets)
 *  GET  ?action=history&token=…              → visible messages of this chat
 *  GET  ?action=poll&token=…&after=ID&page=… → new messages; marks visitor online; AI takes back unanswered chats
 *  POST {action:"send", token, text, page, ctx} → send a message, get the reply
 *  POST {action:"event", token, type}        → widget events (opened / closed / chip)
 * Logic and data live in /home/qaziclub/crm_private.
 */

require '/home/qaziclub/crm_private/lib/bootstrap.php';
require_once '/home/qaziclub/crm_private/lib/ai.php';

$allowed = ['https://qaziclub.com', 'https://www.qaziclub.com'];
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (in_array($origin, $allowed, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
header('Vary: Origin');
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function jout(array $p, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function visible_msgs(int $sid, int $after = 0): array
{
    $names = [];
    foreach (rows_ai('SELECT username, display_name FROM users') as $u) {
        $names[$u['username']] = $u['display_name'] !== '' ? explode(' ', $u['display_name'])[0] . ' · Qazi Club team' : 'Qazi Club team';
    }
    $out = [];
    foreach (rows_ai("SELECT id, role, body, actor FROM chat_messages WHERE session_id = :s AND id > :a AND role IN ('user','assistant','human','note') ORDER BY id ASC LIMIT 80", [':s' => $sid, ':a' => $after]) as $m) {
        $out[] = [
            'id' => (int)$m['id'], 'role' => $m['role'], 'text' => $m['body'],
            'name' => $m['role'] === 'human' ? ($names[$m['actor']] ?? 'Qazi Club team') : ($m['role'] === 'assistant' ? (setting('ai_persona') ?: 'Assistant') : ''),
        ];
    }
    return $out;
}

function wa_contact_link(): string
{
    $wa = wa_phone(setting('ai_contact_whatsapp'));
    return wa_phone_ok($wa) ? 'https://wa.me/' . (strlen($wa) === 10 ? '91' . $wa : $wa) : '';
}

/** Whitelist + size-cap the context the widget sends (language, timezone, screen, referrer, UTM, page trail). */
function clean_client($c): array
{
    if (!is_array($c)) return [];
    $s = fn($v, int $n) => is_scalar($v) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$v) ?? ''), 0, $n) : '';
    $out = [
        'vid' => preg_match('/^[a-f0-9]{16,40}$/', (string)($c['vid'] ?? '')) ? (string)$c['vid'] : '',
        'visits' => max(1, min(9999, (int)($c['visits'] ?? 1))),
        'lang' => $s($c['lang'] ?? '', 40), 'tz' => $s($c['tz'] ?? '', 60), 'screen' => $s($c['screen'] ?? '', 20), 'vp' => $s($c['vp'] ?? '', 20),
        'ref' => $s($c['ref'] ?? '', 300), 'landing' => $s($c['landing'] ?? '', 300), 'first_seen' => $s($c['first_seen'] ?? '', 30),
        'utm' => [], 'trail' => [],
    ];
    foreach (['source', 'medium', 'campaign', 'term', 'content', 'gclid', 'fbclid'] as $k) {
        if (!empty($c['utm'][$k])) $out['utm'][$k] = $s($c['utm'][$k], 120);
    }
    foreach (array_slice((array)($c['trail'] ?? []), -30) as $x) {
        if (is_array($x) && isset($x['p'], $x['t'])) $out['trail'][] = ['p' => $s($x['p'], 200), 't' => $s($x['t'], 30)];
    }
    return $out;
}

/** If the team took over but hasn't answered the visitor in time, the AI answers. Atomic claim prevents doubles. */
function chat_maybe_takeback(array &$sess): void
{
    $secs = setting_int('chat_takeback_secs');
    if ($secs <= 0 || !ai_configured() || $sess['mode'] !== 'human' || (string)$sess['pending_since'] === '') return;
    if (time() - (int)strtotime((string)$sess['pending_since']) < $secs) return;
    $st = db()->prepare("UPDATE chat_sessions SET pending_since = '', mode = 'bot' WHERE id = :id AND pending_since = :p AND mode = 'human'");
    $st->execute([':id' => $sess['id'], ':p' => $sess['pending_since']]);
    if ($st->rowCount() !== 1) return;
    $sess['pending_since'] = '';
    $sess['mode'] = 'bot';
    $sid = (int)$sess['id'];
    chat_add_message($sid, 'trace', "⏱ No team reply within {$secs}s — the AI assistant answered and is handling the chat again.", 'system');
    chat_add_message($sid, 'note', (setting('ai_persona') ?: 'Our assistant') . ' (virtual assistant) is replying while the team is busy.', 'system');
    $res = ai_run_turn($sess, null);
    if ($res['reply'] !== '') chat_add_message($sid, 'assistant', $res['reply'], $res['ok'] ? 'ai' : 'fallback', (string)$res['meta']);
}

/** Flush the JSON answer to the browser, then run notifications. */
function respond_then_finish(array $payload): never
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    http_response_code(200);
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;
    ignore_user_abort(true);
    @set_time_limit(90);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        while (ob_get_level() > 0) @ob_end_flush();
        flush();
    }
    ai_run_after();
    exit;
}

function team_online(array $sess): bool
{
    return (string)$sess['admin_seen'] !== '' && time() - (int)strtotime((string)$sess['admin_seen']) < 30;
}

try {
    $action = (string)($_GET['action'] ?? '');

    if ($method === 'GET' && $action === 'config') {
        $chips = array_values(array_filter(array_map('trim', explode("\n", setting('ai_chips')))));
        jout([
            'enabled' => ai_configured(),
            'persona' => setting('ai_persona') ?: 'Assistant',
            'greeting' => setting('ai_greeting'),
            'chips' => array_slice($chips, 0, 6),
            'whatsapp' => wa_contact_link(),
        ]);
    }

    if ($method === 'GET' && in_array($action, ['history', 'poll'], true)) {
        $sess = chat_session_by_token((string)($_GET['token'] ?? ''));
        if (!$sess) jout(['messages' => [], 'mode' => 'bot']);
        $page = mb_substr((string)($_GET['page'] ?? ''), 0, 200);
        chat_session_set($sess, ['last_seen' => now()] + ($page !== '' ? ['page' => $page] : []));
        if ($action === 'poll') chat_maybe_takeback($sess);
        jout(['messages' => visible_msgs((int)$sess['id'], max(0, (int)($_GET['after'] ?? 0))), 'mode' => $sess['mode'], 'team_online' => team_online($sess)]);
    }

    if ($method !== 'POST') {
        jout(['error' => 'Not found'], 404);
    }
    if (!in_array($origin, $allowed, true)) {
        jout(['error' => 'Forbidden'], 403);
    }
    $raw = (string)file_get_contents('php://input', false, null, 0, 16000);
    $data = json_decode($raw, true);
    if (!is_array($data)) jout(['error' => 'Bad request'], 400);

    if (($data['action'] ?? '') === 'event') {
        $sess = chat_session_by_token((string)($data['token'] ?? ''));
        $type = (string)($data['type'] ?? '');
        if ($sess && in_array($type, ['opened', 'closed', 'chip', 'teaser_shown', 'page'], true)) {
            chat_event((int)$sess['id'], $type, ['v' => mb_substr((string)($data['value'] ?? ''), 0, 120), 'page' => mb_substr((string)($data['page'] ?? ''), 0, 200)]);
            chat_session_set($sess, ['last_seen' => now()]);
        }
        jout(['ok' => true]);
    }

    if (!ai_configured()) {
        jout(['error' => 'The assistant is offline right now.'], 503);
    }
    $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)($data['text'] ?? '')) ?? '');
    $text = mb_substr($text, 0, 1000);
    if ($text === '') jout(['error' => 'Empty message'], 400);

    $ip = client_ip();
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
    $page = mb_substr((string)($data['page'] ?? ''), 0, 200);
    $client = clean_client($data['ctx'] ?? []);
    $token = (string)($data['token'] ?? '');
    $sess = chat_session_by_token($token);

    // ---- abuse limits
    $recent = (int)rows_ai("SELECT COUNT(*) c FROM chat_messages m JOIN chat_sessions s ON s.id = m.session_id
        WHERE s.ip = :ip AND m.role = 'user' AND m.created_at >= :t", [':ip' => $ip, ':t' => date('Y-m-d H:i:s', time() - 600)])[0]['c'];
    if ($recent >= 25) {
        junk_count('chat_rate_limited');
        jout(['error' => 'You are sending messages too quickly. Please wait a few minutes.'], 429);
    }
    if (!$sess) {
        $todaySess = (int)rows_ai('SELECT COUNT(*) c FROM chat_sessions WHERE ip = :ip AND created_at >= :t', [':ip' => $ip, ':t' => date('Y-m-d') . ' 00:00:00'])[0]['c'];
        if ($todaySess >= 15) {
            junk_count('chat_rate_limited');
            jout(['error' => 'Too many new chats from your network today. Please use the booking form.'], 429);
        }
        $token = bin2hex(random_bytes(24));
        $sess = chat_session_create($token, ['ip' => $ip, 'ua' => $ua, 'page' => $page, 'client' => $client]);
    } else {
        chat_update_trail($sess, $client['trail'], $page);
    }
    $sid = (int)$sess['id'];
    $uid = chat_add_message($sid, 'user', $text);
    db()->prepare('UPDATE chat_messages SET page = :p WHERE id = :id')->execute([':p' => $page, ':id' => $uid]);
    chat_session_set($sess, ['user_msgs' => (int)$sess['user_msgs'] + 1, 'last_at' => now(), 'last_seen' => now()]);
    $userMsg = ['id' => $uid, 'role' => 'user', 'text' => $text, 'name' => ''];

    // ---- a team member is handling this chat: store, wait for them (AI answers later if they don't)
    if ($sess['mode'] === 'human') {
        chat_history_append($sess, [['role' => 'user', 'content' => $text]]);
        chat_session_set($sess, ['admin_unread' => (int)$sess['admin_unread'] + 1] + ((string)$sess['pending_since'] === '' ? ['pending_since' => now()] : []));
        respond_then_finish(['token' => $token, 'messages' => [$userMsg], 'mode' => 'human', 'team_online' => team_online($sess)]);
    }

    // ---- canned replies (no AI call): blocked sender, junk chat, caps
    $wa = wa_contact_link();
    $canned = '';
    $blocked = (int)rows_ai("SELECT COUNT(*) c FROM blocklist WHERE kind = 'ip' AND value = :ip", [':ip' => $ip])[0]['c'] > 0;
    if ($blocked || in_array($sess['verdict'], AI_JUNK_VERDICTS, true)) {
        junk_count('chat_junk_reply');
        $canned = 'Thanks for reaching out. For bookings, please use the form at https://qaziclub.com/book-me/ and our team will get in touch.';
    } elseif ((int)$sess['user_msgs'] > max(5, setting_int('ai_session_cap')) || ai_calls_today() >= max(10, setting_int('ai_daily_cap'))) {
        $canned = "Thanks! To take this forward quickly, please share your details on the booking form at https://qaziclub.com/book-me/" . ($wa ? " or message us on WhatsApp: $wa" : '') . '.';
        if ((int)$sess['needs_human'] === 0) chat_session_set($sess, ['needs_human' => 1]);
    }
    if ($canned !== '') {
        chat_history_append($sess, [['role' => 'user', 'content' => $text], ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $canned]]]]);
        chat_add_message($sid, 'trace', $blocked ? '🚫 Blocked IP — sent a short reply without AI.' : (in_array($sess['verdict'], AI_JUNK_VERDICTS, true) ? '🗑 Junk chat — sent a short reply without AI.' : '🧯 Message/day limit reached — sent the booking-form reply without AI.'), 'system');
        $aid = chat_add_message($sid, 'assistant', $canned, 'auto');
        jout(['token' => $token, 'messages' => [$userMsg, ['id' => $aid, 'role' => 'assistant', 'text' => $canned, 'name' => setting('ai_persona')]], 'mode' => 'bot']);
    }

    // ---- the AI turn
    $res = ai_run_turn($sess, $text);
    $aid = chat_add_message($sid, 'assistant', $res['reply'], $res['ok'] ? 'ai' : 'fallback', (string)$res['meta']);
    respond_then_finish([
        'token' => $token,
        'messages' => [$userMsg, ['id' => $aid, 'role' => 'assistant', 'text' => $res['reply'], 'name' => setting('ai_persona')]],
        'mode' => 'bot',
    ]);
} catch (\Throwable $e) {
    error_log('[qazi-chat] ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    jout(['error' => 'Something went wrong. Please try again or use the booking form.'], 500);
}
