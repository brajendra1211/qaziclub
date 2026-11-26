<?php
/**
 * QAZI CLUB CRM — lead scoring (Hot / Warm / Cold).
 * Final score = 50% transparent rules (free) + 50% AI judgement (Claude, structured JSON),
 * or 100% rules when AI is unavailable. Only open leads are scored.
 */

require_once __DIR__ . '/ai.php';

const SCORE_OPEN_STATUSES = ['new', 'contacted', 'follow_up', 'negotiation'];
const SCORE_TEMPS = ['hot' => '🔥 Hot', 'warm' => '🌤 Warm', 'cold' => '❄ Cold'];
const SCORE_HOT = 70;
const SCORE_WARM = 40;

function score_temp(int $s): string
{
    return $s >= SCORE_HOT ? 'hot' : ($s >= SCORE_WARM ? 'warm' : 'cold');
}

/** Transparent rule-based score. Returns [score 0..100, parts[label => points]]. */
function score_rules(array $L): array
{
    $pdo = db();
    $parts = ['Base' => 30];
    $add = function (string $k, int $p) use (&$parts) { if ($p !== 0) $parts[$k] = ($parts[$k] ?? 0) + $p; };
    $id = (int)$L['id'];

    // event date
    $ev = trim((string)$L['event_date']);
    if ($ev !== '' && ($ts = strtotime(substr($ev, 0, 10)))) {
        $days = (int)floor(($ts - strtotime(date('Y-m-d'))) / 86400);
        if ($days < 0) $add('Event date already passed', -15);
        elseif ($days < 15) $add('Event very soon (<15 days) — urgent', 10);
        elseif ($days <= 120) $add('Event date in the sweet spot (15–120 days)', 20);
        elseif ($days <= 240) $add('Event date 4–8 months away', 10);
        else $add('Event date far away (8+ months)', 3);
    } else {
        $add('No event date yet', -5);
    }

    // category value
    $cat = (string)$L['category'];
    $catPts = ['Brand Collaborations & Endorsements' => 15, 'Brand Collaboration' => 15, 'Corporate Events' => 15, 'Royal Milestones & VIP' => 15,
        'Live Concerts & Live Shows' => 10, 'College Fest' => 10, 'Clubs & Superlounges' => 8, 'Meet Qazi in Person' => 3];
    $add('Category: ' . ($cat ?: '—'), $catPts[$cat] ?? 0);

    // budget / money signals
    $txt = strtolower((string)$L['message'] . ' ' . (string)$L['budget']);
    if ((float)$L['deal_value'] > 0) $add('Deal value set', 10);
    elseif (preg_match('/(₹|rs\.?|inr)?\s*\d[\d,.]*\s*(k|lakh|lac|l\b|cr|crore|000)/u', $txt)) $add('Budget mentioned', 10);

    // contact quality
    $d = phone_digits((string)$L['phone']);
    $local = strlen($d) === 12 && str_starts_with($d, '91') ? substr($d, 2) : $d;
    $okPhone = strlen($local) === 10 && preg_match('/^[6-9]/', $local) && !preg_match('/^(\d)\1{6,}$/', $local);
    $okMail = filter_var((string)$L['email'], FILTER_VALIDATE_EMAIL) !== false;
    if ($okPhone) $add('Valid mobile number', 8);
    if ($okMail) $add('Valid email', 4);
    if ($okPhone && $okMail) $add('Both phone and email', 2);
    if (!$okPhone && !$okMail) $add('No reliable contact', -15);

    // audience size
    $g = (int)preg_replace('/\D+/', '', (string)$L['expected_guests']);
    if ($g >= 1000 && $g < 1000000) $add('Large audience (1000+)', 8);
    elseif ($g >= 300 && $g < 1000000) $add('Audience 300+', 5);

    // organisation named
    if (preg_match('/^Entity\/Organization:\s*\S{3,}/m', (string)$L['message']) && !preg_match('/Organization:\s*(xyz|test|na|n\/a)\b/i', (string)$L['message'])) {
        $add('Organisation / brand named', 5);
    }

    // pipeline stage + engagement
    $add('Stage: ' . (LEAD_STATUSES[$L['status']] ?? $L['status']), ['negotiation' => 15, 'follow_up' => 5, 'contacted' => 5][$L['status']] ?? 0);
    $st = $pdo->prepare("SELECT
        SUM(type IN ('contact','whatsapp') AND actor <> 'system') c,
        SUM(type = 'note' AND actor NOT IN ('system','ai-assistant')) n
        FROM activity WHERE lead_id = :id");
    $st->execute([':id' => $id]);
    $eng = $st->fetch() ?: [];
    if ((int)($eng['c'] ?? 0) > 0) $add('Team has been in touch', 5);
    if ((int)($eng['n'] ?? 0) > 0) $add('Team notes on lead', 3);
    $paid = (float)$pdo->query('SELECT COALESCE(SUM(amount),0) FROM payments WHERE lead_id = ' . $id)->fetchColumn();
    if ($paid > 0) $add('Payment received', 25);
    if ((int)($L['chat_session_id'] ?? 0) > 0) $add('Chatted with the website assistant', 5);

    // repeat / returning client
    if ($local !== '' || $okMail) {
        $q = $pdo->prepare("SELECT SUM(status IN ('booked','completed')) b, COUNT(*) n FROM inquiries WHERE id <> :id AND is_deleted = 0 AND status <> 'spam' AND (" .
            ($local !== '' ? 'phone LIKE :ph' : '0') . ($okMail ? ' OR LOWER(email) = :em' : '') . ')');
        $p = [':id' => $id];
        if ($local !== '') $p[':ph'] = '%' . substr($local, -10);
        if ($okMail) $p[':em'] = strtolower((string)$L['email']);
        $q->execute($p);
        $rep = $q->fetch() ?: [];
        if ((int)($rep['b'] ?? 0) > 0) $add('Repeat client (booked before)', 20);
        elseif ((int)($rep['n'] ?? 0) > 0) $add('Enquired before', 5);
    }

    // junk and staleness
    $js = (int)$L['spam_score'];
    if ($js >= setting_int('spam_threshold')) $add('High junk score', -50);
    elseif ($js >= setting_int('suspect_threshold')) $add('Suspicious signals', -20);
    if ((int)$L['is_duplicate']) $add('Duplicate enquiry', -10);
    $age = (time() - (int)strtotime((string)$L['created_at'])) / 86400;
    if ($L['status'] === 'new' && $age > 14) $add('No action for 2+ weeks', -15);

    $score = max(0, min(100, array_sum($parts)));
    return [$score, $parts];
}

/** AI judgement as structured JSON. Returns ['ok', 'score', 'reason', 'next']. */
function score_ai(array $L, array $parts): array
{
    if (!ai_configured()) return ['ok' => false];
    $acts = [];
    foreach (rows_ai('SELECT created_at, actor, type, body FROM activity WHERE lead_id = :id ORDER BY id DESC LIMIT 12', [':id' => $L['id']]) as $a) {
        $acts[] = substr((string)$a['created_at'], 0, 16) . ' ' . $a['actor'] . ' [' . $a['type'] . '] ' . mb_substr(preg_replace('/\s+/', ' ', (string)$a['body']), 0, 200);
    }
    $chat = (int)($L['chat_session_id'] ?? 0) > 0 ? mb_substr(chat_transcript_text((int)$L['chat_session_id']), 0, 6000) : '';
    $ev = (string)$L['event_date'];
    $days = $ev !== '' && strtotime($ev) ? (int)floor((strtotime(substr($ev, 0, 10)) - strtotime(date('Y-m-d'))) / 86400) : null;
    $paid = (float)db()->query('SELECT COALESCE(SUM(amount),0) FROM payments WHERE lead_id = ' . (int)$L['id'])->fetchColumn();
    $facts = "Today: " . date('Y-m-d') . "\nStatus: " . ($L['status']) . "\nCategory: " . $L['category'] . "\nSource: " . $L['source']
        . "\nEvent date: " . ($ev ?: 'not given') . ($days !== null ? " ($days days from today)" : '') . "\nCity: " . $L['city'] . "\nExpected audience: " . $L['expected_guests']
        . "\nSlot: " . $L['slot_or_duration'] . "\nBudget field: " . $L['budget'] . "\nDeal value: " . (float)$L['deal_value'] . "\nPaid so far: $paid"
        . "\nHas phone: " . ($L['phone'] !== '' ? 'yes' : 'no') . " | Has email: " . ($L['email'] !== '' ? 'yes' : 'no')
        . "\nJunk score: " . (int)$L['spam_score'] . "\nReceived: " . $L['created_at']
        . "\n\nClient message:\n" . mb_substr((string)$L['message'], 0, 2000)
        . "\n\nRecent activity (newest first):\n" . ($acts ? implode("\n", $acts) : '(none)')
        . ($chat !== '' ? "\n\nWebsite chat transcript:\n$chat" : '')
        . "\n\nRule-based signals: " . json_encode($parts, JSON_UNESCAPED_UNICODE);
    $system = 'You assess booking leads for the live-performance artist Qazi Touqeer (singer/performer; college fests, concerts, weddings and sangeets, corporate events, clubs, brand collaborations). '
        . 'Estimate how likely this lead is to turn into a paid booking soon, from 0 (no chance / junk) to 100 (almost certain). '
        . 'Weigh: a real decision-maker, a concrete date and venue, budget fit, urgency, how engaged they are with the team, and red flags (vague, fake details, fan messages without booking intent, sales pitches). '
        . 'Give a one-sentence reason in plain English and one short, concrete next action for the team.';
    try {
        $model = ai_model();
        $r = ai_client()->beta->messages->create(
            model: $model,
            maxTokens: 2000,
            system: $system,
            messages: [['role' => 'user', 'content' => $facts]],
            outputConfig: [
                'effort' => 'low',
                'format' => [
                    'type' => 'json_schema',
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'score' => ['type' => 'integer', 'description' => '0-100 likelihood of a paid booking'],
                            'reason' => ['type' => 'string'],
                            'next_action' => ['type' => 'string'],
                        ],
                        'required' => ['score', 'reason', 'next_action'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            betas: ['server-side-fallback-2026-07-01'],
            fallbacks: 'default',
        );
        ai_log_usage(-1, $model, $r, (string)$r->stopReason, '');
        if ($r->stopReason === 'refusal') return ['ok' => false];
        $txt = '';
        foreach ($r->content as $b) if ($b->type === 'text') $txt .= $b->text;
        $j = json_decode(trim($txt), true);
        if (!is_array($j) || !isset($j['score'])) return ['ok' => false];
        return ['ok' => true, 'score' => max(0, min(100, (int)$j['score'])), 'reason' => mb_substr((string)$j['reason'], 0, 400), 'next' => mb_substr((string)$j['next_action'], 0, 200)];
    } catch (\Throwable $e) {
        ai_log_usage(-1, ai_model(), null, 'error', $e->getMessage());
        return ['ok' => false];
    }
}

/** AI scoring calls made today (separate safety limit from chat replies). */
function score_ai_calls_today(): int
{
    return (int)rows_ai('SELECT COUNT(*) c FROM ai_usage WHERE session_id = -1 AND created_at >= :t', [':t' => date('Y-m-d') . ' 00:00:00'])[0]['c'];
}

/**
 * (Re)score one lead. $useAi: ask Claude (when configured and under today's limit); otherwise keep the last AI opinion.
 * Logs an activity line and alerts the team when the temperature changes (hot alerts are emailed / WhatsApp'd).
 */
function score_lead(int $id, bool $useAi = true): ?array
{
    $L = rows_ai('SELECT * FROM inquiries WHERE id = :id', [':id' => $id])[0] ?? null;
    if (!$L) return null;
    $pdo = db();
    if ((int)$L['is_deleted'] === 1 || !in_array($L['status'], SCORE_OPEN_STATUSES, true)) {
        $pdo->prepare("UPDATE inquiries SET lead_temp = '', score_dirty = 0 WHERE id = :id")->execute([':id' => $id]);
        return null;
    }
    [$rule, $parts] = score_rules($L);
    $ai = ['ok' => false];
    if ($useAi && score_ai_calls_today() < max(10, setting_int('score_ai_daily_cap'))) {
        $ai = score_ai($L, $parts);
    }
    if ($ai['ok']) {
        $aiScore = $ai['score'];
        $reason = $ai['reason'];
        $next = $ai['next'];
        $aiAt = now();
    } else {
        $aiScore = (int)$L['ai_score'];
        $reason = (string)$L['score_reason'];
        $next = (string)$L['score_next'];
        $aiAt = (string)$L['ai_scored_at'];
    }
    $final = $aiScore >= 0 && $aiAt !== '' ? (int)round(($rule + $aiScore) / 2) : $rule;
    if ($aiAt === '' || $aiScore < 0) {
        $top = $parts;
        unset($top['Base']);
        arsort($top);
        $reason = 'Rule-based: ' . implode(', ', array_slice(array_keys(array_filter($top, fn($v) => $v > 0)), 0, 3)) . '.';
        $next = $next ?: 'Call or WhatsApp to confirm date, venue and budget.';
    }
    $temp = score_temp($final);
    $old = (string)$L['lead_temp'];
    if ($old !== $temp) {
        log_activity($id, 'system', 'score', 'Lead is now ' . strtoupper($temp) . ' (' . $final . '/100) — ' . $reason);
    }
    $pdo->prepare('UPDATE inquiries SET lead_score = :s, lead_temp = :t, score_reason = :r, score_next = :n, score_parts = :p, scored_at = :at,
        ai_score = :ai, ai_scored_at = :aiat, score_dirty = 0 WHERE id = :id')->execute([
        ':s' => $final, ':t' => $temp, ':r' => $reason, ':n' => $next, ':p' => json_encode(['rule' => $rule, 'parts' => $parts], JSON_UNESCAPED_UNICODE),
        ':at' => now(), ':ai' => $aiScore, ':aiat' => $aiAt, ':id' => $id,
    ]);
    if ($temp === 'hot' && $old !== 'hot' && empty($GLOBALS['score_silent'])) {
        score_hot_alert($L, $final, $reason, $next);
    }
    return ['score' => $final, 'temp' => $temp, 'rule' => $rule, 'ai' => $ai['ok'] ? $aiScore : null, 'reason' => $reason, 'next' => $next];
}

function score_hot_alert(array $L, int $score, string $reason, string $next): void
{
    $id = (int)$L['id'];
    $link = 'https://qaziclub.com/crm/?p=lead&id=' . $id;
    $msg = "🔥 HOT lead #$id ($score/100)\n👤 " . ($L['name'] ?: 'Unnamed') . "\n📞 " . $L['phone'] . "\n🎤 " . $L['category'] . ($L['event_date'] ? "\n📅 " . $L['event_date'] : '') . ($L['city'] ? "\n📍 " . $L['city'] : '')
        . "\nWhy: $reason\nNext: $next\n➡️ $link";
    try {
        if (wa_configured()) foreach (wa_admin_numbers() as $n) wa_send_text($n, $msg, $id, 'hot_alert');
        $to = setting('notify_email');
        if ($to !== '' && setting('notify_mode') !== 'off' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $subject = '=?UTF-8?B?' . base64_encode("🔥 HOT lead #$id: " . ($L['name'] ?: 'Unnamed') . " ($score/100)") . '?=';
            $html = '<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6"><h2 style="margin:0 0 8px">🔥 Hot lead #' . $id . ' — ' . $score . '/100</h2>'
                . '<p><b>' . h($L['name']) . '</b> · ' . h($L['phone']) . ' · ' . h($L['email']) . '<br>' . h($L['category']) . ($L['event_date'] ? ' · ' . h($L['event_date']) : '') . ($L['city'] ? ' · ' . h($L['city']) : '') . '</p>'
                . '<p><b>Why:</b> ' . h($reason) . '<br><b>Next:</b> ' . h($next) . '</p><p><a href="' . h($link) . '" style="background:#B68938;color:#fff;padding:10px 20px;border-radius:30px;text-decoration:none;font-weight:bold">Open lead</a></p></div>';
            @mail($to, $subject, $html, "MIME-Version: 1.0\r\nContent-type: text/html; charset=UTF-8\r\nFrom: Qazi Club CRM <info@qaziclub.com>", '-f info@qaziclub.com');
        }
    } catch (\Throwable $e) {
        error_log('[qazi-score] hot alert: ' . $e->getMessage());
    }
}

function temp_badge(string $temp, int $score): string
{
    if (!isset(SCORE_TEMPS[$temp])) return '';
    return '<span class="pill temp-' . h($temp) . '" title="Lead score ' . $score . '/100">' . SCORE_TEMPS[$temp] . ' ' . $score . '</span>';
}
