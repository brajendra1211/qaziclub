<?php
/**
 * QAZI CLUB CRM — AI assistant admin: settings, knowledge base ("training"), test playground,
 * and the live chat inbox: full visitor tracing, AI action trace, live updates, human takeover
 * with automatic AI take-back, reply drafts, summaries, export. Included by panel.php.
 */

require_once __DIR__ . '/../lib/ai.php';

const KB_KINDS = ['faq' => 'FAQ', 'fact' => 'Fact', 'rule' => 'Rule', 'correction' => 'Correction'];
const AI_ADMIN_ACTIONS = ['ai_settings_save', 'ai_test_api', 'ai_refresh_site', 'kb_add', 'kb_update', 'kb_toggle', 'kb_delete', 'ai_test_send', 'ai_test_reset', 'chat_correct', 'chat_block'];

function ai_inbox_count(): int
{
    return (int)scalar("SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND (needs_human = 1 OR admin_unread > 0) AND last_at >= :t", [':t' => date('Y-m-d H:i:s', time() - 3 * 86400)]);
}

function chats_online_now(): int
{
    return (int)scalar("SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND last_seen >= :t", [':t' => date('Y-m-d H:i:s', time() - 30)]);
}

function ai_dash_kpi(): string
{
    $t0 = today() . ' 00:00:00';
    $chats = (int)scalar('SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND created_at >= :t', [':t' => $t0]);
    $leads = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE source = 'AI Chat Assistant' AND status <> 'spam' AND created_at >= :t", [':t' => date('Y-m-d H:i:s', time() - 30 * 86400)]);
    $on = chats_online_now();
    return '<a class="kpi" href="' . h(url(['p' => 'chats'])) . '"><span>AI chats today</span><b>' . $chats . '</b><small>' . ($on ? '🟢 ' . $on . ' chatting now · ' : '') . $leads . ' real leads by AI (30 days)</small></a>';
}

function sess_json(array $s, string $k): array
{
    return json_decode((string)($s[$k] ?? ''), true) ?: [];
}

function is_online(array $s): bool
{
    return (string)$s['last_seen'] !== '' && time() - (int)strtotime((string)$s['last_seen']) < 30;
}

function fmt_ms(int $ms): string
{
    return $ms >= 1000 ? round($ms / 1000, 1) . 's' : $ms . 'ms';
}

// ================================================================= POST
function ai_admin_post(string $do, array $user, string $actor): void
{
    $pdo = db();
    $ajax = pv('ajax') === '1';
    $jsonOut = function (array $p): never {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    switch ($do) {
        case 'ai_settings_save': {
            $key = trim((string)($_POST['ai_api_key'] ?? ''));
            if (pv('ai_key_clear') === '1') {
                save_setting('ai_api_key', '');
                audit($actor, 'ai_key_removed');
            } elseif ($key !== '') {
                if (!preg_match('/^[\x21-\x7E]{20,300}$/', $key)) {
                    flash('error', 'That API key does not look valid.');
                    redirect(back_url());
                }
                save_setting('ai_api_key', $key);
                audit($actor, 'ai_key_updated', '…' . substr($key, -4));
            }
            $chips = array_slice(array_values(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 40), explode("\n", str_replace("\r", '', (string)($_POST['ai_chips'] ?? '')))))), 0, 6);
            save_setting('ai_enabled', pv('ai_enabled') === '1' ? '1' : '0');
            save_setting('ai_persona', mb_substr(pv('ai_persona'), 0, 40) ?: 'Zoya');
            save_setting('ai_greeting', mb_substr(trim((string)($_POST['ai_greeting'] ?? '')), 0, 500));
            save_setting('ai_chips', implode("\n", $chips));
            save_setting('ai_rules', mb_substr(trim(str_replace("\r", '', (string)($_POST['ai_rules'] ?? ''))), 0, 3000));
            $wa = wa_phone(pv('ai_contact_whatsapp'));
            save_setting('ai_contact_whatsapp', wa_phone_ok($wa) ? $wa : '');
            save_setting('chat_takeback_secs', (string)(in_array((int)pv('chat_takeback_secs'), [0, 30, 60, 120, 300, 600], true) ? (int)pv('chat_takeback_secs') : 60));
            save_setting('ai_daily_cap', (string)min(5000, max(10, (int)pv('ai_daily_cap', '400'))));
            save_setting('ai_session_cap', (string)min(200, max(5, (int)pv('ai_session_cap', '30'))));
            audit($actor, 'ai_settings_save');
            flash('ok', 'AI assistant settings saved. Changes apply to new chats.' . ($key !== '' ? ' Click “Test API” to verify the key.' : ''));
            redirect(back_url());
        }

        case 'ai_test_api': {
            if (setting('ai_api_key') === '') { flash('error', 'Add the Claude API key first.'); redirect(back_url()); }
            $r = ai_simple('You are a connectivity check.', 'Reply with exactly: Connected', 0, 300);
            flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Claude API connected ✓ — reply: “' . mb_substr($r['text'], 0, 60) . '”' : 'API test failed: ' . $r['error']);
            redirect(back_url());
        }

        case 'ai_refresh_site': {
            $r = ai_crawl_site();
            audit($actor, 'ai_refresh_site', $r['pages'] . ' pages');
            flash('ok', 'Website knowledge refreshed: ' . $r['pages'] . ' pages, ' . number_format($r['chars']) . ' characters. New chats will use it.');
            redirect(back_url());
        }

        case 'kb_add':
        case 'kb_update': {
            $kind = isset(KB_KINDS[pv('kind')]) ? pv('kind') : 'fact';
            $title = mb_substr(pv('title'), 0, 160);
            $content = mb_substr(trim(str_replace("\r", '', (string)($_POST['content'] ?? ''))), 0, 4000);
            if ($title === '' || $content === '') { flash('error', 'Title and content are required.'); redirect(back_url()); }
            if ($do === 'kb_add') {
                $pdo->prepare('INSERT INTO kb_entries (kind, title, content, enabled, created_at, updated_at, actor) VALUES (:k, :t, :c, 1, :n, :n, :a)')
                    ->execute([':k' => $kind, ':t' => $title, ':c' => $content, ':n' => now(), ':a' => $actor]);
                flash('ok', 'Knowledge added. New chats will use it.');
            } else {
                $pdo->prepare('UPDATE kb_entries SET kind = :k, title = :t, content = :c, updated_at = :n, actor = :a WHERE id = :id')
                    ->execute([':k' => $kind, ':t' => $title, ':c' => $content, ':n' => now(), ':a' => $actor, ':id' => (int)pv('id')]);
                flash('ok', 'Knowledge updated.');
            }
            audit($actor, $do, $title);
            redirect(back_url());
        }

        case 'kb_toggle': {
            $pdo->prepare('UPDATE kb_entries SET enabled = 1 - enabled, updated_at = :n WHERE id = :id')->execute([':n' => now(), ':id' => (int)pv('id')]);
            flash('ok', 'Updated.');
            redirect(back_url());
        }

        case 'kb_delete': {
            $pdo->prepare('DELETE FROM kb_entries WHERE id = :id')->execute([':id' => (int)pv('id')]);
            audit($actor, 'kb_delete', pv('id'));
            flash('ok', 'Knowledge entry deleted.');
            redirect(back_url());
        }

        case 'chat_correct': {
            $m = rows('SELECT * FROM chat_messages WHERE id = :id AND role = :r', [':id' => (int)pv('msg_id'), ':r' => 'assistant'])[0] ?? null;
            $fix = mb_substr(trim(str_replace("\r", '', (string)($_POST['correction'] ?? ''))), 0, 2000);
            if (!$m || $fix === '') { flash('error', 'Write the better answer first.'); redirect(back_url()); }
            $q = rows("SELECT body FROM chat_messages WHERE session_id = :s AND id < :id AND role = 'user' ORDER BY id DESC LIMIT 1", [':s' => $m['session_id'], ':id' => $m['id']])[0]['body'] ?? '';
            $pdo->prepare('INSERT INTO kb_entries (kind, title, content, enabled, created_at, updated_at, actor) VALUES (:k, :t, :c, 1, :n, :n, :a)')->execute([
                ':k' => 'correction', ':t' => 'When asked: ' . mb_substr(preg_replace('/\s+/', ' ', $q), 0, 120), ':n' => now(), ':a' => $actor,
                ':c' => "Visitor asked: " . mb_substr($q, 0, 600) . "\nWrong/weak answer given before: " . mb_substr((string)$m['body'], 0, 600) . "\nCorrect answer / how to handle it: " . $fix,
            ]);
            audit($actor, 'chat_correct', 'msg #' . $m['id']);
            flash('ok', 'Thanks — saved as a correction. The assistant will follow it in new chats.');
            redirect(back_url());
        }

        case 'ai_test_send': {
            if (!ai_configured()) { flash('error', 'Enable the assistant and add the API key first.'); redirect(back_url()); }
            $text = mb_substr(trim((string)($_POST['text'] ?? '')), 0, 1000);
            if ($text === '') redirect(back_url());
            $tok = (string)($_SESSION['ai_test_token'] ?? '');
            $sess = $tok !== '' ? chat_session_by_token($tok) : null;
            if (!$sess) {
                $tok = bin2hex(random_bytes(24));
                $_SESSION['ai_test_token'] = $tok;
                $sess = chat_session_create($tok, ['ip' => client_ip(), 'ua' => (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'page' => '/ (admin test)'], true);
            }
            chat_add_message((int)$sess['id'], 'user', $text, $actor);
            chat_session_set($sess, ['user_msgs' => (int)$sess['user_msgs'] + 1]);
            $res = ai_run_turn($sess, $text);
            chat_add_message((int)$sess['id'], 'assistant', $res['reply'], $res['ok'] ? 'ai' : 'fallback', (string)$res['meta']);
            ai_run_after();
            redirect(back_url());
        }

        case 'ai_test_reset': {
            $tok = (string)($_SESSION['ai_test_token'] ?? '');
            if ($tok !== '' && ($s = chat_session_by_token($tok))) {
                foreach (['chat_messages', 'chat_events'] as $t) $pdo->prepare("DELETE FROM $t WHERE session_id = :id")->execute([':id' => $s['id']]);
                $pdo->prepare('DELETE FROM chat_sessions WHERE id = :id AND is_test = 1')->execute([':id' => $s['id']]);
            }
            unset($_SESSION['ai_test_token']);
            flash('ok', 'Test chat cleared. The next test uses the latest settings and knowledge.');
            redirect(back_url());
        }

        // ---- live chat (staff and admins; block is admin-only)
        case 'chat_reply':
        case 'chat_takeover':
        case 'chat_release':
        case 'chat_mark':
        case 'chat_block':
        case 'chat_summary':
        case 'chat_suggest': {
            $sid = (int)pv('id');
            $s = rows('SELECT * FROM chat_sessions WHERE id = :id', [':id' => $sid])[0] ?? null;
            if (!$s) { $ajax ? $jsonOut(['ok' => false, 'error' => 'Chat not found']) : null; flash('error', 'Chat not found.'); redirect('./?p=chats'); }
            $name = $user['display_name'] !== '' ? explode(' ', (string)$user['display_name'])[0] : 'Team';
            if ($do === 'chat_suggest') {
                if (!ai_configured()) $jsonOut(['ok' => false, 'error' => 'AI is not connected yet.']);
                $r = ai_suggest_reply($sid, $name);
                $jsonOut(['ok' => $r['ok'], 'text' => $r['text'], 'error' => $r['error']]);
            }
            if ($do === 'chat_summary') {
                if (!ai_configured()) { flash('error', 'AI is not connected yet.'); redirect(back_url()); }
                $r = ai_chat_summary($sid);
                if ($r['ok']) {
                    chat_session_set($s, ['summary' => mb_substr($r['text'], 0, 3000)]);
                    if ((int)$s['lead_id'] > 0) log_activity((int)$s['lead_id'], 'ai-assistant', 'note', "Chat summary:\n" . $r['text']);
                }
                flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Summary ready.' : 'Could not summarise: ' . $r['error']);
                redirect(back_url());
            }
            if ($do === 'chat_reply') {
                $text = mb_substr(trim(str_replace("\r", '', (string)($_POST['text'] ?? ''))), 0, 2000);
                if ($text === '') { $ajax ? $jsonOut(['ok' => false, 'error' => 'Empty reply']) : null; redirect(back_url()); }
                if ($s['mode'] !== 'human') {
                    chat_add_message($sid, 'note', ($user['display_name'] !== '' ? $name . ' from the Qazi Club team' : 'A member of the Qazi Club team') . ' joined the chat.', $actor);
                }
                chat_add_message($sid, 'human', $text, $actor);
                chat_history_append($s, [['role' => 'assistant', 'content' => [['type' => 'text', 'text' => "(Team member {$name} replied personally): " . $text]]]]);
                chat_session_set($s, ['mode' => 'human', 'needs_human' => 0, 'admin_unread' => 0, 'pending_since' => '', 'admin_seen' => now()]);
                if ((int)$s['lead_id'] > 0) {
                    log_activity((int)$s['lead_id'], $actor, 'contact', 'Replied in website chat: ' . mb_substr($text, 0, 300));
                    mark_first_response((int)$s['lead_id']);
                }
                audit($actor, 'chat_reply', 'chat #' . $sid);
                if ($ajax) $jsonOut(['ok' => true]);
                flash('ok', 'Reply sent.');
                redirect(back_url());
            }
            if ($do === 'chat_takeover') {
                chat_add_message($sid, 'note', ($user['display_name'] !== '' ? $name . ' from the Qazi Club team' : 'A member of the Qazi Club team') . ' joined the chat.', $actor);
                chat_add_message($sid, 'trace', '🙋 ' . $actor . ' took over — AI paused.', $actor);
                chat_session_set($s, ['mode' => 'human', 'needs_human' => 0, 'admin_seen' => now()]);
                flash('ok', 'You took over. The AI stays quiet; if you don’t answer a new visitor message within ' . (setting_int('chat_takeback_secs') ?: '∞') . ' seconds, the AI replies.');
            } elseif ($do === 'chat_release') {
                chat_add_message($sid, 'note', 'You are chatting with ' . (setting('ai_persona') ?: 'our assistant') . ' (virtual assistant) again.', $actor);
                chat_add_message($sid, 'trace', '🤖 ' . $actor . ' handed the chat back to the AI.', $actor);
                chat_session_set($s, ['mode' => 'bot', 'pending_since' => '']);
                flash('ok', 'Handed back to the AI assistant.');
            } elseif ($do === 'chat_block') {
                if ((string)$s['ip'] !== '') {
                    $pdo->prepare('INSERT OR IGNORE INTO blocklist (kind, value, note, created_at) VALUES (:k, :v, :n, :t)')->execute([':k' => 'ip', ':v' => $s['ip'], ':n' => 'From website chat #' . $sid, ':t' => now()]);
                }
                if ((string)$s['verdict'] === '') junk_count('manual_spam');
                chat_session_set($s, ['verdict' => 'junk', 'verdict_reason' => 'Blocked by ' . $actor, 'needs_human' => 0, 'admin_unread' => 0]);
                if ((int)$s['lead_id'] > 0) {
                    $pdo->prepare("UPDATE inquiries SET status = 'spam', updated_at = :t WHERE id = :id")->execute([':t' => now(), ':id' => $s['lead_id']]);
                    log_activity((int)$s['lead_id'], $actor, 'spam', 'Visitor blocked from website chat');
                }
                chat_add_message($sid, 'trace', '🚫 ' . $actor . ' blocked this visitor (IP ' . $s['ip'] . ').', $actor);
                flash('ok', 'Visitor blocked. Their chats and forms now go straight to Spam.');
            } else {
                $op = pv('op');
                if ($op === 'junk') {
                    if ((string)$s['verdict'] === '') junk_count('manual_spam');
                    chat_session_set($s, ['verdict' => 'junk', 'verdict_reason' => 'Marked by ' . $actor, 'needs_human' => 0, 'admin_unread' => 0]);
                    if ((int)$s['lead_id'] > 0) {
                        $pdo->prepare("UPDATE inquiries SET status = 'spam', updated_at = :t WHERE id = :id")->execute([':t' => now(), ':id' => $s['lead_id']]);
                        log_activity((int)$s['lead_id'], $actor, 'spam', 'Website chat marked as junk');
                    }
                    flash('ok', 'Marked as junk. The assistant will give only short replies to this visitor.');
                } elseif ($op === 'not_junk') {
                    chat_session_set($s, ['verdict' => '', 'verdict_reason' => '']);
                    flash('ok', 'Junk mark removed.');
                } else {
                    chat_session_set($s, ['needs_human' => 0, 'admin_unread' => 0]);
                    flash('ok', 'Marked as handled.');
                }
            }
            audit($actor, $do, 'chat #' . $sid);
            redirect(back_url());
        }
    }
}

// ================================================================= AI settings / knowledge / test
function page_ai(array $user): void
{
    $tab = in_array(q('tab'), ['settings', 'knowledge', 'test'], true) ? q('tab') : 'settings';
    $back = '<input type="hidden" name="back" value="' . h(url(['p' => 'ai', 'tab' => $tab])) . '">';
    $tabs = '';
    foreach (['settings' => 'Settings', 'knowledge' => 'Knowledge & training', 'test' => 'Test chat'] as $k => $l) {
        $tabs .= '<a class="tab' . ($k === $tab ? ' active' : '') . '" href="' . h(url(['p' => 'ai', 'tab' => $k])) . '">' . h($l) . '</a>';
    }
    $state = ai_configured() ? '<span class="pill st-booked">Live on website</span>' : (setting('ai_api_key') === '' ? '<span class="pill st-lost">No API key</span>' : '<span class="pill pill-mute">Off</span>');
    $head = '<div class="page-head"><div><h1>AI website assistant</h1><p class="muted">' . h(setting('ai_persona')) . ' answers visitors 24×7 from your website and team knowledge, collects leads, and screens out junk.</p></div>' . $state . '</div>'
        . '<div class="tabs">' . $tabs . '</div>';

    if ($tab === 'settings') {
        $key = setting('ai_api_key');
        $since30 = date('Y-m-d H:i:s', time() - 30 * 86400);
        $chats30 = (int)scalar('SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND created_at >= :t', [':t' => $since30]);
        $leads30 = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE source = 'AI Chat Assistant' AND created_at >= :t AND status <> 'spam'", [':t' => $since30]);
        $junk30 = (int)scalar("SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND verdict <> '' AND created_at >= :t", [':t' => $since30]);
        $replies = (int)scalar("SELECT COUNT(*) FROM chat_messages WHERE role = 'assistant' AND actor = 'ai' AND created_at >= :t", [':t' => today() . ' 00:00:00']);
        $ms = [];
        foreach (rows("SELECT meta FROM chat_messages WHERE role = 'assistant' AND actor = 'ai' AND meta <> '' AND created_at >= :t ORDER BY id DESC LIMIT 300", [':t' => $since30]) as $r) {
            $mm = json_decode((string)$r['meta'], true);
            if (isset($mm['ms'])) $ms[] = (int)$mm['ms'];
        }
        $avg = $ms ? (int)(array_sum($ms) / count($ms)) : 0;
        $chk = fn($k) => setting($k) === '1' ? ' checked' : '';
        $body = $head
            . '<div class="kpis">'
            . '<div class="kpi"><span>Chats (30 days)</span><b>' . $chats30 . '</b><small>' . $leads30 . ' real leads · ' . $junk30 . ' junk screened</small></div>'
            . '<div class="kpi"><span>AI replies today</span><b>' . $replies . '</b><small>safety limit ' . setting_int('ai_daily_cap') . '/day</small></div>'
            . '<div class="kpi"><span>Avg. reply time</span><b>' . ($avg ? fmt_ms($avg) : '—') . '</b><small>last 30 days</small></div>'
            . '<div class="kpi"><span>Chatting now</span><b>' . chats_online_now() . '</b><small><a href="./?p=chats">open live chats →</a></small></div></div>'
            . '<form method="post" action="./" class="stack" autocomplete="off">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_settings_save">'
            . '<div class="grid2"><div class="card"><h2>Connection</h2><div class="stack">'
            . '<label class="inline chk"><input type="checkbox" name="ai_enabled" value="1"' . $chk('ai_enabled') . '> <b>Show the assistant on the website</b></label>'
            . '<label>Claude API key ' . ($key !== '' ? '<span class="pill st-booked">saved ••••' . h(substr($key, -4)) . '</span>' : '') . '<input type="password" name="ai_api_key" autocomplete="new-password" placeholder="' . ($key !== '' ? 'Saved — leave empty to keep' : 'sk-ant-…') . '"></label>'
            . ($key !== '' ? '<label class="inline chk"><input type="checkbox" name="ai_key_clear" value="1"> Remove saved key</label>' : '')
            . '<label>When a team member has taken over a chat and doesn’t answer the visitor…<select name="chat_takeback_secs">'
            . select_opts(['30' => 'AI replies after 30 seconds', '60' => 'AI replies after 1 minute', '120' => 'AI replies after 2 minutes', '300' => 'AI replies after 5 minutes', '600' => 'AI replies after 10 minutes', '0' => 'Never — wait for the team'], (string)setting_int('chat_takeback_secs')) . '</select></label>'
            . '<div class="row2"><label>Max AI replies per day (safety limit)<input type="number" name="ai_daily_cap" min="10" max="5000" value="' . setting_int('ai_daily_cap') . '"></label>'
            . '<label>Max messages per visitor chat<input type="number" name="ai_session_cap" min="5" max="200" value="' . setting_int('ai_session_cap') . '"></label></div>'
            . '<label>WhatsApp number to share with visitors (optional)<input name="ai_contact_whatsapp" value="' . h(setting('ai_contact_whatsapp')) . '" placeholder="98XXXXXXXX"></label>'
            . '</div></div>'
            . '<div class="card"><h2>Personality</h2><div class="stack">'
            . '<label>Assistant name<input name="ai_persona" maxlength="40" value="' . h(setting('ai_persona')) . '"></label>'
            . '<label>Greeting<textarea name="ai_greeting" rows="3" maxlength="500">' . h(setting('ai_greeting')) . '</textarea></label>'
            . '<label>Quick buttons (one per line, max 6)<textarea name="ai_chips" rows="5">' . h(setting('ai_chips')) . '</textarea></label>'
            . '</div></div>'
            . '<div class="card span2"><h2>Team rules for the assistant</h2><p class="tiny muted">Plain sentences, one per line — e.g. pricing policy, travel terms, what never to promise. The assistant always follows these.</p>'
            . '<textarea name="ai_rules" rows="6" maxlength="3000">' . h(setting('ai_rules')) . '</textarea>'
            . '<div class="btn-row end"><button class="btn btn-gold" type="submit">Save</button></div></div></div></form>'
            . '<div class="btn-row"><form method="post" action="./">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_test_api"><button class="btn btn-ghost">Test API</button></form>'
            . '<a class="btn btn-ghost" href="' . h(url(['p' => 'ai', 'tab' => 'test'])) . '">Open test chat →</a></div>'
            . '<p class="tiny muted">Visitor location comes from an offline IP database on this server (IP Geolocation by DB-IP) — visitor IPs are never sent to other companies. Location is approximate (city level).</p>';
        layout('AI assistant', $body, 'ai', $user);
        return;
    }

    if ($tab === 'knowledge') {
        $site = setting('ai_site_knowledge');
        $list = '';
        foreach (rows('SELECT * FROM kb_entries ORDER BY CASE kind WHEN \'correction\' THEN 0 WHEN \'rule\' THEN 1 WHEN \'faq\' THEN 2 ELSE 3 END, id DESC') as $k) {
            $list .= '<li class="kb' . ((int)$k['enabled'] ? '' : ' off') . '"><div class="kb-head"><span class="pill kb-' . h($k['kind']) . '">' . h(KB_KINDS[$k['kind']] ?? $k['kind']) . '</span> <b>' . h($k['title']) . '</b>' . ((int)$k['enabled'] ? '' : ' <span class="pill pill-mute">off</span>') . '</div>'
                . '<div class="tiny pre">' . h(mb_substr((string)$k['content'], 0, 400)) . '</div>'
                . '<details><summary class="tiny">Edit</summary><form method="post" action="./" class="stack">' . csrf_field() . $back . '<input type="hidden" name="do" value="kb_update"><input type="hidden" name="id" value="' . (int)$k['id'] . '">'
                . '<div class="row2"><label>Type<select name="kind">' . select_opts(KB_KINDS, (string)$k['kind']) . '</select></label><label>Title<input name="title" maxlength="160" value="' . h($k['title']) . '"></label></div>'
                . '<label>Content<textarea name="content" rows="4" maxlength="4000">' . h($k['content']) . '</textarea></label><button class="btn btn-sm">Save</button></form></details>'
                . '<div class="btn-row"><form method="post" action="./">' . csrf_field() . $back . '<input type="hidden" name="do" value="kb_toggle"><input type="hidden" name="id" value="' . (int)$k['id'] . '"><button class="btn btn-ghost btn-sm">' . ((int)$k['enabled'] ? 'Turn off' : 'Turn on') . '</button></form>'
                . '<form method="post" action="./" data-confirm="Delete this knowledge entry?">' . csrf_field() . $back . '<input type="hidden" name="do" value="kb_delete"><input type="hidden" name="id" value="' . (int)$k['id'] . '"><button class="btn btn-ghost btn-sm">Delete</button></form></div></li>';
        }
        $body = $head
            . '<div class="grid2"><div class="card"><h2>Website knowledge (automatic)</h2>'
            . '<p>' . ($site !== '' ? number_format(mb_strlen($site)) . ' characters from the website pages · refreshed ' . h(fmt_dt(setting('ai_site_knowledge_at'))) : '<span class="muted">Not loaded yet.</span>') . '</p>'
            . '<p class="tiny muted">After you change the website text, refresh this so the assistant learns the new content.</p>'
            . '<form method="post" action="./">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_refresh_site"><button class="btn btn-ghost">↻ Refresh from website</button></form>'
            . ($site !== '' ? '<details><summary class="tiny">Preview</summary><div class="tiny pre kb-preview">' . h(mb_substr($site, 0, 6000)) . '</div></details>' : '') . '</div>'
            . '<div class="card"><h2>Teach the assistant</h2><p class="tiny muted"><b>FAQ</b>: question and answer. <b>Fact</b>: anything true about Qazi, shows, travel or rider. <b>Rule</b>: how to behave. <b>Correction</b>: a fix for a wrong answer (also created from Live chats → “Teach a better answer”).</p>'
            . '<form method="post" action="./" class="stack">' . csrf_field() . $back . '<input type="hidden" name="do" value="kb_add">'
            . '<div class="row2"><label>Type<select name="kind">' . select_opts(KB_KINDS, 'faq') . '</select></label><label>Title<input name="title" maxlength="160" required placeholder="e.g. Does Qazi perform outside India?"></label></div>'
            . '<label>Content<textarea name="content" rows="4" maxlength="4000" required placeholder="Yes — Qazi performs internationally (Dubai, London, …). Travel and visas are arranged with the client."></textarea></label>'
            . '<button class="btn btn-gold" type="submit">Add knowledge</button></form></div></div>'
            . '<div class="card"><h2>Team knowledge (' . (int)scalar('SELECT COUNT(*) FROM kb_entries') . ')</h2><ul class="kb-list">' . ($list ?: '<li class="muted">Nothing yet — add FAQs, facts and rules above.</li>') . '</ul>'
            . '<p class="tiny muted">Changes apply to new chats; a chat already in progress keeps the version it started with.</p></div>';
        layout('AI knowledge', $body, 'ai', $user);
        return;
    }

    $tok = (string)($_SESSION['ai_test_token'] ?? '');
    $sess = $tok !== '' ? chat_session_by_token($tok) : null;
    $msgs = $sess ? rows('SELECT * FROM chat_messages WHERE session_id = :s ORDER BY id', [':s' => $sess['id']]) : [];
    $log = '<div class="chat-log">' . chat_bubble(['role' => 'assistant', 'body' => setting('ai_greeting'), 'created_at' => '', 'actor' => '', 'meta' => '']);
    foreach ($msgs as $m) $log .= chat_bubble($m);
    $log .= '</div>';
    $body = $head
        . (!ai_configured() ? '<div class="alert alert-warn">Add the API key and tick “Show the assistant on the website” under Settings to test.</div>' : '')
        . '<div class="card"><div class="card-head"><h2>Test chat</h2><form method="post" action="./">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_test_reset"><button class="btn btn-ghost btn-sm">Reset</button></form></div>'
        . '<p class="tiny muted">Talk to the assistant like a visitor. Leads are not saved in test mode. The 🔧 lines show what the AI decided behind the scenes.</p>'
        . $log
        . '<form method="post" action="./" class="row-form chat-reply">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_test_send"><textarea name="text" rows="2" required placeholder="Type as a visitor…"></textarea><button class="btn btn-gold">Send</button></form>'
        . ($sess && $sess['verdict'] ? '<p class="tiny">Assistant verdict: <b>' . h($sess['verdict']) . '</b> — ' . h($sess['verdict_reason']) . '</p>' : '')
        . '</div>';
    layout('AI test chat', $body, 'ai', $user);
}

// ================================================================= Chat rendering
function chat_bubble(array $m, bool $canTeach = false, string $back = ''): string
{
    $role = (string)$m['role'];
    $time = $m['created_at'] ? substr((string)$m['created_at'], 11, 8) : '';
    $idAttr = isset($m['id']) ? ' data-mid="' . (int)$m['id'] . '"' : '';
    if ($role === 'internal' || $role === 'trace') {
        $detail = '';
        $meta = json_decode((string)($m['meta'] ?? ''), true);
        if (is_array($meta) && isset($meta['tool'])) {
            $detail = '<details><summary>details</summary><pre class="trace-json">' . h(json_encode(['input' => $meta['input'] ?? null, 'result' => $meta['result'] ?? null, 'ms' => $meta['ms'] ?? null], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre></details>';
        }
        return '<div class="cb cb-trace"' . $idAttr . '>' . h($m['body']) . ' <span class="tiny muted">' . h($time) . '</span>' . $detail . '</div>';
    }
    if ($role === 'note') {
        return '<div class="cb cb-note"' . $idAttr . '>' . h($m['body']) . '</div>';
    }
    $who = $role === 'user' ? 'Visitor' : ($role === 'human' ? 'Team · ' . $m['actor'] : (setting('ai_persona') ?: 'Assistant') . ($m['actor'] === 'fallback' ? ' (offline reply)' : ($m['actor'] === 'auto' ? ' (auto reply, no AI)' : ' · AI')));
    $extra = '';
    if ($role === 'assistant') {
        $meta = json_decode((string)($m['meta'] ?? ''), true);
        if (is_array($meta) && isset($meta['ms'])) {
            $extra = ' · ' . fmt_ms((int)$meta['ms']) . ' · ' . number_format((int)($meta['in'] ?? 0)) . ' in (' . number_format((int)($meta['cached'] ?? 0)) . ' cached) / ' . number_format((int)($meta['out'] ?? 0)) . ' out tokens';
        }
    }
    if ($role === 'user' && !empty($m['page'])) $extra = ' · on ' . $m['page'];
    $teach = '';
    if ($canTeach && $role === 'assistant' && isset($m['id'])) {
        $teach = '<details class="teach"><summary>✎ Teach a better answer</summary><form method="post" action="./" class="stack">' . csrf_field() . $back
            . '<input type="hidden" name="do" value="chat_correct"><input type="hidden" name="msg_id" value="' . (int)$m['id'] . '">'
            . '<textarea name="correction" rows="3" required placeholder="What should the assistant have said or done here?"></textarea><button class="btn btn-sm">Save correction</button></form></details>';
    }
    return '<div class="cb cb-' . h($role) . '"' . $idAttr . '><div class="cb-meta">' . h($who) . ($time ? ' · ' . h($time) : '') . '<span class="cb-x">' . h($extra) . '</span></div><div class="cb-bub">' . nl2br(h($m['body'])) . '</div>' . $teach . '</div>';
}

function visitor_card(array $s): string
{
    $g = sess_json($s, 'geo');
    $d = sess_json($s, 'device');
    $c = sess_json($s, 'client');
    $pages = sess_json($s, 'pages');
    $map = !empty($g['lat']) ? '<a href="https://www.google.com/maps?q=' . rawurlencode($g['lat'] . ',' . $g['lon']) . '" target="_blank" rel="noopener">map ↗</a>' : '';
    $utm = '';
    foreach ((array)($c['utm'] ?? []) as $k => $v) $utm .= '<span class="pill pill-mute">' . h($k) . ': ' . h($v) . '</span> ';
    $rows = [
        'Status' => is_online($s) ? '<span class="online">● Online now</span>' : 'Last seen ' . h(ago((string)($s['last_seen'] ?: $s['last_at']))),
        'Location' => h(geo_label($g)) . ' ' . $map . '<div class="tiny muted">approx. from IP · DB-IP</div>',
        'Network' => h(($g['isp'] ?? '') ?: '—') . (!empty($g['asn']) ? ' <span class="tiny muted">' . h($g['asn']) . '</span>' : '') . ((int)$s['is_datacenter'] ? ' <span class="pill pr-hot" title="Hosting/VPN network — often bots or hidden location">datacenter / VPN</span>' : ''),
        'IP' => '<span class="mono">' . h($s['ip']) . '</span>',
        'Device' => h(device_label($d)),
        'Screen' => h(($c['screen'] ?? '') ?: '—') . (!empty($c['vp']) ? ' <span class="tiny muted">window ' . h($c['vp']) . '</span>' : ''),
        'Language' => h(($c['lang'] ?? '') ?: '—') . (!empty($c['tz']) ? ' · ' . h($c['tz']) : ''),
        'Came from' => h(referrer_label((string)($c['ref'] ?? ''))) . ($utm ? '<div>' . $utm . '</div>' : ''),
        'Landing page' => h(($c['landing'] ?? '') ?: ($s['page'] ?: '/')),
        'Visits' => (int)$s['visits'] . ($c['first_seen'] ?? '' ? ' · first seen ' . h(fmt_d(substr((string)$c['first_seen'], 0, 10))) : ''),
    ];
    $dl = '';
    foreach ($rows as $k => $v) $dl .= '<dt>' . h($k) . '</dt><dd>' . $v . '</dd>';
    $trail = '';
    foreach (array_reverse(array_slice($pages, -15)) as $p) {
        $t = strtotime((string)($p['t'] ?? ''));
        $trail .= '<li><span class="mono tiny">' . ($t ? date('d M H:i', $t) : '') . '</span> ' . h($p['p'] ?? '') . '</li>';
    }
    $others = '';
    if ((string)$s['visitor_id'] !== '') {
        foreach (rows('SELECT id, created_at, lead_id, verdict FROM chat_sessions WHERE visitor_id = :v AND id <> :id AND is_test = 0 ORDER BY id DESC LIMIT 8', [':v' => $s['visitor_id'], ':id' => $s['id']]) as $o) {
            $others .= '<li><a href="' . h(url(['p' => 'chats', 'id' => $o['id']])) . '">Chat #' . (int)$o['id'] . '</a> · ' . h(fmt_d((string)$o['created_at'])) . ((int)$o['lead_id'] ? ' · lead #' . (int)$o['lead_id'] : '') . ($o['verdict'] ? ' · ' . h($o['verdict']) : '') . '</li>';
        }
    }
    $events = '';
    foreach (rows('SELECT created_at, type, data FROM chat_events WHERE session_id = :s ORDER BY id DESC LIMIT 12', [':s' => $s['id']]) as $e) {
        $dd = json_decode((string)$e['data'], true) ?: [];
        $events .= '<li><span class="mono tiny">' . h(substr((string)$e['created_at'], 11, 8)) . '</span> ' . h(str_replace('_', ' ', $e['type'])) . (!empty($dd['v']) ? ' “' . h($dd['v']) . '”' : '') . (!empty($dd['page']) ? ' <span class="muted tiny">' . h($dd['page']) . '</span>' : '') . '</li>';
    }
    return '<div class="card"><h2>Visitor</h2><dl class="info info-tight">' . $dl . '</dl></div>'
        . '<div class="card"><h2>Pages viewed</h2><ul class="plain trail">' . ($trail ?: '<li class="muted">—</li>') . '</ul></div>'
        . ($events ? '<div class="card"><h2>Chat events</h2><ul class="plain trail">' . $events . '</ul></div>' : '')
        . ($others ? '<div class="card"><h2>Earlier chats by this visitor</h2><ul class="plain">' . $others . '</ul></div>' : '')
        . '<div class="card"><h2>Raw device string</h2><div class="tiny mono wrap">' . h($s['user_agent']) . '</div></div>';
}

// ================================================================= Live chats
function page_chats(array $user): void
{
    $id = (int)q('id');
    if ($id > 0) {
        $s = rows('SELECT * FROM chat_sessions WHERE id = :id AND is_test = 0', [':id' => $id])[0] ?? null;
        if (!$s) {
            flash('error', 'Chat not found.');
            redirect('./?p=chats');
        }
        // live JSON feed for the open chat (also marks the team as present)
        if (q('json') === '1') {
            db()->prepare('UPDATE chat_sessions SET admin_seen = :t, admin_unread = 0 WHERE id = :id')->execute([':t' => now(), ':id' => $id]);
            $after = max(0, (int)q('after'));
            $html = '';
            $last = $after;
            foreach (rows('SELECT * FROM chat_messages WHERE session_id = :s AND id > :a ORDER BY id', [':s' => $id, ':a' => $after]) as $m) {
                $html .= chat_bubble($m, is_admin($user), '<input type="hidden" name="back" value="' . h(url(['p' => 'chats', 'id' => $id])) . '">');
                $last = (int)$m['id'];
            }
            $wait = ($s['mode'] === 'human' && (string)$s['pending_since'] !== '') ? max(0, setting_int('chat_takeback_secs') - (time() - (int)strtotime((string)$s['pending_since']))) : -1;
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['html' => $html, 'last' => $last, 'mode' => $s['mode'], 'online' => is_online($s), 'wait' => $wait, 'takeback' => setting_int('chat_takeback_secs')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if (q('export') === '1') {
            $g = sess_json($s, 'geo');
            $d = sess_json($s, 'device');
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename=QaziClub_chat_' . $id . '_' . date('Ymd') . '.txt');
            audit((string)$user['username'], 'chat_export', 'chat #' . $id);
            echo "QAZI CLUB — website chat #$id\nStarted: {$s['created_at']}\nVisitor: " . ($s['visitor_name'] ?: 'unknown') . "\nLocation: " . geo_label($g) . "\nNetwork: " . ($g['isp'] ?? '') . "\nDevice: " . device_label($d) . "\nIP: {$s['ip']}\nLead: " . ((int)$s['lead_id'] ? '#' . $s['lead_id'] : 'none') . "\n"
                . ($s['summary'] ? "\nSummary:\n{$s['summary']}\n" : '') . "\n--- Transcript ---\n" . chat_transcript_text($id, true) . "\n";
            exit;
        }
        db()->prepare('UPDATE chat_sessions SET admin_unread = 0, admin_seen = :t WHERE id = :id')->execute([':t' => now(), ':id' => $id]);
        $backUrl = url(['p' => 'chats', 'id' => $id]);
        $back = '<input type="hidden" name="back" value="' . h($backUrl) . '">';
        $msgs = rows('SELECT * FROM chat_messages WHERE session_id = :s ORDER BY id', [':s' => $id]);
        $log = '';
        $lastId = 0;
        foreach ($msgs as $m) {
            $log .= chat_bubble($m, is_admin($user), $back);
            $lastId = (int)$m['id'];
        }
        $lead = (int)$s['lead_id'] > 0 ? (rows('SELECT * FROM inquiries WHERE id = :id', [':id' => $s['lead_id']])[0] ?? null) : null;
        $form = fn(string $do, string $label, string $cls = 'btn-ghost', string $extra = '', string $confirm = '') => '<form method="post" action="./"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field() . $back . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="id" value="' . $id . '">' . $extra . '<button class="btn ' . $cls . ' btn-sm">' . $label . '</button></form>';
        $snip = '<option value="">Quick reply…</option>';
        foreach (rows('SELECT title, body FROM snippets ORDER BY id') as $sn) {
            $snip .= '<option value="' . h($lead ? fill_vars((string)$sn['body'], $lead) : strtr((string)$sn['body'], ['{name}' => $s['visitor_name'] ?: 'there', '{first_name}' => explode(' ', (string)($s['visitor_name'] ?: 'there'))[0]])) . '">' . h($sn['title']) . '</option>';
        }
        $tb = setting_int('chat_takeback_secs');
        $body = '<div class="page-head"><div><a class="muted tiny" href="./?p=chats">← All chats</a><h1>' . h($s['visitor_name'] ?: 'Visitor') . ' <span class="muted">· chat #' . $id . '</span></h1>'
            . '<p class="muted">' . h(geo_label(sess_json($s, 'geo'))) . ' · ' . h(device_label(sess_json($s, 'device'))) . ' · started ' . h(fmt_dt((string)$s['created_at'])) . '</p>'
            . '<p id="chat-state">' . ($s['mode'] === 'human' ? '<span class="pill st-follow_up">Team is handling · AI paused</span>' : '<span class="pill st-contacted">AI assistant replying</span>')
            . ((int)$s['needs_human'] ? ' <span class="pill pr-hot">Needs a team member</span>' : '')
            . ($s['verdict'] ? ' <span class="pill st-spam" title="' . h($s['verdict_reason']) . '">' . h($s['verdict']) . '</span>' : '')
            . ($lead ? ' <a class="pill st-new" href="' . h(url(['p' => 'lead', 'id' => $lead['id']])) . '">Lead #' . (int)$lead['id'] . ' · ' . h(LEAD_STATUSES[$lead['status']] ?? $lead['status']) . '</a>' : ' <span class="pill pill-mute">no lead yet</span>')
            . ' <span class="pill pill-mute" data-online>' . (is_online($s) ? '● online' : 'offline') . '</span></p></div>'
            . '<div class="btn-row">' . ($s['mode'] === 'human' ? $form('chat_release', '🤖 Hand back to AI') : $form('chat_takeover', '🙋 Take over'))
            . $form('chat_summary', '✨ AI summary')
            . '<a class="btn btn-ghost btn-sm" href="' . h(url(['p' => 'chats', 'id' => $id, 'export' => '1'])) . '">⬇ Export</a>'
            . ($s['verdict'] ? $form('chat_mark', 'Not junk', 'btn-ghost', '<input type="hidden" name="op" value="not_junk">') : $form('chat_mark', 'Mark junk', 'btn-ghost', '<input type="hidden" name="op" value="junk">'))
            . (is_admin($user) ? $form('chat_block', '🚫 Block', 'btn-danger', '', 'Block this visitor (IP ' . $s['ip'] . ')? Future chats and forms from them go to Spam.') : '')
            . ((int)$s['needs_human'] || (int)$s['admin_unread'] ? $form('chat_mark', '✓ Handled', 'btn-ghost', '<input type="hidden" name="op" value="handled">') : '') . '</div></div>'
            . '<div class="chat-grid"><div>'
            . ($s['summary'] ? '<div class="card summary"><h2>AI summary</h2><div class="pre">' . h($s['summary']) . '</div></div>' : '')
            . '<div class="card"><div class="chat-log" id="live-log" data-live="' . h($backUrl) . '" data-last="' . $lastId . '">' . $log . '</div>'
            . '<div class="wait-bar" id="wait-bar" hidden></div>'
            . '<form method="post" action="./" class="chat-reply-box" id="reply-form">' . csrf_field() . $back . '<input type="hidden" name="do" value="chat_reply"><input type="hidden" name="id" value="' . $id . '">'
            . '<div class="row-form"><select data-fill="#reply-text">' . $snip . '</select><button type="button" class="btn btn-ghost btn-sm" data-suggest="' . $id . '">✨ Suggest reply</button><span class="tiny muted" data-suggest-status></span></div>'
            . '<textarea id="reply-text" name="text" rows="3" required placeholder="Reply as a team member (Ctrl+Enter to send). The AI pauses while you handle the chat' . ($tb ? '; if you don’t answer a new visitor message within ' . $tb . 's, the AI replies' : '') . '."></textarea>'
            . '<div class="btn-row end"><button class="btn btn-gold">Send reply</button></div></form></div></div>'
            . '<aside>' . ($lead ? '<div class="card"><h2>Lead</h2><p><a href="' . h(url(['p' => 'lead', 'id' => $lead['id']])) . '"><b>#' . (int)$lead['id'] . ' ' . h($lead['name']) . '</b></a> ' . status_pill((string)$lead['status']) . '</p><p class="tiny">' . h($lead['phone']) . ' · ' . h($lead['category']) . ' · ' . h(fmt_d((string)$lead['event_date'])) . '</p>'
                . ($lead['phone'] ? '<a class="btn btn-wa btn-sm" href="' . h(wa_link((string)$lead['phone'])) . '" target="_blank" rel="noopener">WhatsApp</a>' : '') . '</div>' : '')
            . visitor_card($s) . '</aside></div>';
        layout('Chat #' . $id, $body, 'chats', $user);
        return;
    }

    $f = in_array(q('f'), ['all', 'online', 'human', 'lead', 'junk'], true) ? q('f') : 'all';
    $w = 'is_test = 0';
    $p = [];
    if ($f === 'online') { $w .= ' AND last_seen >= :seen'; $p[':seen'] = date('Y-m-d H:i:s', time() - 30); }
    if ($f === 'human') $w .= ' AND (needs_human = 1 OR admin_unread > 0 OR pending_since <> \'\')';
    if ($f === 'lead') $w .= ' AND lead_id > 0';
    if ($f === 'junk') $w .= " AND verdict <> ''";
    $list = rows("SELECT s.*, (SELECT COUNT(*) FROM chat_messages m WHERE m.session_id = s.id AND m.role = 'user') n,
        (SELECT body FROM chat_messages m WHERE m.session_id = s.id AND m.role IN ('user','assistant','human') ORDER BY id DESC LIMIT 1) lastmsg
        FROM chat_sessions s WHERE $w ORDER BY (needs_human = 1 OR admin_unread > 0 OR pending_since <> '') DESC, last_at DESC LIMIT 150", $p);
    $tabs = '';
    foreach (['all' => 'All', 'online' => '🟢 Online now (' . chats_online_now() . ')', 'human' => 'Needs team', 'lead' => 'Became leads', 'junk' => 'Junk'] as $k => $l) {
        $tabs .= '<a class="tab' . ($k === $f ? ' active' : '') . '" href="' . h(url(['p' => 'chats', 'f' => $k])) . '">' . h($l) . '</a>';
    }
    $tr = '';
    foreach ($list as $s) {
        $link = h(url(['p' => 'chats', 'id' => $s['id']]));
        $g = sess_json($s, 'geo');
        $d = sess_json($s, 'device');
        $tr .= '<tr data-href="' . $link . '"' . ($s['verdict'] ? ' class="dim"' : '') . '><td class="tiny muted">#' . (int)$s['id'] . '<br>' . h(ago((string)$s['last_at'])) . '</td>'
            . '<td>' . (is_online($s) ? '<span class="online" title="online now">●</span> ' : '') . '<a class="lead-name" href="' . $link . '">' . h($s['visitor_name'] ?: 'Visitor') . '</a> '
            . ((int)$s['needs_human'] ? '<span class="pill pr-hot">needs team</span> ' : '') . ((string)$s['pending_since'] !== '' ? '<span class="pill pr-high">waiting for reply</span> ' : '') . ((int)$s['admin_unread'] ? '<span class="pill st-new">' . (int)$s['admin_unread'] . ' new</span> ' : '')
            . ($s['mode'] === 'human' ? '<span class="pill st-follow_up">human</span> ' : '') . ($s['verdict'] ? '<span class="pill st-spam">' . h($s['verdict']) . '</span>' : '')
            . '<div class="tiny muted">' . h(mb_substr(preg_replace('/\s+/', ' ', (string)$s['lastmsg']), 0, 110)) . '</div></td>'
            . '<td class="tiny">' . h(geo_label($g)) . ((int)$s['is_datacenter'] ? ' <span class="pill pr-hot">VPN</span>' : '') . '<br><span class="muted">' . h(device_label($d)) . '</span></td>'
            . '<td class="tiny">' . (int)$s['n'] . ' msgs<br><span class="muted">' . h($s['page'] ?: '/') . '</span></td>'
            . '<td>' . ((int)$s['lead_id'] > 0 ? '<a class="pill st-new" href="' . h(url(['p' => 'lead', 'id' => $s['lead_id']])) . '">Lead #' . (int)$s['lead_id'] . '</a>' : '<span class="muted tiny">—</span>') . '</td></tr>';
    }
    $body = '<div class="page-head"><div><h1>Live chats</h1><p class="muted">Every website conversation with location, device, pages viewed and every AI decision. Open one to reply as a person.</p></div>'
        . '<div class="btn-row"><button type="button" class="btn btn-ghost btn-sm" data-notify>🔔 Desktop alerts</button>' . (is_admin($user) ? '<a class="btn btn-ghost btn-sm" href="./?p=ai">AI settings</a>' : '') . '</div></div>'
        . (!ai_configured() ? '<div class="alert alert-warn">The assistant is not live yet. ' . (is_admin($user) ? 'Add the Claude API key under <a href="./?p=ai">AI assistant</a>.' : 'Ask an admin to switch it on.') . '</div>' : '')
        . '<div class="tabs">' . $tabs . '</div>'
        . '<div class="table-wrap" data-list-refresh="15" data-inbox="' . ai_inbox_count() . '"><table class="leads"><thead><tr><th>#</th><th>Visitor</th><th>Location &amp; device</th><th>Chat</th><th>Lead</th></tr></thead><tbody>' . ($tr ?: '<tr><td colspan="5" class="empty">No chats yet.</td></tr>') . '</tbody></table></div>';
    layout('Live chats', $body, 'chats', $user);
}
