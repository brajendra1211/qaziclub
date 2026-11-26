<?php
/**
 * QAZI CLUB CRM — ABWPL WhatsApp API client.
 * Endpoints: messages/send-text, messages/send (template), messages/templates, otp/send, otp/verify.
 * Header: X-API-Key. The key lives only in the private SQLite settings table.
 */

function wa_configured(): bool
{
    return setting('wa_enabled') === '1' && setting('wa_api_key') !== '';
}

/** Normalise to what the API expects: 10-digit Indian numbers, otherwise full international digits. */
function wa_phone(string $raw): string
{
    $d = phone_digits($raw);
    if (strlen($d) === 12 && str_starts_with($d, '91')) {
        $d = substr($d, 2);
    } elseif (strlen($d) === 11 && $d[0] === '0') {
        $d = substr($d, 1);
    }
    return $d;
}

function wa_phone_ok(string $d): bool
{
    return (strlen($d) === 10 && preg_match('/^[6-9]/', $d) === 1) || (strlen($d) >= 11 && strlen($d) <= 15);
}

function wa_request(string $method, string $path, ?array $body = null, int $timeout = 12): array
{
    $key = setting('wa_api_key');
    if ($key === '') {
        return ['ok' => false, 'code' => 0, 'data' => null, 'raw' => '', 'error' => 'WhatsApp API key is not set'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0, 'data' => null, 'raw' => '', 'error' => 'PHP curl extension missing'];
    }
    $base = rtrim(setting('wa_base_url') ?: 'https://abwpl.com/api/public', '/');
    if (!preg_match('~^https://[a-z0-9.-]+(/[A-Za-z0-9/_.-]*)?$~i', $base)) {
        return ['ok' => false, 'code' => 0, 'data' => null, 'raw' => '', 'error' => 'API base URL must be https'];
    }
    $ch = curl_init($base . '/' . ltrim($path, '/'));
    $headers = ['X-API-Key: ' . $key, 'Accept: application/json'];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'QaziClub-CRM/2',
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    // Optional: reach the API host via an internal/private IP (same-provider NAT hairpin issue).
    // Hostname, SNI and certificate checks stay the same.
    $rip = setting('wa_resolve_ip');
    if ($rip !== '' && filter_var($rip, FILTER_VALIDATE_IP)) {
        $host = (string)parse_url($base, PHP_URL_HOST);
        $opts[CURLOPT_RESOLVE] = [$host . ':443:' . $rip];
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $explicitFail = is_array($data) && (
        (array_key_exists('success', $data) && $data['success'] === false) ||
        (array_key_exists('verified', $data) && $data['verified'] === false) ||
        (array_key_exists('valid', $data) && $data['valid'] === false)
    );
    $ok = $raw !== false && $code >= 200 && $code < 300 && !$explicitFail;
    $msg = is_array($data) ? (string)($data['message'] ?? $data['error'] ?? '') : '';
    return [
        'ok' => $ok,
        'code' => $code,
        'data' => $data,
        'raw' => is_string($raw) ? mb_substr($raw, 0, 2000) : '',
        'error' => $ok ? '' : ($err !== '' ? $err : ($msg !== '' ? $msg : 'HTTP ' . $code)),
    ];
}

function wa_log_write(int $leadId, string $phone, string $kind, string $purpose, string $body, array $r, string $actor): void
{
    try {
        db()->prepare('INSERT INTO wa_log (created_at, lead_id, phone, kind, purpose, body, ok, http_code, response, actor)
            VALUES (:t, :l, :p, :k, :pu, :b, :ok, :c, :r, :a)')->execute([
            ':t' => now(), ':l' => $leadId, ':p' => $phone, ':k' => $kind, ':pu' => $purpose,
            ':b' => mb_substr($body, 0, 4000), ':ok' => !empty($r['ok']) ? 1 : 0, ':c' => (int)($r['code'] ?? 0),
            ':r' => mb_substr((string)(!empty($r['ok']) ? ($r['raw'] ?? '') : ($r['error'] ?? '')), 0, 1000), ':a' => $actor,
        ]);
    } catch (Throwable $e) {
        error_log('[qazi-crm] wa_log failed: ' . $e->getMessage());
    }
}

function wa_send_text(string $phone, string $message, int $leadId = 0, string $purpose = 'manual', string $actor = 'system'): array
{
    $p = wa_phone($phone);
    $message = trim($message);
    if (!wa_phone_ok($p)) {
        $r = ['ok' => false, 'code' => 0, 'raw' => '', 'error' => 'Invalid phone number'];
    } elseif ($message === '') {
        $r = ['ok' => false, 'code' => 0, 'raw' => '', 'error' => 'Message is empty'];
    } else {
        $r = wa_request('POST', 'messages/send-text', ['phone' => $p, 'message' => mb_substr($message, 0, 4000)]);
    }
    wa_log_write($leadId, $p, 'text', $purpose, $message, $r, $actor);
    return $r;
}

function wa_send_template(string $phone, string $template, array $params, int $leadId = 0, string $purpose = 'manual', string $actor = 'system'): array
{
    $p = wa_phone($phone);
    $template = trim($template);
    $params = array_values(array_map(fn($x) => mb_substr(trim((string)$x), 0, 500), $params));
    if (!wa_phone_ok($p)) {
        $r = ['ok' => false, 'code' => 0, 'raw' => '', 'error' => 'Invalid phone number'];
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{1,120}$/', $template)) {
        $r = ['ok' => false, 'code' => 0, 'raw' => '', 'error' => 'Choose a valid template'];
    } else {
        $r = wa_request('POST', 'messages/send', ['phone' => $p, 'templateName' => $template, 'parameters' => $params]);
    }
    wa_log_write($leadId, $p, 'template', $purpose, $template . ($params ? ' [' . implode(' | ', $params) . ']' : ''), $r, $actor);
    return $r;
}

function wa_otp_send(string $phone, string $actor = 'system'): array
{
    $p = wa_phone($phone);
    $r = wa_phone_ok($p) ? wa_request('POST', 'otp/send', ['phone' => $p]) : ['ok' => false, 'code' => 0, 'raw' => '', 'error' => 'Invalid phone number'];
    wa_log_write(0, $p, 'otp', 'otp_send', '', $r, $actor);
    return $r;
}

function wa_otp_verify(string $phone, string $code, string $actor = 'system'): bool
{
    $p = wa_phone($phone);
    if (!wa_phone_ok($p) || !preg_match('/^\d{4,8}$/', $code)) {
        return false;
    }
    $r = wa_request('POST', 'otp/verify', ['phone' => $p, 'code' => $code]);
    wa_log_write(0, $p, 'otp', 'otp_verify', '', $r, $actor);
    return !empty($r['ok']);
}

/** Approved templates (cached 6 hours). Each: name, language, status, body, params (count of {{n}}). */
function wa_templates(bool $refresh = false): array
{
    $cache = json_decode(setting('wa_templates_cache'), true);
    if (!$refresh && is_array($cache) && isset($cache['at'], $cache['list']) && time() - (int)$cache['at'] < 21600) {
        return ['ok' => true, 'list' => $cache['list'], 'error' => ''];
    }
    $r = wa_request('GET', 'messages/templates', null, 8);
    if (!$r['ok']) {
        $old = is_array($cache['list'] ?? null) ? $cache['list'] : [];
        // remember the failure for 10 minutes so pages don't wait on a broken API every time
        save_setting('wa_templates_cache', json_encode(['at' => time() - 21600 + 600, 'list' => $old, 'err' => $r['error']], JSON_UNESCAPED_UNICODE));
        return ['ok' => false, 'list' => $old, 'error' => $r['error']];
    }
    $d = $r['data'];
    $items = is_array($d) ? ($d['templates'] ?? $d['data'] ?? (array_is_list($d) ? $d : [])) : [];
    if (isset($items['templates']) && is_array($items['templates'])) {
        $items = $items['templates'];
    }
    $list = [];
    foreach ((array)$items as $t) {
        if (is_string($t)) {
            $list[] = ['name' => $t, 'language' => '', 'status' => '', 'body' => '', 'params' => 0];
            continue;
        }
        if (!is_array($t)) continue;
        $name = (string)($t['name'] ?? $t['templateName'] ?? $t['template_name'] ?? '');
        if ($name === '') continue;
        $body = (string)($t['body'] ?? $t['text'] ?? $t['content'] ?? '');
        if ($body === '' && isset($t['components']) && is_array($t['components'])) {
            foreach ($t['components'] as $c) {
                if (is_array($c) && strtoupper((string)($c['type'] ?? '')) === 'BODY') $body = (string)($c['text'] ?? '');
            }
        }
        preg_match_all('/\{\{\s*\d+\s*\}\}/', $body, $m);
        $list[] = [
            'name' => $name,
            'language' => (string)($t['language'] ?? $t['lang'] ?? ''),
            'status' => (string)($t['status'] ?? ''),
            'body' => mb_substr($body, 0, 600),
            'params' => (int)($t['paramCount'] ?? $t['params'] ?? count(array_unique($m[0] ?? []))),
        ];
    }
    save_setting('wa_templates_cache', json_encode(['at' => time(), 'list' => $list], JSON_UNESCAPED_UNICODE));
    return ['ok' => true, 'list' => $list, 'error' => ''];
}

function money_inr($v): string
{
    $v = (float)$v;
    return $v > 0 ? '₹' . number_format($v, 0, '.', ',') : '';
}

/** Placeholder values for messages/templates: {name} {first_name} {category} {event_date} {city} {fee} {id} {phone} */
function lead_vars(array $L): array
{
    $name = trim((string)($L['name'] ?? ''));
    $ev = trim((string)($L['event_date'] ?? ''));
    $ts = $ev !== '' ? strtotime($ev) : false;
    return [
        '{name}' => $name !== '' ? $name : 'there',
        '{first_name}' => $name !== '' ? explode(' ', $name)[0] : 'there',
        '{category}' => trim((string)($L['category'] ?? '')) ?: 'event',
        '{event_date}' => $ts ? date('d M Y', $ts) : 'your event date',
        '{city}' => trim((string)($L['city'] ?? '')) ?: 'your city',
        '{fee}' => money_inr($L['deal_value'] ?? 0) ?: 'shared on call',
        '{id}' => (string)($L['id'] ?? ''),
        '{phone}' => (string)($L['phone'] ?? ''),
    ];
}

function fill_vars(string $tpl, array $L): string
{
    return strtr($tpl, lead_vars($L));
}

function wa_admin_numbers(): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', setting('wa_admin_numbers')) ?: [] as $n) {
        $p = wa_phone($n);
        if (wa_phone_ok($p)) $out[$p] = $p;
    }
    return array_values($out);
}

/** Called after a new, non-spam lead is stored. Never throws. */
function wa_notify_new_lead(array $L, int $id, bool $allowAutoReply = true): void
{
    if (!wa_configured()) {
        return;
    }
    try {
        $L['id'] = $id;
        if (setting('wa_alert_new_lead') === '1') {
            $score = (int)($L['spam_score'] ?? 0);
            $lines = ['🔔 *New lead #' . $id . '* — QAZI CLUB'];
            foreach (['👤' => $L['name'] ?? '', '📞' => $L['phone'] ?? '', '✉️' => $L['email'] ?? '', '🎤' => $L['category'] ?? '',
                      '📅' => $L['event_date'] ?? '', '📍' => $L['city'] ?? '', '👥' => $L['expected_guests'] ?? ''] as $ic => $v) {
                if (trim((string)$v) !== '') $lines[] = $ic . ' ' . trim((string)$v);
            }
            $msg = trim((string)($L['message'] ?? ''));
            if ($msg !== '') $lines[] = '💬 ' . mb_substr(preg_replace('/\s+/', ' ', $msg), 0, 180);
            if ($score >= setting_int('suspect_threshold')) $lines[] = '⚠️ Looks suspicious (score ' . $score . ') — verify first';
            $lines[] = '➡️ https://qaziclub.com/crm/?p=lead&id=' . $id;
            foreach (wa_admin_numbers() as $n) {
                wa_send_text($n, implode("\n", $lines), $id, 'alert');
            }
        }
        if ($allowAutoReply && setting('wa_autoreply') === '1' && (int)($L['spam_score'] ?? 0) < setting_int('suspect_threshold') && wa_phone_ok(wa_phone((string)($L['phone'] ?? '')))) {
            $tpl = setting('wa_autoreply_template');
            if (setting('wa_autoreply_mode') === 'template' && $tpl !== '') {
                $params = array_map(fn($x) => fill_vars(trim($x), $L), array_filter(explode(',', setting('wa_autoreply_params')), fn($x) => trim($x) !== ''));
                $r = wa_send_template((string)$L['phone'], $tpl, $params, $id, 'autoreply');
            } else {
                $r = wa_send_text((string)$L['phone'], fill_vars(setting('wa_autoreply_text'), $L), $id, 'autoreply');
            }
            log_activity($id, 'system', 'whatsapp', $r['ok'] ? 'Auto-reply sent on WhatsApp' : 'Auto-reply failed: ' . $r['error']);
        }
    } catch (Throwable $e) {
        error_log('[qazi-crm] wa_notify_new_lead: ' . $e->getMessage());
    }
}
