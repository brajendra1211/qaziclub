<?php
/**
 * QAZI CLUB CRM — AI assistant admin: settings, knowledge base ("training"), test playground,
 * usage & cost, and the live chat inbox with human takeover. Included by panel.php.
 */

require_once __DIR__ . '/../lib/ai.php';

const KB_KINDS = ['faq' => 'FAQ', 'fact' => 'Fact', 'rule' => 'Rule', 'correction' => 'Correction'];
const AI_ADMIN_ACTIONS = ['ai_settings_save', 'ai_test_api', 'ai_refresh_site', 'kb_add', 'kb_update', 'kb_toggle', 'kb_delete', 'ai_test_send', 'ai_test_reset', 'chat_correct'];

function ai_inbox_count(): int
{
    return (int)scalar("SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND (needs_human = 1 OR admin_unread > 0) AND last_at >= :t", [':t' => date('Y-m-d H:i:s', time() - 3 * 86400)]);
}

function ai_dash_kpi(): string
{
    $t0 = today() . ' 00:00:00';
    $chats = (int)scalar('SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND created_at >= :t', [':t' => $t0]);
    $leads = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE source = 'AI Chat Assistant' AND status <> 'spam' AND created_at >= :t", [':t' => date('Y-m-d H:i:s', time() - 30 * 86400)]);
    return '<a class="kpi" href="' . h(url(['p' => 'chats'])) . '"><span>AI chats today</span><b>' . $chats . '</b><small>' . $leads . ' real leads by AI (30 days)</small></a>';
}

function ai_usage_summary(string $since): array
{
    $r = rows('SELECT model, COUNT(*) calls, SUM(input_tokens) i, SUM(output_tokens) o, SUM(cache_read) cr, SUM(cache_write) cw, SUM(ok = 0) errs FROM ai_usage WHERE created_at >= :t GROUP BY model', [':t' => $since]);
    $tot = ['calls' => 0, 'cost' => 0.0, 'errs' => 0, 'cr' => 0, 'in' => 0];
    foreach ($r as $x) {
        $tot['calls'] += (int)$x['calls'];
        $tot['errs'] += (int)$x['errs'];
        $tot['cr'] += (int)$x['cr'];
        $tot['in'] += (int)$x['i'] + (int)$x['cr'] + (int)$x['cw'];
        $tot['cost'] += ai_cost_usd((string)$x['model'], (int)$x['i'], (int)$x['o'], (int)$x['cr'], (int)$x['cw']);
    }
    return $tot;
}

// ================================================================= POST
function ai_admin_post(string $do, array $user, string $actor): void
{
    $pdo = db();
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
            save_setting('ai_model', isset(AI_MODELS[pv('ai_model')]) ? pv('ai_model') : 'claude-sonnet-5-5');
            save_setting('ai_effort', in_array(pv('ai_effort'), ['low', 'medium', 'high'], true) ? pv('ai_effort') : 'low');
            save_setting('ai_persona', mb_substr(pv('ai_persona'), 0, 40) ?: 'Zoya');
            save_setting('ai_greeting', mb_substr(trim((string)($_POST['ai_greeting'] ?? '')), 0, 500));
            save_setting('ai_chips', implode("\n", $chips));
            save_setting('ai_rules', mb_substr(trim(str_replace("\r", '', (string)($_POST['ai_rules'] ?? ''))), 0, 3000));
            $wa = wa_phone(pv('ai_contact_whatsapp'));
            save_setting('ai_contact_whatsapp', wa_phone_ok($wa) ? $wa : '');
            save_setting('ai_daily_cap', (string)min(5000, max(10, (int)pv('ai_daily_cap', '400'))));
            save_setting('ai_session_cap', (string)min(200, max(5, (int)pv('ai_session_cap', '30'))));
            audit($actor, 'ai_settings_save');
            flash('ok', 'AI assistant settings saved. Changes apply to new chats.' . ($key !== '' ? ' Click “Test API” to verify the key.' : ''));
            redirect(back_url());
        }

        case 'ai_test_api': {
            if (setting('ai_api_key') === '') { flash('error', 'Add the Claude API key first.'); redirect(back_url()); }
            $model = ai_model();
            try {
                $r = ai_client()->beta->messages->create(
                    model: $model,
                    maxTokens: 300,
                    messages: [['role' => 'user', 'content' => 'Reply with exactly: Connected']],
                    outputConfig: ['effort' => 'low'],
                    betas: ['server-side-fallback-2026-07-01'],
                    fallbacks: 'default',
                );
                ai_log_usage(0, $model, $r, (string)$r->stopReason, '');
                $txt = '';
                foreach ($r->content as $b) if ($b->type === 'text') $txt .= $b->text;
                flash('ok', 'Claude API connected ✓ (' . $model . ') — reply: “' . mb_substr(trim($txt), 0, 60) . '”');
            } catch (\Throwable $e) {
                ai_log_usage(0, $model, null, 'error', $e->getMessage());
                flash('error', 'API test failed: ' . mb_substr($e->getMessage(), 0, 300));
            }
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
            chat_add_message((int)$sess['id'], 'assistant', $res['reply'], $res['ok'] ? 'ai' : 'fallback');
            ai_run_after();
            redirect(back_url());
        }

        case 'ai_test_reset': {
            $tok = (string)($_SESSION['ai_test_token'] ?? '');
            if ($tok !== '' && ($s = chat_session_by_token($tok))) {
                $pdo->prepare('DELETE FROM chat_messages WHERE session_id = :id')->execute([':id' => $s['id']]);
                $pdo->prepare('DELETE FROM chat_sessions WHERE id = :id AND is_test = 1')->execute([':id' => $s['id']]);
            }
            unset($_SESSION['ai_test_token']);
            flash('ok', 'Test chat cleared. The next test uses the latest settings and knowledge.');
            redirect(back_url());
        }

        // ---- live chat (staff and admins)
        case 'chat_reply':
        case 'chat_takeover':
        case 'chat_release':
        case 'chat_mark': {
            $sid = (int)pv('id');
            $s = rows('SELECT * FROM chat_sessions WHERE id = :id', [':id' => $sid])[0] ?? null;
            if (!$s) { flash('error', 'Chat not found.'); redirect('./?p=chats'); }
            $name = $user['display_name'] !== '' ? explode(' ', (string)$user['display_name'])[0] : 'Team';
            if ($do === 'chat_reply') {
                $text = mb_substr(trim(str_replace("\r", '', (string)($_POST['text'] ?? ''))), 0, 2000);
                if ($text === '') redirect(back_url());
                if ($s['mode'] !== 'human') {
                    chat_add_message($sid, 'note', $name . ' from the Qazi Club team joined the chat.', $actor);
                }
                chat_add_message($sid, 'human', $text, $actor);
                chat_history_append($s, [['role' => 'assistant', 'content' => [['type' => 'text', 'text' => "(Team member {$name} replied personally): " . $text]]]]);
                chat_session_set($s, ['mode' => 'human', 'needs_human' => 0, 'admin_unread' => 0]);
                if ((int)$s['lead_id'] > 0) log_activity((int)$s['lead_id'], $actor, 'contact', 'Replied in website chat: ' . mb_substr($text, 0, 300));
                mark_first_response((int)$s['lead_id']);
                flash('ok', 'Reply sent. The visitor sees it within a few seconds while the chat is open.');
            } elseif ($do === 'chat_takeover') {
                chat_add_message($sid, 'note', $name . ' from the Qazi Club team joined the chat.', $actor);
                chat_session_set($s, ['mode' => 'human', 'needs_human' => 0]);
                flash('ok', 'You took over this chat. The assistant will stay quiet until you hand it back.');
            } elseif ($do === 'chat_release') {
                chat_add_message($sid, 'note', 'You are chatting with ' . (setting('ai_persona') ?: 'our assistant') . ' (virtual assistant) again.', $actor);
                chat_session_set($s, ['mode' => 'bot']);
                flash('ok', 'Handed back to the AI assistant.');
            } else {
                $op = pv('op');
                if ($op === 'junk') {
                    chat_session_set($s, ['verdict' => 'junk', 'verdict_reason' => 'Marked by ' . $actor, 'needs_human' => 0, 'admin_unread' => 0]);
                    if ((int)$s['lead_id'] > 0) {
                        db()->prepare("UPDATE inquiries SET status = 'spam', updated_at = :t WHERE id = :id")->execute([':t' => now(), ':id' => $s['lead_id']]);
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

// ================================================================= Pages
function page_ai(array $user): void
{
    $tab = in_array(q('tab'), ['settings', 'knowledge', 'test'], true) ? q('tab') : 'settings';
    $back = '<input type="hidden" name="back" value="' . h(url(['p' => 'ai', 'tab' => $tab])) . '">';
    $tabs = '';
    foreach (['settings' => 'Settings & usage', 'knowledge' => 'Knowledge & training', 'test' => 'Test chat'] as $k => $l) {
        $tabs .= '<a class="tab' . ($k === $tab ? ' active' : '') . '" href="' . h(url(['p' => 'ai', 'tab' => $k])) . '">' . h($l) . '</a>';
    }
    $state = ai_configured() ? '<span class="pill st-booked">Live on website</span>' : (setting('ai_api_key') === '' ? '<span class="pill st-lost">No API key</span>' : '<span class="pill pill-mute">Off</span>');
    $head = '<div class="page-head"><div><h1>AI website assistant</h1><p class="muted">' . h(setting('ai_persona')) . ' answers visitors 24×7 from your website and team knowledge, collects leads, and screens out junk.</p></div>' . $state . '</div>'
        . '<div class="tabs">' . $tabs . '</div>';

    if ($tab === 'settings') {
        $key = setting('ai_api_key');
        $u1 = ai_usage_summary(today() . ' 00:00:00');
        $u7 = ai_usage_summary(date('Y-m-d H:i:s', time() - 7 * 86400));
        $u30 = ai_usage_summary(date('Y-m-d H:i:s', time() - 30 * 86400));
        $chats30 = (int)scalar('SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND created_at >= :t', [':t' => date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $leads30 = (int)scalar("SELECT COUNT(*) FROM inquiries WHERE source = 'AI Chat Assistant' AND created_at >= :t AND status <> 'spam'", [':t' => date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $junk30 = (int)scalar("SELECT COUNT(*) FROM chat_sessions WHERE is_test = 0 AND verdict <> '' AND created_at >= :t", [':t' => date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $usd = fn($v) => '$' . number_format($v, $v < 1 ? 3 : 2);
        $chk = fn($k) => setting($k) === '1' ? ' checked' : '';
        $body = $head
            . '<div class="kpis">'
            . '<div class="kpi"><span>Chats (30 days)</span><b>' . $chats30 . '</b><small>' . $leads30 . ' real leads · ' . $junk30 . ' junk screened</small></div>'
            . '<div class="kpi"><span>AI calls today</span><b>' . $u1['calls'] . '</b><small>cap ' . setting_int('ai_daily_cap') . '/day · ' . $u1['errs'] . ' errors</small></div>'
            . '<div class="kpi"><span>Est. cost today</span><b>' . $usd($u1['cost']) . '</b><small>' . $usd($u7['cost']) . ' last 7 days</small></div>'
            . '<div class="kpi"><span>Est. cost 30 days</span><b>' . $usd($u30['cost']) . '</b><small>' . ($u30['in'] ? round($u30['cr'] * 100 / $u30['in']) : 0) . '% of input served from cache</small></div></div>'
            . '<form method="post" action="./" class="stack" autocomplete="off">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_settings_save">'
            . '<div class="grid2"><div class="card"><h2>Connection</h2><div class="stack">'
            . '<label class="inline chk"><input type="checkbox" name="ai_enabled" value="1"' . $chk('ai_enabled') . '> <b>Show the assistant on the website</b></label>'
            . '<label>Claude API key ' . ($key !== '' ? '<span class="pill st-booked">saved ••••' . h(substr($key, -4)) . '</span>' : '') . '<input type="password" name="ai_api_key" autocomplete="new-password" placeholder="' . ($key !== '' ? 'Saved — leave empty to keep' : 'sk-ant-…') . '"></label>'
            . ($key !== '' ? '<label class="inline chk"><input type="checkbox" name="ai_key_clear" value="1"> Remove saved key</label>' : '')
            . '<div class="row2"><label>Model<select name="ai_model">' . select_opts(AI_MODELS, ai_model()) . '</select></label>'
            . '<label>Thinking effort<select name="ai_effort">' . select_opts(['low' => 'Low — fast replies (recommended for chat)', 'medium' => 'Medium', 'high' => 'High — slower, deeper'], setting('ai_effort')) . '</select></label></div>'
            . '<div class="row2"><label>Max AI replies per day (cost cap)<input type="number" name="ai_daily_cap" min="10" max="5000" value="' . setting_int('ai_daily_cap') . '"></label>'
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
            . '<p class="tiny muted">Costs are estimates from token counts at list prices. The website knowledge and team rules are cached, so most of each request is billed at the cache rate.</p>';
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
        $sysChars = mb_strlen(ai_system_for_new_session());
        $body = $head
            . '<div class="grid2"><div class="card"><h2>Website knowledge (automatic)</h2>'
            . '<p>' . ($site !== '' ? number_format(mb_strlen($site)) . ' characters from the website pages · refreshed ' . h(fmt_dt(setting('ai_site_knowledge_at'))) : '<span class="muted">Not loaded yet.</span>') . '</p>'
            . '<p class="tiny muted">After you change the website text, refresh this so the assistant learns the new content.</p>'
            . '<form method="post" action="./">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_refresh_site"><button class="btn btn-ghost">↻ Refresh from website</button></form>'
            . ($site !== '' ? '<details><summary class="tiny">Preview</summary><div class="tiny pre kb-preview">' . h(mb_substr($site, 0, 6000)) . '</div></details>' : '')
            . '<p class="tiny muted">Full instructions ≈ ' . number_format((int)($sysChars / 4)) . ' tokens per chat (cached after the first message).</p></div>'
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

    // test playground
    $tok = (string)($_SESSION['ai_test_token'] ?? '');
    $sess = $tok !== '' ? chat_session_by_token($tok) : null;
    $msgs = $sess ? rows('SELECT * FROM chat_messages WHERE session_id = :s ORDER BY id', [':s' => $sess['id']]) : [];
    $log = '<div class="chat-log">' . chat_bubble(['role' => 'assistant', 'body' => setting('ai_greeting'), 'created_at' => '', 'actor' => '']);
    foreach ($msgs as $m) $log .= chat_bubble($m);
    $log .= '</div>';
    $body = $head
        . (!ai_configured() ? '<div class="alert alert-warn">Add the API key and tick “Show the assistant on the website” under Settings to test. (Test chats work even before you go live once the key is saved and enabled.)</div>' : '')
        . '<div class="card"><div class="card-head"><h2>Test chat</h2><form method="post" action="./">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_test_reset"><button class="btn btn-ghost btn-sm">Reset</button></form></div>'
        . '<p class="tiny muted">Talk to the assistant like a visitor. Leads are not saved in test mode. Try a booking, a fan message, a spammy pitch and a trick question.</p>'
        . $log
        . '<form method="post" action="./" class="row-form chat-reply">' . csrf_field() . $back . '<input type="hidden" name="do" value="ai_test_send"><textarea name="text" rows="2" required placeholder="Type as a visitor…"></textarea><button class="btn btn-gold">Send</button></form>'
        . ($sess && $sess['verdict'] ? '<p class="tiny">Assistant verdict: <b>' . h($sess['verdict']) . '</b> — ' . h($sess['verdict_reason']) . '</p>' : '')
        . '</div>';
    layout('AI test chat', $body, 'ai', $user);
}

function chat_bubble(array $m, bool $canTeach = false, string $back = ''): string
{
    $role = (string)$m['role'];
    if ($role === 'internal') {
        return '<div class="cb cb-internal">🔒 ' . h($m['body']) . ' <span class="tiny muted">' . h(substr((string)$m['created_at'], 11, 5)) . '</span></div>';
    }
    if ($role === 'note') {
        return '<div class="cb cb-note">' . h($m['body']) . '</div>';
    }
    $who = $role === 'user' ? 'Visitor' : ($role === 'human' ? 'Team · ' . $m['actor'] : (setting('ai_persona') ?: 'Assistant') . ($m['actor'] === 'fallback' ? ' (offline reply)' : ($m['actor'] === 'auto' ? ' (auto reply)' : '')));
    $teach = '';
    if ($canTeach && $role === 'assistant' && isset($m['id'])) {
        $teach = '<details class="teach"><summary>✎ Teach a better answer</summary><form method="post" action="./" class="stack">' . csrf_field() . $back
            . '<input type="hidden" name="do" value="chat_correct"><input type="hidden" name="msg_id" value="' . (int)$m['id'] . '">'
            . '<textarea name="correction" rows="3" required placeholder="What should the assistant have said or done here?"></textarea><button class="btn btn-sm">Save correction</button></form></details>';
    }
    return '<div class="cb cb-' . h($role) . '"><div class="cb-meta">' . h($who) . ($m['created_at'] ? ' · ' . h(substr((string)$m['created_at'], 11, 5)) : '') . '</div><div class="cb-bub">' . nl2br(h($m['body'])) . '</div>' . $teach . '</div>';
}

function page_chats(array $user): void
{
    $id = (int)q('id');
    if ($id > 0) {
        $s = rows('SELECT * FROM chat_sessions WHERE id = :id AND is_test = 0', [':id' => $id])[0] ?? null;
        if (!$s) {
            flash('error', 'Chat not found.');
            redirect('./?p=chats');
        }
        db()->prepare('UPDATE chat_sessions SET admin_unread = 0 WHERE id = :id')->execute([':id' => $id]);
        $back = '<input type="hidden" name="back" value="' . h(url(['p' => 'chats', 'id' => $id])) . '">';
        $msgs = rows('SELECT * FROM chat_messages WHERE session_id = :s ORDER BY id', [':s' => $id]);
        $log = '<div class="chat-log" data-autorefresh="8">';
        foreach ($msgs as $m) $log .= chat_bubble($m, is_admin($user), $back);
        $log .= '</div>';
        $lead = (int)$s['lead_id'] > 0 ? (rows('SELECT id, name, status FROM inquiries WHERE id = :id', [':id' => $s['lead_id']])[0] ?? null) : null;
        $form = fn(string $do, string $label, string $cls = 'btn-ghost', string $extra = '') => '<form method="post" action="./">' . csrf_field() . $back . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="id" value="' . $id . '">' . $extra . '<button class="btn ' . $cls . ' btn-sm">' . $label . '</button></form>';
        $body = '<div class="page-head"><div><a class="muted tiny" href="./?p=chats">← All chats</a><h1>Website chat #' . $id . '</h1>'
            . '<p class="muted">Started ' . h(fmt_dt((string)$s['created_at'])) . ' · last message ' . h(ago((string)$s['last_at'])) . ' · page ' . h($s['page'] ?: '/') . ' · ' . h(preg_match('/mobile|android|iphone/i', (string)$s['user_agent']) ? 'mobile' : 'desktop') . ' · IP ' . h($s['ip']) . '</p>'
            . '<p>' . ($s['mode'] === 'human' ? '<span class="pill st-follow_up">You are handling this chat</span>' : '<span class="pill st-contacted">AI assistant replying</span>')
            . ((int)$s['needs_human'] ? ' <span class="pill pr-hot">Needs a team member</span>' : '')
            . ($s['verdict'] ? ' <span class="pill st-spam" title="' . h($s['verdict_reason']) . '">' . h($s['verdict']) . '</span>' : '')
            . ($lead ? ' <a class="pill st-new" href="' . h(url(['p' => 'lead', 'id' => $lead['id']])) . '">Lead #' . (int)$lead['id'] . ' · ' . h($lead['name']) . ' · ' . h(LEAD_STATUSES[$lead['status']] ?? $lead['status']) . '</a>' : ' <span class="pill pill-mute">no lead yet</span>') . '</p></div>'
            . '<div class="btn-row">' . ($s['mode'] === 'human' ? $form('chat_release', '🤖 Hand back to AI') : $form('chat_takeover', '🙋 Take over'))
            . ($s['verdict'] ? $form('chat_mark', 'Not junk', 'btn-ghost', '<input type="hidden" name="op" value="not_junk">') : $form('chat_mark', 'Mark junk', 'btn-danger', '<input type="hidden" name="op" value="junk">'))
            . ((int)$s['needs_human'] || (int)$s['admin_unread'] ? $form('chat_mark', '✓ Handled', 'btn-ghost', '<input type="hidden" name="op" value="handled">') : '') . '</div></div>'
            . '<div class="card">' . $log
            . '<form method="post" action="./" class="row-form chat-reply">' . csrf_field() . $back . '<input type="hidden" name="do" value="chat_reply"><input type="hidden" name="id" value="' . $id . '">'
            . '<textarea name="text" rows="2" required placeholder="Reply as a team member — the AI pauses while you handle the chat"></textarea><button class="btn btn-gold">Send reply</button></form>'
            . '<p class="tiny muted">The visitor sees your reply within seconds if their chat window is open. For a reply they’ll surely see, also WhatsApp them from the lead page.</p></div>';
        layout('Chat #' . $id, $body, 'chats', $user);
        return;
    }
    $f = in_array(q('f'), ['all', 'human', 'lead', 'junk'], true) ? q('f') : 'all';
    $w = 'is_test = 0';
    if ($f === 'human') $w .= ' AND (needs_human = 1 OR admin_unread > 0)';
    if ($f === 'lead') $w .= ' AND lead_id > 0';
    if ($f === 'junk') $w .= " AND verdict <> ''";
    $list = rows("SELECT s.*, (SELECT COUNT(*) FROM chat_messages m WHERE m.session_id = s.id AND m.role = 'user') n,
        (SELECT body FROM chat_messages m WHERE m.session_id = s.id AND m.role IN ('user','assistant','human') ORDER BY id DESC LIMIT 1) lastmsg
        FROM chat_sessions s WHERE $w ORDER BY (needs_human = 1 OR admin_unread > 0) DESC, last_at DESC LIMIT 150");
    $tabs = '';
    foreach (['all' => 'All', 'human' => 'Needs team', 'lead' => 'Became leads', 'junk' => 'Junk'] as $k => $l) {
        $tabs .= '<a class="tab' . ($k === $f ? ' active' : '') . '" href="' . h(url(['p' => 'chats', 'f' => $k])) . '">' . h($l) . '</a>';
    }
    $tr = '';
    foreach ($list as $s) {
        $link = h(url(['p' => 'chats', 'id' => $s['id']]));
        $tr .= '<tr data-href="' . $link . '"' . ($s['verdict'] ? ' class="dim"' : '') . '><td class="tiny muted">#' . (int)$s['id'] . '<br>' . h(ago((string)$s['last_at'])) . '</td>'
            . '<td><a class="lead-name" href="' . $link . '">' . h($s['visitor_name'] ?: 'Visitor') . '</a> '
            . ((int)$s['needs_human'] ? '<span class="pill pr-hot">needs team</span> ' : '') . ((int)$s['admin_unread'] ? '<span class="pill st-new">' . (int)$s['admin_unread'] . ' new</span> ' : '')
            . ($s['mode'] === 'human' ? '<span class="pill st-follow_up">human</span> ' : '') . ($s['verdict'] ? '<span class="pill st-spam">' . h($s['verdict']) . '</span>' : '')
            . '<div class="tiny muted">' . h(mb_substr(preg_replace('/\s+/', ' ', (string)$s['lastmsg']), 0, 110)) . '</div></td>'
            . '<td class="tiny">' . (int)$s['n'] . ' msgs<br><span class="muted">' . h($s['page'] ?: '/') . '</span></td>'
            . '<td>' . ((int)$s['lead_id'] > 0 ? '<a class="pill st-new" href="' . h(url(['p' => 'lead', 'id' => $s['lead_id']])) . '">Lead #' . (int)$s['lead_id'] . '</a>' : '<span class="muted tiny">—</span>') . '</td></tr>';
    }
    $body = '<div class="page-head"><div><h1>Live chats</h1><p class="muted">Conversations from the website assistant. Open one to read it, reply as a person, or teach a better answer.</p></div>'
        . (is_admin($user) ? '<a class="btn btn-ghost" href="./?p=ai">AI settings</a>' : '') . '</div>'
        . (!ai_configured() ? '<div class="alert alert-warn">The assistant is not live yet. ' . (is_admin($user) ? 'Add the Claude API key under <a href="./?p=ai">AI assistant</a>.' : 'Ask an admin to switch it on.') . '</div>' : '')
        . '<div class="tabs">' . $tabs . '</div>'
        . '<div class="table-wrap"><table class="leads"><thead><tr><th>#</th><th>Visitor</th><th>Chat</th><th>Lead</th></tr></thead><tbody>' . ($tr ?: '<tr><td colspan="4" class="empty">No chats yet.</td></tr>') . '</tbody></table></div>';
    layout('Live chats', $body, 'chats', $user);
}
