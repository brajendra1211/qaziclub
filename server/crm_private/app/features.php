<?php
/**
 * QAZI CLUB CRM — v2 features: WhatsApp, 2FA, team & roles, payments, quotation,
 * calendar with clash detection, pipeline board, reports.
 * Included by panel.php after its helpers are defined.
 */

require_once __DIR__ . '/../lib/whatsapp.php';

const PAY_MODES = ['upi' => 'UPI', 'bank' => 'Bank transfer', 'cash' => 'Cash', 'card' => 'Card', 'cheque' => 'Cheque', 'other' => 'Other'];
const BOARD_COLUMNS = ['new', 'contacted', 'follow_up', 'negotiation', 'booked'];
const ADMIN_ACTIONS = [
    'hero_save', 'hero_upload', 'settings_save', 'block_add', 'block_remove', 'rescore_all', 'purge_spam', 'backup_now',
    'test_email', 'lead_block', 'wa_settings_save', 'wa_test', 'wa_test_send', 'snippet_add', 'snippet_delete',
    'payment_delete', 'user_add', 'user_update', 'user_reset_pw', 'user_delete', 'score_all', 'site_contact_save',
];
const ADMIN_PAGES = ['website', 'settings', 'reports', 'team', 'export', 'ai'];

function is_admin(?array $u): bool
{
    return $u !== null && (($u['role'] ?? 'admin') === 'admin');
}

function mark_first_response(int $id): void
{
    db()->prepare("UPDATE inquiries SET first_response_at = :t WHERE id = :id AND (first_response_at = '' OR first_response_at IS NULL)")
        ->execute([':t' => now(), ':id' => $id]);
}

function paid_total(int $id): float
{
    return (float)scalar('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE lead_id = :id', [':id' => $id]);
}

/** Other booked / negotiating leads on the same event date. */
function date_clashes(string $date, int $excludeId): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
        return [];
    }
    return rows("SELECT id, name, status, city, category FROM inquiries WHERE is_deleted = 0
        AND status IN ('booked','completed','negotiation') AND substr(event_date, 1, 10) = :d AND id <> :id
        ORDER BY CASE status WHEN 'booked' THEN 0 WHEN 'completed' THEN 1 ELSE 2 END", [':d' => substr($date, 0, 10), ':id' => $excludeId]);
}

function random_password(): string
{
    $a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $s = '';
    for ($i = 0; $i < 18; $i++) {
        $s .= $a[random_int(0, strlen($a) - 1)];
    }
    return substr($s, 0, 6) . '-' . substr($s, 6, 6) . '-' . substr($s, 12, 6);
}

function make_backup_codes(): array
{
    $a = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codes = [];
    for ($n = 0; $n < 8; $n++) {
        $c = '';
        for ($i = 0; $i < 8; $i++) $c .= $a[random_int(0, strlen($a) - 1)];
        $codes[] = substr($c, 0, 4) . '-' . substr($c, 4);
    }
    return $codes;
}

function bump_pw_version(int $uid): string
{
    $v = (string)((int)pw_version($uid) + 1);
    save_setting('pwv_' . $uid, $v);
    return $v;
}

function active_admins_except(int $uid): int
{
    return (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> :id", [':id' => $uid]);
}

function user_options(string $current): string
{
    $o = '<option value="">— Unassigned —</option>';
    $seen = false;
    foreach (rows('SELECT username, display_name FROM users WHERE is_active = 1 ORDER BY username') as $u) {
        $label = $u['display_name'] !== '' ? $u['display_name'] . ' (' . $u['username'] . ')' : $u['username'];
        $sel = $current === $u['username'];
        $seen = $seen || $sel;
        $o .= '<option value="' . h($u['username']) . '"' . ($sel ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    if ($current !== '' && !$seen) {
        $o .= '<option value="' . h($current) . '" selected>' . h($current) . '</option>';
    }
    return $o;
}

/** Finish a successful login (after password, and after 2FA when enabled). */
function complete_login(array $u): never
{
    $ip = client_ip();
    session_regenerate_id(true);
    $_SESSION = [
        'uid' => (int)$u['id'], 'born' => time(), 'last' => time(), 'uah' => uah(),
        'pwv' => pw_version((int)$u['id']), 'csrf' => bin2hex(random_bytes(32)),
        'prev_login' => [(string)$u['last_login_at'], (string)$u['last_login_ip']],
    ];
    db()->prepare('UPDATE users SET last_login_at = :t, last_login_ip = :ip WHERE id = :id')->execute([':t' => now(), ':ip' => $ip, ':id' => $u['id']]);
    audit((string)$u['username'], 'login');
    redirect('./');
}

// ================================================================= 2FA login step
function twofa_page(): void
{
    $pend = $_SESSION['pending'] ?? null;
    if (!$pend || time() - (int)$pend['at'] > 600) {
        unset($_SESSION['pending']);
        flash('error', 'Verification expired. Please sign in again.');
        redirect('./?p=login');
    }
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $u = rows('SELECT * FROM users WHERE id = :id AND is_active = 1', [':id' => (int)$pend['uid']])[0] ?? null;
    if (!$u) {
        unset($_SESSION['pending']);
        redirect('./?p=login');
    }
    if ($isPost) {
        csrf_check();
        if (pv('resend') === '1') {
            if (time() - (int)($pend['sent'] ?? 0) < 60) {
                flash('error', 'Please wait a minute before asking for a new code.');
            } else {
                $r = wa_otp_send((string)$u['phone'], (string)$u['username']);
                $_SESSION['pending']['sent'] = time();
                flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'A new code was sent on WhatsApp.' : 'Could not send code: ' . $r['error'] . '. Use a backup code.');
            }
            redirect('./?p=2fa');
        }
        $_SESSION['pending']['tries'] = (int)($pend['tries'] ?? 0) + 1;
        if ($_SESSION['pending']['tries'] > 5) {
            unset($_SESSION['pending']);
            db()->prepare('INSERT INTO login_attempts (ip, username, success, created_at, user_agent) VALUES (:ip, :u, 0, :t, :ua)')
                ->execute([':ip' => client_ip(), ':u' => $u['username'], ':t' => now(), ':ua' => '2FA: too many wrong codes']);
            flash('error', 'Too many wrong codes. Sign in again.');
            redirect('./?p=login');
        }
        $code = strtoupper(preg_replace('/\s+/', '', pv('code')));
        $ok = false;
        if (preg_match('/^\d{4,8}$/', $code)) {
            $ok = wa_otp_verify((string)$u['phone'], $code, (string)$u['username']);
        } elseif (preg_match('/^[A-Z0-9]{4}-?[A-Z0-9]{4}$/', $code)) {
            $code = substr($code, 0, 4) . '-' . substr(str_replace('-', '', $code), 4);
            $hashes = json_decode((string)$u['backup_codes'], true) ?: [];
            foreach ($hashes as $i => $hc) {
                if (password_verify($code, (string)$hc)) {
                    unset($hashes[$i]);
                    db()->prepare('UPDATE users SET backup_codes = :b WHERE id = :id')->execute([':b' => json_encode(array_values($hashes)), ':id' => $u['id']]);
                    audit((string)$u['username'], 'backup_code_used', count($hashes) . ' left');
                    $ok = true;
                    break;
                }
            }
        }
        if ($ok) {
            unset($_SESSION['pending']);
            complete_login($u);
        }
        audit((string)$u['username'], '2fa_failed');
        flash('error', 'That code is not correct.');
        redirect('./?p=2fa');
    }
    $masked = str_repeat('•', max(0, strlen((string)$u['phone']) - 4)) . substr((string)$u['phone'], -4);
    $body = '<div class="auth-card"><div class="auth-lock">📱</div><h1>Verify it’s you</h1><p class="muted">We sent a WhatsApp code to ' . h($masked) . '</p>'
        . '<form method="post" action="./?p=2fa" class="stack" autocomplete="off">' . csrf_field()
        . '<label>WhatsApp code or backup code<input name="code" required inputmode="text" autocomplete="one-time-code" maxlength="12" autofocus placeholder="123456"></label>'
        . '<button class="btn btn-gold btn-block" type="submit">Verify &amp; sign in</button></form>'
        . '<form method="post" action="./?p=2fa">' . csrf_field() . '<input type="hidden" name="resend" value="1"><button class="btn btn-ghost btn-sm" type="submit">Resend code</button></form>'
        . '<p class="tiny muted">No phone? Use one of your backup codes (format ABCD-1234).</p><a class="tiny" href="./?p=login">← Start over</a></div>';
    layout('Verify', $body, '', null);
}

// ================================================================= POST actions
function feat_post(string $do, array $user, string $actor): void
{
    $pdo = db();
    $uid = (int)$user['id'];
    switch ($do) {

        case 'site_contact_save': {
            $phone = phone_digits(pv('site_phone'));
            $wa = phone_digits(pv('site_whatsapp'));
            $email = pv('site_email');
            if ($phone !== '' && (strlen($phone) < 8 || strlen($phone) > 15)) { flash('error', 'Phone number looks invalid.'); redirect(back_url()); }
            if ($wa !== '' && !wa_phone_ok(wa_phone($wa))) { flash('error', 'WhatsApp number looks invalid.'); redirect(back_url()); }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('error', 'Email looks invalid.'); redirect(back_url()); }
            save_setting('site_phone', $phone);
            save_setting('site_whatsapp', $wa);
            save_setting('site_email', $email);
            foreach (['site_topbar', 'site_bar', 'site_popup', 'site_desktop_book'] as $k) save_setting($k, pv($k) === '1' ? '1' : '0');
            audit($actor, 'site_contact_save');
            flash('ok', 'Website contact buttons saved. Visitors see the change within 2 minutes.');
            redirect(back_url());
        }

        case 'lead_rescore_ai': {
            $id = (int)pv('id');
            $r = score_lead($id, true);
            if (!$r) {
                flash('error', 'Only open leads (New → Negotiation) are scored.');
            } else {
                flash('ok', 'Lead score: ' . strtoupper($r['temp']) . ' ' . $r['score'] . '/100' . ($r['ai'] !== null ? ' (AI ' . $r['ai'] . ', rules ' . $r['rule'] . ')' : ' (rules only — AI unavailable or daily limit reached)') . '.');
            }
            redirect(back_url());
        }

        case 'score_all': {
            $ids = array_column(rows("SELECT id FROM inquiries WHERE is_deleted = 0 AND status IN ('new','contacted','follow_up','negotiation') ORDER BY id DESC LIMIT 60"), 'id');
            $n = 0;
            $ai = 0;
            foreach ($ids as $lid) {
                $r = score_lead((int)$lid, true);
                if ($r) { $n++; if ($r['ai'] !== null) $ai++; }
            }
            audit($actor, 'score_all', "$n leads, $ai by AI");
            flash('ok', "Scored $n open lead(s) — $ai with AI. 🔥 Hot: " . (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND lead_temp = 'hot'") . ', 🌤 Warm: ' . (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND lead_temp = 'warm'") . ', ❄ Cold: ' . (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND lead_temp = 'cold'") . '.');
            redirect(back_url());
        }

        case 'wa_send': {
            $id = (int)pv('id');
            $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
            if (!$L) { flash('error', 'Lead not found.'); redirect(back_url()); }
            if (!wa_configured()) { flash('error', 'WhatsApp is not connected yet. An admin must add the API key in Settings → WhatsApp.'); redirect(back_url()); }
            if (pv('mode') === 'template') {
                $tpl = pv('template');
                $params = array_values(array_filter(array_map(fn($x) => fill_vars(trim($x), $L), explode('|', (string)($_POST['params'] ?? ''))), fn($x) => $x !== ''));
                $r = wa_send_template((string)$L['phone'], $tpl, $params, $id, 'manual', $actor);
                $desc = 'template “' . $tpl . '”' . ($params ? ' (' . implode(', ', $params) . ')' : '');
            } else {
                $msg = fill_vars(mb_substr((string)($_POST['message'] ?? ''), 0, 4000), $L);
                $r = wa_send_text((string)$L['phone'], $msg, $id, 'manual', $actor);
                $desc = $msg;
            }
            if ($r['ok']) {
                log_activity($id, $actor, 'whatsapp', 'WhatsApp sent: ' . $desc);
                mark_first_response($id);
                if ($L['status'] === 'new') {
                    $pdo->prepare("UPDATE inquiries SET status = 'contacted', updated_at = :t WHERE id = :id")->execute([':t' => now(), ':id' => $id]);
                    log_activity($id, $actor, 'update', 'Status: New → Contacted');
                }
                flash('ok', 'WhatsApp message sent to ' . $L['phone'] . '.');
            } else {
                log_activity($id, $actor, 'whatsapp', 'WhatsApp failed: ' . $r['error']);
                flash('error', 'WhatsApp not sent: ' . $r['error']);
            }
            redirect(back_url());
        }

        case 'wa_settings_save': {
            $nums = [];
            $bad = [];
            foreach (preg_split('/[\s,;]+/', pv('wa_admin_numbers')) ?: [] as $n) {
                if ($n === '') continue;
                $p = wa_phone($n);
                if (wa_phone_ok($p)) {
                    $nums[$p] = $p;
                } else {
                    $bad[] = $n;
                }
            }
            $base = pv('wa_base_url') ?: 'https://abwpl.com/api/public';
            if (!preg_match('~^https://[a-z0-9.-]+(/[A-Za-z0-9/_.-]*)?$~i', $base)) {
                flash('error', 'API base URL must start with https://');
                redirect(back_url());
            }
            $tpl = pv('wa_autoreply_template');
            save_setting('wa_enabled', pv('wa_enabled') === '1' ? '1' : '0');
            save_setting('wa_base_url', rtrim($base, '/'));
            $rip = pv('wa_resolve_ip');
            if ($rip !== '' && !filter_var($rip, FILTER_VALIDATE_IP)) {
                flash('error', 'Internal IP is not a valid IP address.');
                redirect(back_url());
            }
            save_setting('wa_resolve_ip', $rip);
            save_setting('wa_admin_numbers', implode(', ', $nums));
            save_setting('wa_alert_new_lead', pv('wa_alert_new_lead') === '1' ? '1' : '0');
            save_setting('wa_autoreply', pv('wa_autoreply') === '1' ? '1' : '0');
            save_setting('wa_autoreply_mode', pv('wa_autoreply_mode') === 'template' ? 'template' : 'text');
            save_setting('wa_autoreply_text', mb_substr(trim(str_replace("\r", '', (string)($_POST['wa_autoreply_text'] ?? ''))), 0, 1000));
            save_setting('wa_autoreply_template', preg_match('/^[A-Za-z0-9_.-]{0,120}$/', $tpl) ? $tpl : '');
            save_setting('wa_autoreply_params', mb_substr(pv('wa_autoreply_params'), 0, 300));
            save_setting('wa_daily_digest', pv('wa_daily_digest') === '1' ? '1' : '0');
            $key = trim((string)($_POST['wa_api_key'] ?? ''));
            $keyMsg = '';
            if (pv('wa_key_clear') === '1') {
                save_setting('wa_api_key', '');
                audit($actor, 'wa_key_removed');
                $keyMsg = ' API key removed.';
            } elseif ($key !== '') {
                if (!preg_match('/^[\x21-\x7E]{8,400}$/', $key)) {
                    flash('error', 'That API key does not look valid (no spaces, at least 8 characters).');
                    redirect(back_url());
                }
                save_setting('wa_api_key', $key);
                save_setting('wa_templates_cache', '');
                audit($actor, 'wa_key_updated', '…' . substr($key, -4));
                $t = wa_templates(true);
                $keyMsg = $t['ok'] ? ' Key verified ✓ (' . count($t['list']) . ' templates).' : ' Key saved but the test failed: ' . $t['error'];
            }
            audit($actor, 'wa_settings_save');
            flash($bad ? 'error' : 'ok', 'WhatsApp settings saved.' . $keyMsg . ($bad ? ' Ignored invalid numbers: ' . implode(', ', $bad) : ''));
            redirect(back_url());
        }

        case 'wa_test': {
            $t = wa_templates(true);
            flash($t['ok'] ? 'ok' : 'error', $t['ok'] ? 'Connected to WhatsApp API ✓ — ' . count($t['list']) . ' template(s) found.' : 'Connection failed: ' . $t['error']);
            redirect(back_url());
        }

        case 'wa_test_send': {
            $nums = wa_admin_numbers();
            if (!$nums) { flash('error', 'Add at least one admin WhatsApp number first.'); redirect(back_url()); }
            $ok = 0;
            $err = '';
            foreach ($nums as $n) {
                $r = wa_send_text($n, "✅ Test message from QAZI CLUB CRM\n" . date('d M Y, h:i A') . "\nNew-lead alerts will arrive on this number.", 0, 'test', $actor);
                if ($r['ok']) {
                    $ok++;
                } else {
                    $err = $r['error'];
                }
            }
            flash($ok === count($nums) ? 'ok' : 'error', "Test sent to $ok of " . count($nums) . ' number(s).' . ($err ? ' Error: ' . $err : ''));
            redirect(back_url());
        }

        case 'snippet_add': {
            $t = mb_substr(pv('title'), 0, 80);
            $b = mb_substr(trim(str_replace("\r", '', (string)($_POST['body'] ?? ''))), 0, 1500);
            if ($t === '' || $b === '') { flash('error', 'Title and message are required.'); redirect(back_url()); }
            $pdo->prepare('INSERT INTO snippets (title, body, created_at) VALUES (:t, :b, :c)')->execute([':t' => $t, ':b' => $b, ':c' => now()]);
            flash('ok', 'Quick reply added.');
            redirect(back_url());
        }

        case 'snippet_delete': {
            $pdo->prepare('DELETE FROM snippets WHERE id = :id')->execute([':id' => (int)pv('id')]);
            flash('ok', 'Quick reply deleted.');
            redirect(back_url());
        }

        case 'payment_add': {
            $id = (int)pv('id');
            $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
            $amt = round((float)str_replace([',', '₹', ' '], '', pv('amount')), 2);
            if (!$L || $amt <= 0 || $amt > 1e9) { flash('error', 'Enter a valid amount.'); redirect(back_url()); }
            $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', pv('paid_on')) ? pv('paid_on') : today();
            $mode = isset(PAY_MODES[pv('mode')]) ? pv('mode') : 'other';
            $pdo->prepare('INSERT INTO payments (lead_id, amount, paid_on, mode, reference, note, created_at, actor) VALUES (:l, :a, :o, :m, :r, :n, :c, :ac)')
                ->execute([':l' => $id, ':a' => $amt, ':o' => $on, ':m' => $mode, ':r' => mb_substr(pv('reference'), 0, 80), ':n' => mb_substr(pv('note'), 0, 300), ':c' => now(), ':ac' => $actor]);
            log_activity($id, $actor, 'payment', 'Payment received: ' . inr($amt) . ' via ' . PAY_MODES[$mode] . (pv('reference') !== '' ? ' (ref ' . pv('reference') . ')' : '') . ' on ' . fmt_d($on));
            mark_first_response($id);
            $msg = 'Payment of ' . inr($amt) . ' recorded.';
            if (pv('mark_booked') === '1' && !in_array($L['status'], ['booked', 'completed'], true)) {
                $pdo->prepare("UPDATE inquiries SET status = 'booked', updated_at = :t WHERE id = :id")->execute([':t' => now(), ':id' => $id]);
                log_activity($id, $actor, 'update', 'Status: ' . (LEAD_STATUSES[$L['status']] ?? $L['status']) . ' → Booked (payment received)');
                $msg .= ' Lead marked as Booked.';
                if ($cl = date_clashes((string)$L['event_date'], $id)) {
                    $msg .= ' ⚠ Date clash with lead #' . $cl[0]['id'] . ' (' . (LEAD_STATUSES[$cl[0]['status']] ?? '') . ').';
                }
            }
            $fee = (float)$L['deal_value'];
            if ($fee > 0) $msg .= ' Balance: ' . (inr(max(0, $fee - paid_total($id))) === '—' ? '₹0' : inr(max(0, $fee - paid_total($id)))) . '.';
            flash('ok', $msg);
            redirect(back_url());
        }

        case 'payment_delete': {
            $p = rows('SELECT * FROM payments WHERE id = :id', [':id' => (int)pv('id')])[0] ?? null;
            if ($p) {
                $pdo->prepare('DELETE FROM payments WHERE id = :id')->execute([':id' => $p['id']]);
                log_activity((int)$p['lead_id'], $actor, 'payment', 'Payment entry of ' . inr($p['amount']) . ' (' . fmt_d((string)$p['paid_on']) . ') deleted');
                audit($actor, 'payment_delete', 'lead #' . $p['lead_id'] . ' ' . $p['amount']);
                flash('ok', 'Payment entry deleted.');
            }
            redirect(back_url());
        }

        case 'board_move': {
            $id = (int)pv('id');
            $s = pv('status');
            $L = rows('SELECT id, status, event_date FROM inquiries WHERE id = :id AND is_deleted = 0', [':id' => $id])[0] ?? null;
            $res = ['ok' => false, 'msg' => 'Lead not found'];
            if ($L && isset(LEAD_STATUSES[$s])) {
                $res = ['ok' => true, 'msg' => ''];
                if ($L['status'] !== $s) {
                    $pdo->prepare('UPDATE inquiries SET status = :s, updated_at = :t WHERE id = :id')->execute([':s' => $s, ':t' => now(), ':id' => $id]);
                    log_activity($id, $actor, 'update', 'Status: ' . (LEAD_STATUSES[$L['status']] ?? $L['status']) . ' → ' . LEAD_STATUSES[$s] . ' (board)');
                    if ($L['status'] === 'new') mark_first_response($id);
                    if ($s === 'booked' && ($cl = date_clashes((string)$L['event_date'], $id))) {
                        $res['msg'] = '⚠ Date clash: lead #' . $cl[0]['id'] . ' ' . $cl[0]['name'] . ' is also ' . (LEAD_STATUSES[$cl[0]['status']] ?? '') . ' on ' . fmt_d((string)$L['event_date']);
                    }
                }
            }
            if (pv('ajax') === '1') {
                header('Content-Type: application/json');
                echo json_encode($res);
                exit;
            }
            flash($res['ok'] ? 'ok' : 'error', $res['msg'] ?: 'Moved.');
            redirect(back_url());
        }

        case 'twofa_start': {
            if (!wa_configured()) { flash('error', 'WhatsApp API must be connected first (Settings → WhatsApp).'); redirect(back_url()); }
            $p = wa_phone(pv('phone'));
            if (!wa_phone_ok($p)) { flash('error', 'Enter a valid WhatsApp number.'); redirect(back_url()); }
            $r = wa_otp_send($p, $actor);
            if ($r['ok']) {
                $_SESSION['twofa_setup'] = ['phone' => $p, 'at' => time()];
                flash('ok', 'Code sent on WhatsApp to ' . $p . '. Enter it below to switch on 2-step login.');
            } else {
                flash('error', 'Could not send code: ' . $r['error']);
            }
            redirect(back_url());
        }

        case 'twofa_confirm': {
            $s = $_SESSION['twofa_setup'] ?? null;
            if (!$s || time() - (int)$s['at'] > 600) { unset($_SESSION['twofa_setup']); flash('error', 'Setup expired — send a new code.'); redirect(back_url()); }
            if (!wa_otp_verify((string)$s['phone'], preg_replace('/\D/', '', pv('code')), $actor)) { flash('error', 'Wrong code. Try again.'); redirect(back_url()); }
            $codes = make_backup_codes();
            $pdo->prepare('UPDATE users SET twofa = 1, phone = :p, backup_codes = :b WHERE id = :id')
                ->execute([':p' => $s['phone'], ':b' => json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $codes)), ':id' => $uid]);
            unset($_SESSION['twofa_setup']);
            $_SESSION['show_codes'] = $codes;
            audit($actor, '2fa_enabled');
            flash('ok', '2-step login is ON. Save your backup codes now — they are shown only once.');
            redirect(back_url());
        }

        case 'twofa_disable':
        case 'twofa_new_codes': {
            $row = rows('SELECT pass_hash FROM users WHERE id = :id', [':id' => $uid])[0];
            if (!password_verify((string)($_POST['current'] ?? ''), (string)$row['pass_hash'])) { flash('error', 'Current password is wrong.'); redirect(back_url()); }
            if ($do === 'twofa_disable') {
                $pdo->prepare("UPDATE users SET twofa = 0, backup_codes = '' WHERE id = :id")->execute([':id' => $uid]);
                audit($actor, '2fa_disabled');
                flash('ok', '2-step login switched off.');
            } else {
                $codes = make_backup_codes();
                $pdo->prepare('UPDATE users SET backup_codes = :b WHERE id = :id')->execute([':b' => json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $codes)), ':id' => $uid]);
                $_SESSION['show_codes'] = $codes;
                audit($actor, '2fa_new_codes');
                flash('ok', 'New backup codes created. Old ones no longer work.');
            }
            redirect(back_url());
        }

        case 'user_add': {
            $un = strtolower(pv('username'));
            $role = pv('role') === 'admin' ? 'admin' : 'staff';
            if (!preg_match('/^[a-z0-9._-]{3,30}$/', $un)) { flash('error', 'Username: 3–30 characters, letters/numbers/._- only.'); redirect(back_url()); }
            if (scalar('SELECT COUNT(*) FROM users WHERE username = :u', [':u' => $un])) { flash('error', 'That username already exists.'); redirect(back_url()); }
            $pw = random_password();
            $phone = wa_phone(pv('phone'));
            $pdo->prepare('INSERT INTO users (username, pass_hash, created_at, role, display_name, phone, is_active) VALUES (:u, :h, :t, :r, :d, :p, 1)')
                ->execute([':u' => $un, ':h' => password_hash($pw, pw_algo()), ':t' => now(), ':r' => $role, ':d' => mb_substr(pv('display_name'), 0, 60), ':p' => wa_phone_ok($phone) ? $phone : '']);
            $_SESSION['show_pw'] = ['user' => $un, 'pw' => $pw];
            audit($actor, 'user_add', "$un ($role)");
            flash('ok', 'User “' . $un . '” created. Share the temporary password below privately.');
            redirect(back_url());
        }

        case 'user_update': {
            $id = (int)pv('id');
            $role = pv('role') === 'admin' ? 'admin' : 'staff';
            $active = pv('is_active') === '1' ? 1 : 0;
            if ($id === $uid && ($role !== 'admin' || !$active)) { flash('error', 'You cannot remove your own admin access.'); redirect(back_url()); }
            $cur = rows('SELECT * FROM users WHERE id = :id', [':id' => $id])[0] ?? null;
            if (!$cur) { redirect(back_url()); }
            if ($cur['role'] === 'admin' && ($role !== 'admin' || !$active) && active_admins_except($id) < 1) { flash('error', 'At least one active admin is required.'); redirect(back_url()); }
            $phone = wa_phone(pv('phone'));
            $pdo->prepare('UPDATE users SET role = :r, is_active = :a, display_name = :d, phone = CASE WHEN twofa = 1 THEN phone ELSE :p END WHERE id = :id')
                ->execute([':r' => $role, ':a' => $active, ':d' => mb_substr(pv('display_name'), 0, 60), ':p' => wa_phone_ok($phone) ? $phone : '', ':id' => $id]);
            if (!$active || $cur['role'] !== $role) bump_pw_version($id);
            audit($actor, 'user_update', $cur['username'] . " role=$role active=$active");
            flash('ok', 'User updated.');
            redirect(back_url());
        }

        case 'user_reset_pw': {
            $id = (int)pv('id');
            $cur = rows('SELECT username FROM users WHERE id = :id', [':id' => $id])[0] ?? null;
            if ($cur && $id !== $uid) {
                $pw = random_password();
                $pdo->prepare('UPDATE users SET pass_hash = :h WHERE id = :id')->execute([':h' => password_hash($pw, pw_algo()), ':id' => $id]);
                bump_pw_version($id);
                $_SESSION['show_pw'] = ['user' => $cur['username'], 'pw' => $pw];
                audit($actor, 'user_reset_pw', $cur['username']);
                flash('ok', 'Password reset for “' . $cur['username'] . '”. They were logged out everywhere.');
            }
            redirect(back_url());
        }

        case 'user_delete': {
            $id = (int)pv('id');
            $cur = rows('SELECT * FROM users WHERE id = :id', [':id' => $id])[0] ?? null;
            if (!$cur || $id === $uid) { flash('error', 'You cannot delete yourself.'); redirect(back_url()); }
            if ($cur['role'] === 'admin' && active_admins_except($id) < 1) { flash('error', 'At least one active admin is required.'); redirect(back_url()); }
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
            bump_pw_version($id);
            audit($actor, 'user_delete', $cur['username']);
            flash('ok', 'User deleted. Their leads stay assigned by name.');
            redirect(back_url());
        }
    }
}

// ================================================================= Lead page cards
function lead_clash_html(array $L): string
{
    $cl = date_clashes((string)$L['event_date'], (int)$L['id']);
    if (!$cl || in_array($L['status'], ['lost', 'spam', 'closed'], true)) {
        return '';
    }
    $items = implode(', ', array_map(fn($c) => '<a href="' . h(url(['p' => 'lead', 'id' => $c['id']])) . '">#' . (int)$c['id'] . ' ' . h($c['name'] ?: 'Unnamed') . '</a> (' . h(LEAD_STATUSES[$c['status']] ?? $c['status']) . ($c['city'] ? ', ' . h($c['city']) : '') . ')', $cl));
    return '<div class="alert alert-danger">⚠ <b>Date clash on ' . h(fmt_d((string)$L['event_date'])) . ':</b> ' . $items . '. Check travel/timing before confirming.</div>';
}

function lead_wa_card(array $L, string $backField): string
{
    $id = (int)$L['id'];
    $hist = rows('SELECT * FROM wa_log WHERE lead_id = :id ORDER BY id DESC LIMIT 15', [':id' => $id]);
    $histHtml = '';
    foreach ($hist as $w) {
        $histHtml .= '<li class="' . ((int)$w['ok'] ? 'wa-ok' : 'wa-fail') . '"><span class="tiny muted">' . h(fmt_dt((string)$w['created_at'])) . ' · ' . h($w['purpose']) . ' · ' . h($w['actor'] ?: 'system') . '</span><div>' . nl2br(h(mb_substr((string)$w['body'], 0, 300))) . '</div>'
            . ((int)$w['ok'] ? '' : '<div class="tiny txt-danger">Failed: ' . h(mb_substr((string)$w['response'], 0, 160)) . '</div>') . '</li>';
    }
    if (trim((string)$L['phone']) === '') {
        return '<div class="card"><h2>WhatsApp</h2><p class="muted">This lead has no phone number.</p></div>';
    }
    if (!wa_configured()) {
        return '<div class="card"><h2>WhatsApp</h2><p class="muted">WhatsApp API is not connected yet. An admin can add the API key under <a href="./?p=settings#whatsapp">Settings → WhatsApp</a>. Meanwhile use the green WhatsApp button above.</p>'
            . ($histHtml ? '<ul class="wa-hist">' . $histHtml . '</ul>' : '') . '</div>';
    }
    $snip = '<option value="">Quick reply…</option>';
    foreach (rows('SELECT title, body FROM snippets ORDER BY id') as $s) {
        $snip .= '<option value="' . h(fill_vars((string)$s['body'], $L)) . '">' . h($s['title']) . '</option>';
    }
    $tpls = wa_templates()['list'];
    $tplOpts = '';
    foreach ($tpls as $t) {
        $tplOpts .= '<option value="' . h($t['name']) . '" data-body="' . h($t['body']) . '" data-params="' . (int)$t['params'] . '">' . h($t['name'] . ($t['language'] ? ' (' . $t['language'] . ')' : '')) . '</option>';
    }
    $defaultParams = h(implode(' | ', [lead_vars($L)['{name}'], lead_vars($L)['{category}']]));
    return '<div class="card"><div class="card-head"><h2>WhatsApp</h2><span class="pill st-booked">API connected</span></div>'
        . '<div class="seg" data-seg><button type="button" class="seg-btn active" data-seg-show="wa-text">Message</button><button type="button" class="seg-btn" data-seg-show="wa-tpl">Template</button></div>'
        . '<form method="post" action="./" class="stack" id="wa-text">' . csrf_field() . $backField . '<input type="hidden" name="do" value="wa_send"><input type="hidden" name="mode" value="text"><input type="hidden" name="id" value="' . $id . '">'
        . '<select data-fill="#wa-msg">' . $snip . '</select>'
        . '<textarea id="wa-msg" name="message" rows="4" maxlength="4000" required placeholder="Type a message… placeholders like {name} {event_date} {fee} are filled automatically"></textarea>'
        . '<p class="tiny muted">Free-text messages are delivered when the client has messaged you in the last 24 hours. Otherwise send an approved template.</p>'
        . '<button class="btn btn-wa" type="submit">Send WhatsApp</button></form>'
        . '<form method="post" action="./" class="stack hidden" id="wa-tpl">' . csrf_field() . $backField . '<input type="hidden" name="do" value="wa_send"><input type="hidden" name="mode" value="template"><input type="hidden" name="id" value="' . $id . '">'
        . ($tplOpts !== '' ? '<select name="template" required data-tpl-preview="#tpl-prev">' . $tplOpts . '</select><div class="tpl-prev tiny" id="tpl-prev"></div>' : '<p class="muted tiny">No templates loaded. Admin: Settings → WhatsApp → “Test connection”.</p><input name="template" placeholder="template_name" required>')
        . '<label>Parameters (separate with |)<input name="params" value="' . $defaultParams . '"></label>'
        . '<button class="btn btn-wa" type="submit">Send template</button></form>'
        . ($histHtml ? '<h3>Message history</h3><ul class="wa-hist">' . $histHtml . '</ul>' : '')
        . '</div>';
}

function lead_payments_card(array $L, string $backField, array $user): string
{
    $id = (int)$L['id'];
    $pays = rows('SELECT * FROM payments WHERE lead_id = :id ORDER BY paid_on DESC, id DESC', [':id' => $id]);
    $paid = 0.0;
    $tr = '';
    foreach ($pays as $p) {
        $paid += (float)$p['amount'];
        $tr .= '<tr><td class="tiny">' . h(fmt_d((string)$p['paid_on'])) . '</td><td><b>' . inr($p['amount']) . '</b></td><td class="tiny">' . h(PAY_MODES[$p['mode']] ?? $p['mode']) . ($p['reference'] !== '' ? '<br><span class="muted mono">' . h($p['reference']) . '</span>' : '') . '</td><td class="tiny muted">' . h($p['note']) . '</td><td>'
            . (is_admin($user) ? '<form method="post" action="./" data-confirm="Delete this payment entry?">' . csrf_field() . $backField . '<input type="hidden" name="do" value="payment_delete"><input type="hidden" name="id" value="' . (int)$p['id'] . '"><button class="icon-btn" title="Delete">×</button></form>' : '') . '</td></tr>';
    }
    $fee = (float)$L['deal_value'];
    $bal = max(0, $fee - $paid);
    $pct = $fee > 0 ? min(100, round($paid * 100 / $fee)) : 0;
    $isBooked = in_array($L['status'], ['booked', 'completed'], true);
    return '<div class="card"><div class="card-head"><h2>Payments</h2><a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'quote', 'id' => $id])) . '" target="_blank" rel="noopener">🧾 Quotation</a></div>'
        . '<div class="money-row"><div><span>Total fee</span><b>' . ($fee > 0 ? inr($fee) : '<span class="muted">set in “Deal value”</span>') . '</b></div><div><span>Received</span><b class="txt-ok">' . ($paid > 0 ? inr($paid) : '₹0') . '</b></div><div><span>Balance</span><b' . ($bal > 0 && $isBooked ? ' class="txt-danger"' : '') . '>' . ($fee > 0 ? ($bal > 0 ? inr($bal) : '₹0 ✓') : '—') . '</b></div></div>'
        . ($fee > 0 ? '<progress class="pay-progress" max="100" value="' . $pct . '"></progress><p class="tiny muted">' . $pct . '% received</p>' : '')
        . ($tr ? '<div class="table-wrap"><table><thead><tr><th>Date</th><th>Amount</th><th>Mode</th><th>Note</th><th></th></tr></thead><tbody>' . $tr . '</tbody></table></div>' : '')
        . '<details class="add-pay"' . ($pays ? '' : ' open') . '><summary>+ Record a payment</summary><form method="post" action="./" class="stack">' . csrf_field() . $backField
        . '<input type="hidden" name="do" value="payment_add"><input type="hidden" name="id" value="' . $id . '">'
        . '<div class="row2"><label>Amount (₹)<input type="number" name="amount" min="1" step="1" required placeholder="' . ($bal > 0 ? (int)$bal : '50000') . '"></label><label>Date<input type="date" name="paid_on" value="' . today() . '"></label></div>'
        . '<div class="row2"><label>Mode<select name="mode">' . select_opts(PAY_MODES, 'upi') . '</select></label><label>Reference / UTR<input name="reference" maxlength="80"></label></div>'
        . '<label>Note<input name="note" maxlength="300" placeholder="Advance 50%"></label>'
        . (!$isBooked ? '<label class="inline chk"><input type="checkbox" name="mark_booked" value="1" checked> Mark lead as Booked</label>' : '')
        . '<button class="btn btn-gold" type="submit">Save payment</button></form></details></div>';
}

// ================================================================= Dashboard money KPIs
function dash_money_kpis(): string
{
    $m0 = date('Y-m-01');
    $recv = (float)scalar('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE paid_on >= :m', [':m' => $m0]);
    $pending = (float)scalar("SELECT COALESCE(SUM(i.deal_value - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.lead_id = i.id), 0)), 0)
        FROM inquiries i WHERE i.is_deleted = 0 AND i.status IN ('booked','completed') AND i.deal_value > 0");
    return '<a class="kpi" href="' . h(url(['p' => 'reports'])) . '"><span>Received this month</span><b>' . (inr($recv) === '—' ? '₹0' : inr($recv)) . '</b><small>payments recorded</small></a>'
        . '<a class="kpi" href="' . h(url(['p' => 'leads', 'view' => 'booked'])) . '"><span>Pending balance</span><b>' . (inr(max(0, $pending)) === '—' ? '₹0' : inr(max(0, $pending))) . '</b><small>on booked events</small></a>';
}

// ================================================================= Calendar
function page_calendar(array $user): void
{
    $m = q('m', date('Y-m'));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) $m = date('Y-m');
    $first = strtotime($m . '-01');
    $from = date('Y-m-01', $first);
    $to = date('Y-m-t', $first);
    $ev = [];
    foreach (rows("SELECT id, name, status, category, city, substr(event_date, 1, 10) d FROM inquiries WHERE is_deleted = 0 AND status <> 'spam'
        AND substr(event_date, 1, 10) BETWEEN :a AND :b ORDER BY CASE status WHEN 'booked' THEN 0 WHEN 'completed' THEN 1 WHEN 'negotiation' THEN 2 ELSE 3 END, id", [':a' => $from, ':b' => $to]) as $r) {
        $ev[$r['d']][] = $r;
    }
    $fu = [];
    foreach (rows("SELECT follow_up_date d, COUNT(*) c FROM inquiries WHERE is_deleted = 0 AND status NOT IN ('spam','booked','completed','lost','closed')
        AND follow_up_date BETWEEN :a AND :b GROUP BY follow_up_date", [':a' => $from, ':b' => $to]) as $r) {
        $fu[$r['d']] = (int)$r['c'];
    }
    $cells = '';
    $lead = (int)date('N', $first) - 1;
    for ($i = 0; $i < $lead; $i++) $cells .= '<div class="cal-day blank"></div>';
    $days = (int)date('t', $first);
    $booked = 0;
    $clashDays = 0;
    for ($d = 1; $d <= $days; $d++) {
        $date = sprintf('%s-%02d', $m, $d);
        $list = $ev[$date] ?? [];
        $hard = count(array_filter($list, fn($x) => in_array($x['status'], ['booked', 'completed', 'negotiation'], true)));
        $booked += count(array_filter($list, fn($x) => in_array($x['status'], ['booked', 'completed'], true)));
        $clash = $hard > 1;
        if ($clash) $clashDays++;
        $chips = '';
        foreach ($list as $x) {
            $chips .= '<a class="cal-ev st-' . h($x['status']) . '" href="' . h(url(['p' => 'lead', 'id' => $x['id']])) . '" title="' . h(($x['name'] ?: 'Unnamed') . ' · ' . $x['category'] . ($x['city'] ? ' · ' . $x['city'] : '') . ' · ' . (LEAD_STATUSES[$x['status']] ?? '')) . '">' . h(mb_substr((string)($x['name'] ?: 'Unnamed'), 0, 18)) . '</a>';
        }
        $cells .= '<div class="cal-day' . ($date === today() ? ' today' : '') . ($clash ? ' clash' : '') . ($date < today() ? ' past' : '') . '"><div class="cal-num"><span>' . $d . '</span>'
            . ($clash ? '<span class="cal-flag" title="More than one booking/negotiation">⚠ clash</span>' : '')
            . (isset($fu[$date]) ? '<a class="cal-fu" href="' . h(url(['p' => 'leads', 'view' => 'followups'])) . '" title="Follow-ups due">↻' . $fu[$date] . '</a>' : '') . '</div>' . $chips . '</div>';
    }
    $prev = date('Y-m', strtotime('-1 month', $first));
    $next = date('Y-m', strtotime('+1 month', $first));
    $total = array_sum(array_map('count', $ev));
    $head = '';
    foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $w) $head .= '<div class="cal-head">' . $w . '</div>';
    $body = '<div class="page-head"><div><h1>Event calendar</h1><p class="muted">' . date('F Y', $first) . ' · ' . $total . ' event(s) · ' . $booked . ' booked' . ($clashDays ? ' · <span class="txt-danger">' . $clashDays . ' clash day(s)</span>' : '') . '</p></div>'
        . '<div class="btn-row"><a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'calendar', 'm' => $prev])) . '">‹ ' . date('M', strtotime($prev . '-01')) . '</a><a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'calendar'])) . '">Today</a><a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'calendar', 'm' => $next])) . '">' . date('M', strtotime($next . '-01')) . ' ›</a>'
        . '<form method="get" action="./" class="row-form"><input type="hidden" name="p" value="calendar"><input type="month" name="m" value="' . h($m) . '" data-autosubmit></form></div></div>'
        . '<div class="legend cal-legend">' . implode('', array_map(fn($s) => status_pill($s), ['booked', 'completed', 'negotiation', 'follow_up', 'contacted', 'new'])) . ' <span class="cal-flag">⚠ clash</span> <span class="cal-fu">↻ follow-ups</span></div>'
        . '<div class="card cal-card"><div class="cal-grid">' . $head . $cells . '</div></div>';
    layout('Calendar', $body, 'calendar', $user);
}

// ================================================================= Pipeline board
function page_board(array $user): void
{
    $cols = '';
    foreach (BOARD_COLUMNS as $s) {
        $n = (int)scalar('SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = :s', [':s' => $s]);
        $sum = (float)scalar('SELECT COALESCE(SUM(deal_value), 0) FROM inquiries WHERE is_deleted = 0 AND status = :s', [':s' => $s]);
        $cards = '';
        foreach (rows("SELECT id, name, category, event_date, deal_value, priority, city, lead_temp, lead_score FROM inquiries WHERE is_deleted = 0 AND status = :s
            ORDER BY lead_score DESC, CASE priority WHEN 'hot' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END, id DESC LIMIT 80", [':s' => $s]) as $r) {
            $move = '';
            foreach (LEAD_STATUSES as $k => $v) if ($k !== 'spam') $move .= '<option value="' . $k . '"' . ($k === $s ? ' selected' : '') . '>' . h($v) . '</option>';
            $cards .= '<article class="kcard" draggable="true" data-id="' . (int)$r['id'] . '"><a class="kname" href="' . h(url(['p' => 'lead', 'id' => $r['id']])) . '">' . h($r['name'] ?: 'Unnamed') . '</a> ' . temp_badge((string)$r['lead_temp'], (int)$r['lead_score']) . ' ' . priority_pill((string)$r['priority'])
                . '<div class="tiny muted">' . h($r['category']) . ($r['city'] ? ' · ' . h($r['city']) : '') . '</div>'
                . '<div class="kmeta"><span class="tiny">' . ((string)$r['event_date'] !== '' ? '📅 ' . h(fmt_d((string)$r['event_date'])) : '') . '</span><b class="tiny">' . ((float)$r['deal_value'] > 0 ? inr($r['deal_value']) : '') . '</b></div>'
                . '<select class="kmove" data-id="' . (int)$r['id'] . '" aria-label="Move lead">' . $move . '</select></article>';
        }
        $cols .= '<section class="kcol" data-status="' . $s . '"><header><span>' . status_pill($s) . ' <b data-count>' . $n . '</b></span><small class="muted">' . ($sum > 0 ? inr($sum) : '') . '</small></header>'
            . '<div class="kdrop">' . ($cards ?: '') . '</div>' . ($n > 80 ? '<a class="tiny" href="' . h(url(['p' => 'leads', 'view' => 'all', 'status' => $s])) . '">+' . ($n - 80) . ' more</a>' : '') . '</section>';
    }
    $lost = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = 'lost'");
    $body = '<div class="page-head"><div><h1>Pipeline board</h1><p class="muted">Drag a card to another column (or use its dropdown on mobile). Every move is saved and logged.</p></div>'
        . '<a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'leads', 'view' => 'all', 'status' => 'lost'])) . '">Lost (' . $lost . ')</a></div>'
        . '<input type="hidden" id="board-csrf" value="' . h(csrf_token()) . '"><div class="board">' . $cols . '</div>';
    layout('Pipeline board', $body, 'board', $user);
}

// ================================================================= Reports
function page_reports(array $user): void
{
    $months = in_array(q('range'), ['3', '6', '12', '24'], true) ? (int)q('range') : 6;
    $from = date('Y-m-01', strtotime('-' . ($months - 1) . ' months'));
    $act = "is_deleted = 0 AND status <> 'spam'";
    $mon = [];
    for ($i = $months - 1; $i >= 0; $i--) $mon[date('Y-m', strtotime("-$i months", strtotime(date('Y-m-01'))))] = ['real' => 0, 'spam' => 0, 'booked' => 0, 'value' => 0.0, 'resp' => null, 'paid' => 0.0];
    foreach (rows("SELECT substr(created_at, 1, 7) ym, SUM(status <> 'spam') n_real, SUM(status = 'spam') n_spam,
            SUM(status IN ('booked','completed')) booked, SUM(CASE WHEN status IN ('booked','completed') THEN deal_value ELSE 0 END) value,
            AVG(CASE WHEN first_response_at <> '' AND first_response_at IS NOT NULL THEN (julianday(first_response_at) - julianday(created_at)) * 24 END) resp
        FROM inquiries WHERE is_deleted = 0 AND created_at >= :f GROUP BY ym", [':f' => $from]) as $r) {
        if (isset($mon[$r['ym']])) $mon[$r['ym']] = ['real' => (int)$r['n_real'], 'spam' => (int)$r['n_spam'], 'booked' => (int)$r['booked'], 'value' => (float)$r['value'], 'resp' => $r['resp'] !== null ? (float)$r['resp'] : null, 'paid' => 0.0];
    }
    foreach (rows('SELECT substr(paid_on, 1, 7) ym, SUM(amount) s FROM payments WHERE paid_on >= :f GROUP BY ym', [':f' => $from]) as $r) {
        if (isset($mon[$r['ym']])) $mon[$r['ym']]['paid'] = (float)$r['s'];
    }
    $tot = ['real' => 0, 'spam' => 0, 'booked' => 0, 'value' => 0.0, 'paid' => 0.0];
    $tr = '';
    foreach ($mon as $ym => $v) {
        foreach ($tot as $k => $_) $tot[$k] += $v[$k];
        $tr .= '<tr><td><b>' . date('M Y', strtotime($ym . '-01')) . '</b></td><td>' . $v['real'] . '</td><td class="muted">' . $v['spam'] . '</td><td>' . $v['booked'] . '</td><td>' . ($v['real'] ? round($v['booked'] * 100 / $v['real'], 1) . '%' : '—') . '</td><td>' . inr($v['value']) . '</td><td>' . inr($v['paid']) . '</td><td>' . ($v['resp'] !== null ? fmt_hours($v['resp']) : '—') . '</td></tr>';
    }
    // chart
    $max = max(1, ...array_map(fn($v) => $v['real'], array_values($mon)));
    $w = 600 / max(1, count($mon));
    $svg = '<svg class="chart" viewBox="0 0 620 190" role="img" aria-label="Leads and bookings per month">';
    $i = 0;
    foreach ($mon as $ym => $v) {
        $x = 20 + $i * $w;
        $bw = min(40, $w * 0.35);
        $hr = $v['real'] / $max * 140;
        $hb = $v['booked'] / $max * 140;
        $svg .= '<g><title>' . h(date('M Y', strtotime($ym . '-01')) . ': ' . $v['real'] . ' leads, ' . $v['booked'] . ' booked') . '</title>'
            . '<rect class="bar-real" x="' . round($x + $w / 2 - $bw - 2, 1) . '" y="' . round(150 - $hr, 1) . '" width="' . round($bw, 1) . '" height="' . round(max($hr, 0.5), 1) . '" rx="3"/>'
            . '<rect class="bar-booked" x="' . round($x + $w / 2 + 2, 1) . '" y="' . round(150 - $hb, 1) . '" width="' . round($bw, 1) . '" height="' . round(max($hb, 0.5), 1) . '" rx="3"/></g>'
            . '<text class="axis" x="' . round($x + $w / 2, 1) . '" y="168" text-anchor="middle">' . date('M y', strtotime($ym . '-01')) . '</text>';
        $i++;
    }
    $svg .= '</svg>';

    $table = function (string $sql, string $label) use ($from): string {
        $out = '';
        foreach (rows($sql, [':f' => $from]) as $r) {
            $n = (int)$r['n'];
            $b = (int)$r['b'];
            $out .= '<tr><td>' . h($r['k'] !== '' && $r['k'] !== null ? $r['k'] : '—') . '</td><td>' . $n . '</td><td>' . $b . '</td><td>' . ($n ? round($b * 100 / $n) . '%' : '—') . '</td><td>' . inr($r['v']) . '</td></tr>';
        }
        return '<div class="card"><h2>' . h($label) . '</h2><div class="table-wrap"><table><thead><tr><th>' . h($label) . '</th><th>Leads</th><th>Booked</th><th>Conv.</th><th>Booked value</th></tr></thead><tbody>'
            . ($out ?: '<tr><td colspan="5" class="empty">No data</td></tr>') . '</tbody></table></div></div>';
    };
    $agg = "COUNT(*) n, SUM(status IN ('booked','completed')) b, SUM(CASE WHEN status IN ('booked','completed') THEN deal_value ELSE 0 END) v";
    $cat = $table("SELECT category k, $agg FROM inquiries WHERE $act AND created_at >= :f GROUP BY category ORDER BY n DESC LIMIT 12", 'Category');
    $city = $table("SELECT TRIM(city) k, $agg FROM inquiries WHERE $act AND created_at >= :f AND TRIM(city) <> '' GROUP BY LOWER(TRIM(city)) ORDER BY n DESC LIMIT 12", 'City');
    $src = $table("SELECT CASE WHEN source LIKE 'Booking:%' THEN 'Booking form' WHEN source LIKE '%Footer%' THEN 'Footer form' WHEN source LIKE '%Contact%' THEN 'Contact page' ELSE source END k, $agg FROM inquiries WHERE $act AND created_at >= :f GROUP BY k ORDER BY n DESC", 'Source');
    $team = $table("SELECT CASE WHEN assigned_to = '' OR assigned_to IS NULL THEN 'Unassigned' ELSE assigned_to END k, $agg FROM inquiries WHERE $act AND created_at >= :f GROUP BY k ORDER BY n DESC", 'Team member');

    $rb = rows("SELECT
        SUM(first_response_at <> '' AND (julianday(first_response_at) - julianday(created_at)) * 24 <= 1) h1,
        SUM(first_response_at <> '' AND (julianday(first_response_at) - julianday(created_at)) * 24 > 1 AND (julianday(first_response_at) - julianday(created_at)) * 24 <= 24) h24,
        SUM(first_response_at <> '' AND (julianday(first_response_at) - julianday(created_at)) * 24 > 24) late,
        SUM(first_response_at = '' OR first_response_at IS NULL) none
        FROM inquiries WHERE $act AND created_at >= :f", [':f' => $from])[0];
    $conv = $tot['real'] ? round($tot['booked'] * 100 / $tot['real'], 1) : 0;
    $rng = '';
    foreach (['3' => '3 months', '6' => '6 months', '12' => '12 months', '24' => '24 months'] as $k => $l) {
        $rng .= '<a class="st-chip' . ((string)$months === $k ? ' active' : '') . '" href="' . h(url(['p' => 'reports', 'range' => $k])) . '">' . $l . '</a>';
    }
    $body = '<div class="page-head"><div><h1>Reports</h1><p class="muted">Since ' . h(fmt_d($from)) . ' · spam excluded unless noted</p></div><div class="st-chips">' . $rng . '</div></div>'
        . '<div class="kpis">'
        . '<div class="kpi"><span>Real leads</span><b>' . $tot['real'] . '</b><small>' . $tot['spam'] . ' junk blocked</small></div>'
        . '<div class="kpi"><span>Booked</span><b>' . $tot['booked'] . '</b><small>' . $conv . '% conversion</small></div>'
        . '<div class="kpi"><span>Booked value</span><b>' . (inr($tot['value']) === '—' ? '₹0' : inr($tot['value'])) . '</b><small>deal value of bookings</small></div>'
        . '<div class="kpi"><span>Received</span><b>' . (inr($tot['paid']) === '—' ? '₹0' : inr($tot['paid'])) . '</b><small>payments in period</small></div>'
        . '<div class="kpi"><span>Replied ≤ 1 hour</span><b>' . (int)$rb['h1'] . '</b><small>' . (int)$rb['h24'] . ' within a day · ' . (int)$rb['late'] . ' later</small></div>'
        . '<div class="kpi kpi-mute"><span>Never replied</span><b>' . (int)$rb['none'] . '</b><small>no action logged yet</small></div></div>'
        . '<div class="card"><div class="card-head"><h2>Leads vs bookings per month</h2><span class="legend"><i class="lg-real"></i>Leads <i class="lg-booked"></i>Booked</span></div>' . $svg . '</div>'
        . '<div class="card"><h2>Monthly summary</h2><div class="table-wrap"><table><thead><tr><th>Month</th><th>Leads</th><th>Spam</th><th>Booked</th><th>Conv.</th><th>Booked value</th><th>Received</th><th>Avg first reply</th></tr></thead><tbody>' . $tr . '</tbody></table></div></div>'
        . '<div class="grid2">' . $cat . $city . $src . $team . '</div>';
    layout('Reports', $body, 'reports', $user);
}

function fmt_hours(float $h): string
{
    if ($h < 1) return max(1, (int)round($h * 60)) . ' min';
    if ($h < 48) return round($h, 1) . ' h';
    return round($h / 24, 1) . ' days';
}

// ================================================================= Quotation (print / save as PDF)
function page_quote(array $user): void
{
    $id = (int)q('id');
    $L = rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
    if (!$L) {
        redirect('./?p=leads');
    }
    $fee = q('fee') !== '' ? max(0, (float)str_replace(',', '', q('fee'))) : (float)$L['deal_value'];
    $adv = q('adv') !== '' ? min(100, max(0, (int)q('adv'))) : 50;
    $travel = q('travel', 'Travel, stay & local transport for artist + team: client scope');
    $terms = q('terms', "Date is confirmed only after the advance is received.\nBalance is payable before the performance on the event day.\nSound, light & stage as per technical rider: client scope.\nAdvance is non-refundable in case of cancellation by the client.\nQuotation valid for 15 days.");
    $org = '';
    if (preg_match('/^Entity\/Organization:\s*(.+)$/m', (string)$L['message'], $mm)) $org = trim($mm[1]);
    $qno = 'QZ-' . date('ymd') . '-' . $id;
    $advAmt = round($fee * $adv / 100);
    $paid = paid_total($id);
    $termsHtml = implode('', array_map(fn($t) => '<li>' . h($t) . '</li>', array_filter(array_map('trim', explode("\n", $terms)))));
    audit((string)$user['username'], 'quote_view', 'lead #' . $id);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>Quotation ' . h($qno) . ' — ' . h($L['name']) . '</title><link rel="stylesheet" href="assets/panel.css?v=8"></head><body class="quote-body">'
        . '<form class="quote-tools no-print" method="get" action="./"><input type="hidden" name="p" value="quote"><input type="hidden" name="id" value="' . $id . '">'
        . '<a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'lead', 'id' => $id])) . '">← Lead</a>'
        . '<label>Fee (₹)<input type="number" name="fee" min="0" step="1" value="' . h((string)(int)$fee) . '"></label>'
        . '<label>Advance %<input type="number" name="adv" min="0" max="100" value="' . $adv . '"></label>'
        . '<label class="grow">Travel & stay<input name="travel" value="' . h($travel) . '"></label>'
        . '<label class="grow">Terms (one per line)<textarea name="terms" rows="2">' . h($terms) . '</textarea></label>'
        . '<button class="btn btn-sm" type="submit">Update</button><button class="btn btn-gold btn-sm" type="button" data-print>🖨 Print / Save PDF</button></form>'
        . '<main class="sheet"><header class="q-head"><div><div class="q-brand">QAZI TOUQEER</div><div class="q-sub">Actor • Performer • Singer · Official Artist Management</div><div class="q-sub">qaziclub.com · info@qaziclub.com</div></div>'
        . '<div class="q-meta"><div class="q-title">QUOTATION</div><div><span>No.</span> ' . h($qno) . '</div><div><span>Date</span> ' . date('d M Y') . '</div><div><span>Valid till</span> ' . date('d M Y', strtotime('+15 days')) . '</div></div></header>'
        . '<section class="q-grid"><div><h4>Prepared for</h4><p><b>' . h($L['name'] ?: '—') . '</b>' . ($org !== '' ? '<br>' . h($org) : '') . ($L['city'] ? '<br>' . h($L['city']) : '') . ($L['phone'] ? '<br>' . h($L['phone']) : '') . ($L['email'] ? '<br>' . h($L['email']) : '') . '</p></div>'
        . '<div><h4>Event</h4><p><b>' . h($L['category'] ?: 'Live performance') . '</b><br>Date: ' . h(fmt_d((string)$L['event_date'])) . ($L['slot_or_duration'] ? '<br>Slot: ' . h($L['slot_or_duration']) : '') . ($L['expected_guests'] ? '<br>Audience: ' . h($L['expected_guests']) : '') . '</p></div></section>'
        . '<table class="q-table"><thead><tr><th>Description</th><th class="r">Amount</th></tr></thead><tbody>'
        . '<tr><td><b>Live performance by Qazi Touqeer</b><br><span class="muted">' . h($L['category'] ?: 'Event') . ($L['slot_or_duration'] ? ' · ' . h($L['slot_or_duration']) : '') . '</span></td><td class="r"><b>' . ($fee > 0 ? inr($fee) : 'On request') . '</b></td></tr>'
        . '<tr><td>' . h($travel) . '</td><td class="r muted">—</td></tr>'
        . '</tbody><tfoot><tr><td>Total fee</td><td class="r">' . ($fee > 0 ? inr($fee) : '—') . '</td></tr>'
        . '<tr><td>Advance to confirm (' . $adv . '%)</td><td class="r">' . ($fee > 0 ? inr($advAmt) : '—') . '</td></tr>'
        . ($paid > 0 ? '<tr><td>Already received</td><td class="r">' . inr($paid) . '</td></tr>' : '')
        . '<tr class="q-bal"><td>Balance' . ($paid > 0 ? ' due' : ' before performance') . '</td><td class="r">' . ($fee > 0 ? (inr(max(0, $fee - max($paid, $advAmt))) === '—' ? '₹0' : inr(max(0, $fee - max($paid, $advAmt)))) : '—') . '</td></tr></tfoot></table>'
        . '<section class="q-terms"><h4>Terms</h4><ol>' . $termsHtml . '</ol></section>'
        . '<footer class="q-foot"><div>For Qazi Touqeer Management<br><br><br>Authorised signatory</div><div>Accepted by client<br><br><br>Name, signature &amp; date</div></footer></main>'
        . '<script src="assets/panel.js?v=8"></script></body></html>';
}

// ================================================================= Settings: WhatsApp + quick replies
function settings_wa_card(string $backField): string
{
    $key = setting('wa_api_key');
    $keyState = $key !== '' ? '<span class="pill st-booked">Key saved ••••' . h(substr($key, -4)) . '</span>' : '<span class="pill st-lost">No key yet</span>';
    $tpls = wa_templates()['list'];
    $tplList = '';
    foreach ($tpls as $t) $tplList .= '<li><b class="mono">' . h($t['name']) . '</b>' . ($t['language'] ? ' <span class="muted tiny">' . h($t['language']) . '</span>' : '') . ($t['status'] ? ' <span class="pill pill-mute">' . h($t['status']) . '</span>' : '') . ($t['body'] ? '<div class="tiny muted">' . h(mb_substr($t['body'], 0, 160)) . '</div>' : '') . '</li>';
    $log = '';
    foreach (rows('SELECT * FROM wa_log ORDER BY id DESC LIMIT 12') as $w) {
        $log .= '<tr><td class="tiny">' . h(fmt_dt((string)$w['created_at'])) . '</td><td class="tiny">' . h($w['purpose']) . '</td><td class="mono tiny">' . h($w['phone']) . '</td><td>' . ((int)$w['ok'] ? '<span class="pill st-booked">sent</span>' : '<span class="pill st-lost" title="' . h($w['response']) . '">failed</span>') . '</td><td class="tiny muted">' . h(mb_substr((string)$w['body'], 0, 70)) . '</td></tr>';
    }
    $chk = fn($k) => setting($k) === '1' ? ' checked' : '';
    return '<div class="card" id="whatsapp"><div class="card-head"><h2>WhatsApp (ABWPL API)</h2>' . $keyState . '</div>'
        . '<form method="post" action="./" class="stack" autocomplete="off">' . csrf_field() . $backField . '<input type="hidden" name="do" value="wa_settings_save">'
        . '<label class="inline chk"><input type="checkbox" name="wa_enabled" value="1"' . $chk('wa_enabled') . '> <b>Enable WhatsApp integration</b></label>'
        . '<div class="row2"><label>API key (X-API-Key)<input type="password" name="wa_api_key" autocomplete="new-password" placeholder="' . ($key !== '' ? 'Saved — leave empty to keep' : 'Paste API key') . '"></label>'
        . '<label>API base URL<input name="wa_base_url" value="' . h(setting('wa_base_url')) . '"></label></div>'
        . ($key !== '' ? '<label class="inline chk"><input type="checkbox" name="wa_key_clear" value="1"> Remove saved key</label>' : '')
        . '<label>Internal IP of API server (advanced, optional)<input name="wa_resolve_ip" value="' . h(setting('wa_resolve_ip')) . '" placeholder="e.g. 10.10.208.x — only if “Connection timed out”"></label>'
        . '<p class="tiny muted">This server cannot reach abwpl.com’s public IP (same hosting network). Enter the API server’s private IP here and the CRM connects directly. HTTPS checks stay on.</p>'
        . '<label>Admin WhatsApp numbers for alerts (comma separated)<input name="wa_admin_numbers" value="' . h(setting('wa_admin_numbers')) . '" placeholder="98XXXXXXXX, 97XXXXXXXX"></label>'
        . '<label class="inline chk"><input type="checkbox" name="wa_alert_new_lead" value="1"' . $chk('wa_alert_new_lead') . '> Instant alert to admins for every real (non-spam) lead</label>'
        . '<label class="inline chk"><input type="checkbox" name="wa_daily_digest" value="1"' . $chk('wa_daily_digest') . '> Daily 9 AM summary (new leads, follow-ups due, upcoming events)</label>'
        . '<h3>Auto-reply to the client</h3>'
        . '<label class="inline chk"><input type="checkbox" name="wa_autoreply" value="1"' . $chk('wa_autoreply') . '> Send an automatic WhatsApp reply to new clients (skipped for suspicious leads)</label>'
        . '<label>Send as<select name="wa_autoreply_mode">' . select_opts(['text' => 'Text message', 'template' => 'Approved template (recommended — always delivered)'], setting('wa_autoreply_mode')) . '</select></label>'
        . '<label>Text message<textarea name="wa_autoreply_text" rows="3" maxlength="1000">' . h(setting('wa_autoreply_text')) . '</textarea></label>'
        . '<div class="row2"><label>Template name<input name="wa_autoreply_template" value="' . h(setting('wa_autoreply_template')) . '" placeholder="e.g. inquiry_received"' . ($tpls ? ' list="wa-tpl-list"' : '') . '></label>'
        . '<label>Template parameters (comma separated)<input name="wa_autoreply_params" value="' . h(setting('wa_autoreply_params')) . '"></label></div>'
        . ($tpls ? '<datalist id="wa-tpl-list">' . implode('', array_map(fn($t) => '<option value="' . h($t['name']) . '">', $tpls)) . '</datalist>' : '')
        . '<p class="tiny muted">Placeholders: {name} {first_name} {category} {event_date} {city} {fee} {id} {phone}</p>'
        . '<div class="btn-row end"><button class="btn btn-gold" type="submit">Save WhatsApp settings</button></div></form>'
        . '<div class="btn-row"><form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="wa_test"><button class="btn btn-ghost btn-sm">Test connection &amp; load templates</button></form>'
        . '<form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="wa_test_send"><button class="btn btn-ghost btn-sm">Send test message to admins</button></form></div>'
        . ($tplList ? '<h3>Approved templates</h3><ul class="plain tpl-list">' . $tplList . '</ul>' : '')
        . ($log ? '<h3>Recent WhatsApp activity</h3><div class="table-wrap"><table><thead><tr><th>When</th><th>Type</th><th>Phone</th><th>Result</th><th>Message</th></tr></thead><tbody>' . $log . '</tbody></table></div>' : '')
        . '</div>';
}

function settings_snippets_card(string $backField): string
{
    $li = '';
    foreach (rows('SELECT * FROM snippets ORDER BY id') as $s) {
        $li .= '<li><div><b>' . h($s['title']) . '</b><div class="tiny muted pre">' . h($s['body']) . '</div></div><form method="post" action="./" data-confirm="Delete this quick reply?">' . csrf_field() . $backField . '<input type="hidden" name="do" value="snippet_delete"><input type="hidden" name="id" value="' . (int)$s['id'] . '"><button class="btn btn-ghost btn-sm">Delete</button></form></li>';
    }
    return '<div class="card"><h2>Quick replies</h2><p class="tiny muted">Ready-made WhatsApp messages for the lead page. Placeholders are filled automatically.</p><ul class="snippets">' . $li . '</ul>'
        . '<form method="post" action="./" class="stack">' . csrf_field() . $backField . '<input type="hidden" name="do" value="snippet_add">'
        . '<label>Title<input name="title" maxlength="80" required placeholder="e.g. Rate card"></label><label>Message<textarea name="body" rows="3" maxlength="1500" required placeholder="Hi {name}, …"></textarea></label><button class="btn btn-sm" type="submit">Add quick reply</button></form></div>';
}

// ================================================================= Security: 2FA card
function security_2fa_card(array $user, string $backField): string
{
    $u = rows('SELECT twofa, phone, backup_codes FROM users WHERE id = :id', [':id' => $user['id']])[0];
    $codes = $_SESSION['show_codes'] ?? null;
    unset($_SESSION['show_codes']);
    $codesHtml = $codes ? '<div class="alert alert-warn"><b>Your backup codes (shown once — save them safely):</b><div class="codes mono">' . implode('', array_map(fn($c) => '<span>' . h($c) . '</span>', $codes)) . '</div><p class="tiny">Each code works once if you can’t receive WhatsApp.</p></div>' : '';
    if ((int)$u['twofa'] === 1) {
        $left = count(json_decode((string)$u['backup_codes'], true) ?: []);
        return '<div class="card"><div class="card-head"><h2>2-step login</h2><span class="pill st-booked">ON</span></div>' . $codesHtml
            . '<p>Every sign-in needs a WhatsApp code sent to <b>' . h(substr((string)$u['phone'], 0, 2) . '••••' . substr((string)$u['phone'], -4)) . '</b>. Backup codes left: <b>' . $left . '</b>.</p>'
            . '<form method="post" action="./" class="row-form">' . csrf_field() . $backField . '<input type="password" name="current" required placeholder="Current password" autocomplete="current-password">'
            . '<button class="btn btn-ghost btn-sm" name="do" value="twofa_new_codes">New backup codes</button><button class="btn btn-danger btn-sm" name="do" value="twofa_disable">Turn off</button></form></div>';
    }
    $setup = $_SESSION['twofa_setup'] ?? null;
    $inner = !wa_configured()
        ? '<p class="muted">Connect the WhatsApp API first (Settings → WhatsApp). Then you can protect your login with a WhatsApp code.</p>'
        : ($setup && time() - (int)$setup['at'] < 600
            ? '<form method="post" action="./" class="row-form">' . csrf_field() . $backField . '<input type="hidden" name="do" value="twofa_confirm"><input name="code" inputmode="numeric" maxlength="8" required placeholder="Code sent to ' . h($setup['phone']) . '"><button class="btn btn-gold btn-sm">Confirm &amp; turn on</button></form>'
            : '<form method="post" action="./" class="row-form">' . csrf_field() . $backField . '<input type="hidden" name="do" value="twofa_start"><input name="phone" required placeholder="Your WhatsApp number" value="' . h($u['phone']) . '"><button class="btn btn-sm">Send code</button></form>');
    return '<div class="card"><div class="card-head"><h2>2-step login (WhatsApp OTP)</h2><span class="pill st-lost">OFF</span></div>' . $codesHtml
        . '<p class="muted">Even if someone learns your password, they can’t sign in without the code on your phone.</p>' . $inner . '</div>';
}

// ================================================================= Team
function page_team(array $user): void
{
    $show = $_SESSION['show_pw'] ?? null;
    unset($_SESSION['show_pw']);
    $tr = '';
    foreach (rows('SELECT * FROM users ORDER BY role, username') as $u) {
        $me = (int)$u['id'] === (int)$user['id'];
        $bf = '<input type="hidden" name="back" value="./?p=team">';
        $tr .= '<tr><td><b>' . h($u['username']) . '</b>' . ($me ? ' <span class="pill pill-mute">you</span>' : '') . ((int)$u['twofa'] ? ' <span class="pill st-booked">2FA</span>' : '') . '<div class="tiny muted">last login ' . h($u['last_login_at'] ? fmt_dt((string)$u['last_login_at']) : 'never') . '</div></td>'
            . '<td colspan="4"><form method="post" action="./" class="row-form">' . csrf_field() . $bf . '<input type="hidden" name="do" value="user_update"><input type="hidden" name="id" value="' . (int)$u['id'] . '">'
            . '<input name="display_name" value="' . h($u['display_name']) . '" placeholder="Display name" maxlength="60">'
            . '<input name="phone" value="' . h($u['phone']) . '" placeholder="WhatsApp" maxlength="20"' . ((int)$u['twofa'] ? ' disabled title="Locked while 2FA is on"' : '') . '>'
            . '<select name="role">' . select_opts(['admin' => 'Admin', 'staff' => 'Staff'], (string)$u['role']) . '</select>'
            . '<label class="inline chk"><input type="checkbox" name="is_active" value="1"' . ((int)$u['is_active'] ? ' checked' : '') . '> Active</label>'
            . '<button class="btn btn-sm">Save</button></form></td>'
            . '<td class="actions">' . ($me ? '' : '<form method="post" action="./" data-confirm="Reset password for ' . h($u['username']) . '? They will be logged out.">' . csrf_field() . $bf . '<input type="hidden" name="do" value="user_reset_pw"><input type="hidden" name="id" value="' . (int)$u['id'] . '"><button class="btn btn-ghost btn-sm">Reset password</button></form>'
            . '<form method="post" action="./" data-confirm="Delete user ' . h($u['username']) . '?">' . csrf_field() . $bf . '<input type="hidden" name="do" value="user_delete"><input type="hidden" name="id" value="' . (int)$u['id'] . '"><button class="btn btn-danger btn-sm">Delete</button></form>') . '</td></tr>';
    }
    $body = '<div class="page-head"><div><h1>Team &amp; access</h1><p class="muted"><b>Admin</b>: everything. <b>Staff</b>: leads, notes, WhatsApp, payments, calendar and board, but no settings, website, export, reports or deleting.</p></div></div>'
        . ($show ? '<div class="alert alert-warn"><b>Temporary password for “' . h($show['user']) . '”:</b> <span class="mono big">' . h($show['pw']) . '</span><br><span class="tiny">Shown only once. Ask them to change it under Security after the first login.</span></div>' : '')
        . '<div class="card"><h2>Add a team member</h2><form method="post" action="./" class="row-form">' . csrf_field() . '<input type="hidden" name="back" value="./?p=team"><input type="hidden" name="do" value="user_add">'
        . '<input name="username" required placeholder="username" maxlength="30" pattern="[a-zA-Z0-9._-]{3,30}"><input name="display_name" placeholder="Full name" maxlength="60"><input name="phone" placeholder="WhatsApp (optional)" maxlength="20">'
        . '<select name="role">' . select_opts(['staff' => 'Staff', 'admin' => 'Admin'], 'staff') . '</select><button class="btn btn-gold btn-sm">Create user</button></form></div>'
        . '<div class="card"><h2>Users</h2><div class="table-wrap"><table><thead><tr><th>User</th><th colspan="4">Details</th><th></th></tr></thead><tbody>' . $tr . '</tbody></table></div></div>';
    layout('Team', $body, 'team', $user);
}

// ================================================================= Lead scoring UI
function lead_score_card(array $L, string $backField): string
{
    $id = (int)$L['id'];
    $open = in_array($L['status'], SCORE_OPEN_STATUSES, true) && !(int)$L['is_deleted'];
    if (!$open) {
        return '<div class="card score-card"><h2>Lead score</h2><p class="muted tiny">Scoring applies to open leads (New → Negotiation). This lead is ' . h(LEAD_STATUSES[$L['status']] ?? $L['status']) . '.</p></div>';
    }
    $temp = (string)$L['lead_temp'];
    $score = (int)$L['lead_score'];
    $parts = json_decode((string)$L['score_parts'], true) ?: [];
    $rule = (int)($parts['rule'] ?? $score);
    $rows = '';
    foreach ((array)($parts['parts'] ?? []) as $k => $v) {
        $rows .= '<li><span>' . h($k) . '</span><b class="' . ($v >= 0 ? 'txt-ok' : 'txt-danger') . '">' . ($v > 0 ? '+' : '') . (int)$v . '</b></li>';
    }
    $aiLine = (int)$L['ai_score'] >= 0 && (string)$L['ai_scored_at'] !== ''
        ? 'AI ' . (int)$L['ai_score'] . ' · rules ' . $rule . ' · AI checked ' . ago((string)$L['ai_scored_at'])
        : 'Rules ' . $rule . ' · AI opinion pending';
    return '<div class="card score-card temp-card-' . h($temp ?: 'none') . '"><div class="card-head"><h2>Lead score</h2>'
        . '<form method="post" action="./">' . csrf_field() . $backField . '<input type="hidden" name="do" value="lead_rescore_ai"><input type="hidden" name="id" value="' . $id . '"><button class="btn btn-ghost btn-sm">↻ Re-score</button></form></div>'
        . '<div class="score-big"><b>' . $score . '</b><span>/100</span> ' . temp_badge($temp, $score) . '</div>'
        . '<div class="tiny muted">' . h($aiLine) . '</div>'
        . ((string)$L['score_reason'] !== '' ? '<p class="score-why">' . h($L['score_reason']) . '</p>' : '')
        . ((string)$L['score_next'] !== '' ? '<p class="score-next">👉 <b>Next:</b> ' . h($L['score_next']) . '</p>' : '')
        . ($rows ? '<details><summary class="tiny">How the rules scored it</summary><ul class="score-parts">' . $rows . '</ul></details>' : '')
        . '</div>';
}

function dash_hot_card(): string
{
    $list = rows("SELECT id, name, category, event_date, city, lead_score, lead_temp, score_next, status FROM inquiries
        WHERE is_deleted = 0 AND lead_temp IN ('hot','warm') ORDER BY lead_score DESC, id DESC LIMIT 6");
    $li = '';
    foreach ($list as $r) {
        $li .= '<li><a href="' . h(url(['p' => 'lead', 'id' => $r['id']])) . '"><span class="score-chip temp-' . h($r['lead_temp']) . '">' . (int)$r['lead_score'] . '</span><span><b>' . h($r['name'] ?: 'Unnamed') . '</b> ' . status_pill((string)$r['status'])
            . '<br><span class="muted tiny">' . h($r['category']) . ($r['event_date'] ? ' · ' . h(fmt_d((string)$r['event_date'])) : '') . ($r['city'] ? ' · ' . h($r['city']) : '') . '</span>'
            . ($r['score_next'] ? '<br><span class="tiny">👉 ' . h(mb_substr((string)$r['score_next'], 0, 110)) . '</span>' : '') . '</span>' . temp_badge((string)$r['lead_temp'], (int)$r['lead_score']) . '</a></li>';
    }
    $admin = is_admin($GLOBALS['user'] ?? null);
    return '<div class="card"><div class="card-head"><h2>🔥 Hottest leads — act on these first</h2><div class="btn-row">'
        . '<a class="tiny" href="' . h(url(['p' => 'leads', 'view' => 'all', 'sort' => 'hot'])) . '">All by score →</a>'
        . ($admin ? '<form method="post" action="./" data-confirm="Score all open leads now (uses a little AI)?">' . csrf_field() . '<input type="hidden" name="back" value="./"><input type="hidden" name="do" value="score_all"><button class="btn btn-ghost btn-sm">↻ Score all</button></form>' : '')
        . '</div></div><ul class="mini-list">' . ($li ?: '<li class="muted empty">No hot or warm leads yet — scores appear as leads are checked.</li>') . '</ul></div>';
}

// ================================================================= Junk protection report
function junk_report_card(): string
{
    $j = junk_totals();
    $rows = '';
    $max = max(1, ...array_values($j['by_kind'] ?: [1]));
    foreach ($j['by_kind'] as $k => $n) {
        $rows .= '<li><span>' . h(JUNK_KINDS[$k] ?? $k) . '</span><progress max="' . $max . '" value="' . $n . '"></progress><b>' . number_format($n) . '</b></li>';
    }
    // last 30 days, per day (SVG bars)
    $days = [];
    for ($i = 29; $i >= 0; $i--) $days[date('Y-m-d', strtotime("-$i day"))] = 0;
    foreach (rows("SELECT day, SUM(n) n FROM junk_stats WHERE day >= :d AND kind <> 'bot_cleanup' GROUP BY day", [':d' => array_key_first($days)]) as $r) {
        if (isset($days[$r['day']])) $days[$r['day']] = (int)$r['n'];
    }
    $mx = max(1, ...array_values($days));
    $svg = '<svg class="chart" viewBox="0 0 620 120" role="img" aria-label="Junk blocked per day, last 30 days">';
    $i = 0;
    foreach ($days as $d => $n) {
        $x = 10 + $i * 20;
        $hgt = round($n / $mx * 90, 1);
        $svg .= '<g><title>' . h(date('d M', strtotime($d)) . ': ' . $n . ' blocked') . '</title><rect class="bar-spam" x="' . $x . '" y="' . (100 - $hgt) . '" width="14" height="' . max($hgt, $n ? 2 : 0) . '" rx="2"/></g>';
        if ($i % 5 === 0 || $i === 29) $svg .= '<text class="axis" x="' . ($x + 7) . '" y="116" text-anchor="middle">' . date('d M', strtotime($d)) . '</text>';
        $i++;
    }
    $svg .= '</svg>';
    return '<div class="card shield-card"><div class="card-head"><h2>🛡 Junk protection report</h2><span class="tiny muted">counts are kept even after spam is auto-deleted</span></div>'
        . '<div class="shield-kpis"><div><span>All time</span><b>' . number_format($j['all']) . '</b></div><div><span>Today</span><b>' . number_format($j['today']) . '</b></div>'
        . '<div><span>Last 7 days</span><b>' . number_format($j['d7']) . '</b></div><div><span>Last 30 days</span><b>' . number_format($j['d30']) . '</b></div></div>'
        . '<div class="grid2"><div><h3>What was blocked</h3><ul class="barlist">' . ($rows ?: '<li class="muted">Nothing yet</li>') . '</ul></div>'
        . '<div><h3>Per day · last 30 days (excl. the one-time cleanup)</h3>' . $svg . '</div></div></div>';
}

// ================================================================= Website: mobile contact bar + booking popup
function site_contact_card(string $backField): string
{
    $chk = fn($k) => setting($k) !== '0' ? ' checked' : '';
    $miss = (setting('site_phone') === '' && setting('site_whatsapp') === '') ? '<div class="alert alert-warn">Add a phone and/or WhatsApp number — until then the <b>Call</b> and <b>WhatsApp</b> buttons stay hidden on the website.</div>' : '';
    return '<div class="card"><h2>📱 Mobile contact bar &amp; booking popup</h2>'
        . '<p class="tiny muted">On phones a bar sits at the bottom of every page: <b>Call · Book Now · WhatsApp · Chat · Email</b>. Every “Book” link or button on the site opens a quick booking form in a popup (leads land in the CRM with source “Booking Popup”).</p>'
        . $miss
        . '<form method="post" action="./" class="stack">' . csrf_field() . $backField . '<input type="hidden" name="do" value="site_contact_save">'
        . '<div class="row2"><label>Call number<input name="site_phone" value="' . h(setting('site_phone')) . '" placeholder="98XXXXXXXX" inputmode="tel"></label>'
        . '<label>WhatsApp number (blank = same as call)<input name="site_whatsapp" value="' . h(setting('site_whatsapp')) . '" placeholder="98XXXXXXXX" inputmode="tel"></label></div>'
        . '<label>Email for the Email button<input type="email" name="site_email" value="' . h(setting('site_email')) . '"></label>'
        . '<div class="row-form"><label class="inline chk"><input type="checkbox" name="site_topbar" value="1"' . $chk('site_topbar') . '> Top contact strip (phone · email)</label>'
        . '<label class="inline chk"><input type="checkbox" name="site_bar" value="1"' . $chk('site_bar') . '> Mobile bottom bar</label>'
        . '<label class="inline chk"><input type="checkbox" name="site_popup" value="1"' . $chk('site_popup') . '> Booking popup for “Book” links</label>'
        . '<label class="inline chk"><input type="checkbox" name="site_desktop_book" value="1"' . $chk('site_desktop_book') . '> Floating “Book Now” on desktop</label></div>'
        . '<div class="btn-row end"><button class="btn btn-gold" type="submit">Save</button></div></form></div>';
}
