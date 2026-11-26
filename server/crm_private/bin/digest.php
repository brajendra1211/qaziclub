<?php
// Daily 9 AM WhatsApp summary to admin numbers (cron, CLI only).
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/whatsapp.php';

$force = in_array('--force', $argv, true);
if (!wa_configured() || (setting('wa_daily_digest') !== '1' && !$force)) {
    echo date('c') . " digest skipped (WhatsApp not configured or digest off)\n";
    exit(0);
}
$pdo = db();
$q = function (string $sql, array $p = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); return $s; };
$today = date('Y-m-d');
$y0 = date('Y-m-d 00:00:00', strtotime('-1 day'));
$t0 = $today . ' 00:00:00';

$newY = (int)$q("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status <> 'spam' AND created_at >= :a AND created_at < :b", [':a' => $y0, ':b' => $t0])->fetchColumn();
$spamY = (int)$q("SELECT COUNT(*) FROM inquiries WHERE status = 'spam' AND created_at >= :a AND created_at < :b", [':a' => $y0, ':b' => $t0])->fetchColumn();
$untouched = (int)$q("SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND status = 'new'")->fetchColumn();
$fu = $q("SELECT id, name, phone, follow_up_date FROM inquiries WHERE is_deleted = 0 AND status NOT IN ('spam','booked','completed','lost','closed')
    AND follow_up_date <> '' AND follow_up_date <= :t ORDER BY follow_up_date LIMIT 8", [':t' => $today])->fetchAll();
$ev = $q("SELECT id, name, category, city, substr(event_date,1,10) d, status FROM inquiries WHERE is_deleted = 0 AND status IN ('booked','completed','negotiation')
    AND substr(event_date,1,10) BETWEEN :a AND :b ORDER BY event_date LIMIT 8", [':a' => $today, ':b' => date('Y-m-d', strtotime('+7 days'))])->fetchAll();
$recv = (float)$q('SELECT COALESCE(SUM(amount),0) FROM payments WHERE paid_on >= :m', [':m' => date('Y-m-01')])->fetchColumn();

$L = ['☀️ *Good morning — QAZI CLUB CRM*', date('l, d M Y'), ''];
$L[] = "📥 New leads yesterday: *$newY*" . ($spamY ? " (+$spamY junk blocked)" : '');
$L[] = "⏳ Waiting for first reply: *$untouched*";
if ($recv > 0) $L[] = '💰 Received this month: *' . money_inr($recv) . '*';
if ($fu) {
    $L[] = '';
    $L[] = '↻ *Follow-ups due*';
    foreach ($fu as $r) $L[] = '• ' . ($r['name'] ?: 'Unnamed') . ' — ' . $r['phone'] . ($r['follow_up_date'] < $today ? ' (overdue)' : '') . ' #' . $r['id'];
}
if ($ev) {
    $L[] = '';
    $L[] = '📅 *Events in the next 7 days*';
    foreach ($ev as $r) $L[] = '• ' . date('d M', strtotime($r['d'])) . ' — ' . ($r['name'] ?: 'Unnamed') . ' · ' . $r['category'] . ($r['city'] ? ' · ' . $r['city'] : '') . ($r['status'] === 'negotiation' ? ' (negotiating)' : '');
}
$L[] = '';
$L[] = '➡️ https://qaziclub.com/crm/';
$msg = implode("\n", $L);
$sent = 0;
foreach (wa_admin_numbers() as $n) {
    $r = wa_send_text($n, $msg, 0, 'digest');
    if ($r['ok']) $sent++; else echo "failed $n: {$r['error']}\n";
}
echo date('c') . " digest sent to $sent number(s)\n";
