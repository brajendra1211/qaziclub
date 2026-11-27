<?php
/**
 * QAZI CLUB — public inquiry API (v2, hardened).
 *  - POST  /api/inquiry.php              → submit a lead (booking / contact / footer forms)
 *  - GET   /api/inquiry.php?action=get_hero → public hero config for the homepage
 * All admin actions moved to the secure panel at /crm/ (session login, not a PIN).
 * Data and logic live outside public_html in /home/qaziclub/crm_private.
 */

require '/home/qaziclub/crm_private/lib/bootstrap.php';
require '/home/qaziclub/crm_private/lib/spam.php';
require '/home/qaziclub/crm_private/lib/mail.php';
require '/home/qaziclub/crm_private/lib/whatsapp.php';
require '/home/qaziclub/crm_private/lib/track.php';
require '/home/qaziclub/crm_private/lib/scoring.php';

$allowedOrigins = ['https://qaziclub.com', 'https://www.qaziclub.com'];
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
header('Vary: Origin');
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function out(array $payload, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$action = (string)($_GET['action'] ?? '');

if ($action === 'get_hero') {
    $hero = hero_read();
    out($hero ? ['success' => true, 'data' => $hero] : ['success' => false, 'message' => 'Using client defaults']);
}

$legacyAdmin = ['list', 'update_status', 'delete', 'export_csv', 'test_email', 'update_hero', 'upload_hero_image'];
if (in_array($action, $legacyAdmin, true)) {
    out(['success' => false, 'error' => 'This admin endpoint was retired. Use the secure CRM panel at https://qaziclub.com/crm/'], 410);
}

if ($method !== 'POST') {
    out(['status' => 'active', 'service' => 'Qazi Club Inquiry API v2']);
}

// ---- Read & normalise input -------------------------------------------------
$raw = (string)file_get_contents('php://input', false, null, 0, 32768);
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}
$field = function (int $max, string ...$keys) use ($data): string {
    foreach ($keys as $k) {
        if (isset($data[$k]) && is_scalar($data[$k]) && trim((string)$data[$k]) !== '') {
            $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$data[$k]) ?? '');
            return mb_substr($v, 0, $max);
        }
    }
    return '';
};

$L = [
    'source'           => $field(120, 'source') ?: 'Website Inquiry',
    'name'             => $field(120, 'name', 'repName'),
    'email'            => $field(160, 'email'),
    'phone'            => $field(40, 'phone'),
    'city'             => $field(120, 'city', 'address'),
    'category'         => $field(120, 'category', 'subject') ?: 'General Inquiry',
    'event_date'       => $field(40, 'event_date', 'perfDate'),
    'slot_or_duration' => $field(120, 'slot_or_duration', 'time_slot', 'timeSlot'),
    'expected_guests'  => $field(60, 'expected_guests', 'expectedGuests'),
    'budget'           => $field(60, 'budget', 'currency'),
    'message'          => $field(5000, 'message', 'notes'),
];
$org = $field(200, 'org_name', 'orgName');
if ($org !== '') {
    $L['message'] = 'Entity/Organization: ' . $org . ($L['message'] !== '' ? "\n\n" . $L['message'] : '');
}

if ($L['name'] === '' && $L['email'] === '' && $L['phone'] === '') {
    out(['success' => false, 'error' => 'Please provide at least Name, Email or Phone'], 400);
}

try {
    $pdo = db();
    $ip = client_ip();

    // ---- Per-IP rate limit ---------------------------------------------------
    $rl = $pdo->prepare("SELECT
            SUM(CASE WHEN created_at >= :s1 THEN 1 ELSE 0 END) AS h1,
            SUM(CASE WHEN created_at >= :s24 THEN 1 ELSE 0 END) AS h24
        FROM inquiries WHERE ip_address = :ip");
    $rl->execute([':ip' => $ip, ':s1' => date('Y-m-d H:i:s', time() - 3600), ':s24' => date('Y-m-d H:i:s', time() - 86400)]);
    $rc = $rl->fetch() ?: [];
    if ((int)($rc['h1'] ?? 0) >= max(1, setting_int('rate_limit_hour')) || (int)($rc['h24'] ?? 0) >= max(1, setting_int('rate_limit_day'))) {
        junk_count('rate_limited');
        out(['success' => false, 'error' => 'Too many requests from your network. Please try again later or WhatsApp us.'], 429);
    }

    // ---- Junk scoring ----------------------------------------------------------
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
    $referer = mb_substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 400);
    $honeypot = $field(200, 'website', 'hp', 'company_url', 'fax');
    $geo = geo_lookup($ip);
    $leadGeo = json_encode(['geo' => $geo, 'device' => ua_parse($ua)], JSON_UNESCAPED_UNICODE);
    [$score, $reasons, $dup] = lead_spam_score($L, [
        'live' => true, 'ua' => $ua, 'origin' => $origin, 'referer' => $referer,
        'honeypot' => $honeypot, 'ip' => $ip, 'check_mx' => true, 'datacenter' => (int)$geo['datacenter'],
    ], $pdo);
    $isSpam = $score >= setting_int('spam_threshold');
    $now = now();

    $st = $pdo->prepare("INSERT INTO inquiries
        (source, name, email, phone, city, category, event_date, slot_or_duration, expected_guests, budget, message,
         status, notes, ip_address, created_at, priority, spam_score, spam_reasons, is_duplicate, updated_at, user_agent, referer, geo)
        VALUES (:source, :name, :email, :phone, :city, :category, :event_date, :slot, :guests, :budget, :message,
         :status, '', :ip, :now, 'normal', :score, :reasons, :dup, :now, :ua, :ref, :geo)");
    $st->execute([
        ':geo' => $leadGeo,
        ':source' => $L['source'], ':name' => $L['name'], ':email' => $L['email'], ':phone' => $L['phone'],
        ':city' => $L['city'], ':category' => $L['category'], ':event_date' => $L['event_date'],
        ':slot' => $L['slot_or_duration'], ':guests' => $L['expected_guests'], ':budget' => $L['budget'],
        ':message' => $L['message'], ':status' => $isSpam ? 'spam' : 'new', ':ip' => $ip, ':now' => $now,
        ':score' => $score, ':reasons' => implode("\n", $reasons), ':dup' => $dup ? 1 : 0, ':ua' => $ua, ':ref' => $referer,
    ]);
    $id = (int)$pdo->lastInsertId();
    if ($isSpam) junk_count('form_spam');
    log_activity($id, 'system', 'created', 'Lead received via "' . $L['source'] . '" — junk score ' . $score . ($isSpam ? ' → moved to Spam' : ''));

    // ---- Reply to the visitor first (same response for spam and real leads so bots learn nothing)
    $isContactMsg = stripos($L['source'], 'contact') !== false || stripos($L['source'], 'footer') !== false;
    $json = json_encode([
        'success' => true,
        'message' => $isContactMsg ? 'Your message has been received. Our team will contact you shortly.' : 'Your booking inquiry has been recorded. Our team will contact you shortly.',
        'email_sent' => !$isSpam,
        'id' => $id,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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

    // ---- Notifications (after the browser already has its answer) ----------
    if (!$isSpam) {
        $mode = setting('notify_mode');
        $isContact = $isContactMsg || $L['event_date'] === '';
        if ($mode === 'all' || ($mode === 'contact' && $isContact)) {
            send_lead_notification($L + ['spam_score' => $score], $id);
        }
        wa_notify_new_lead($L + ['spam_score' => $score], $id);
        score_lead($id, true); // Hot / Warm / Cold (rules + AI), alerts the team when Hot
    }
    exit;
} catch (Throwable $e) {
    error_log('[qazi-crm] inquiry insert failed: ' . $e->getMessage());
    out(['success' => false, 'error' => 'Temporary problem saving your inquiry. Please WhatsApp us or try again.'], 500);
}
