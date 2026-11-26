<?php
// Daily maintenance (cron, CLI only): backup, retention purge, log cleanup.
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../lib/bootstrap.php';
$pdo = db();
$f = backup_db('daily');
prune_backups(14);
$out = ['backup' => $f ? basename($f) : 'FAILED'];
$sd = setting_int('spam_retention_days');
if ($sd > 0) {
    $c = date('Y-m-d H:i:s', time() - $sd * 86400);
    $pdo->prepare("DELETE FROM activity WHERE lead_id IN (SELECT id FROM inquiries WHERE status = 'spam' AND created_at < :c)")->execute([':c' => $c]);
    $pdo->prepare("DELETE FROM payments WHERE lead_id IN (SELECT id FROM inquiries WHERE status = 'spam' AND created_at < :c)")->execute([':c' => $c]);
    $pdo->prepare("DELETE FROM wa_log WHERE lead_id IN (SELECT id FROM inquiries WHERE status = 'spam' AND created_at < :c)")->execute([':c' => $c]);
    $st = $pdo->prepare("DELETE FROM inquiries WHERE status = 'spam' AND created_at < :c");
    $st->execute([':c' => $c]);
    $out['spam_purged'] = $st->rowCount();
}
$td = setting_int('trash_retention_days');
if ($td > 0) {
    $c = date('Y-m-d H:i:s', time() - $td * 86400);
    $pdo->prepare("DELETE FROM activity WHERE lead_id IN (SELECT id FROM inquiries WHERE is_deleted = 1 AND deleted_at <> '' AND deleted_at < :c)")->execute([':c' => $c]);
    $pdo->prepare("DELETE FROM payments WHERE lead_id IN (SELECT id FROM inquiries WHERE is_deleted = 1 AND deleted_at <> '' AND deleted_at < :c)")->execute([':c' => $c]);
    $pdo->prepare("DELETE FROM wa_log WHERE lead_id IN (SELECT id FROM inquiries WHERE is_deleted = 1 AND deleted_at <> '' AND deleted_at < :c)")->execute([':c' => $c]);
    $st = $pdo->prepare("DELETE FROM inquiries WHERE is_deleted = 1 AND deleted_at <> '' AND deleted_at < :c");
    $st->execute([':c' => $c]);
    $out['trash_purged'] = $st->rowCount();
}
$pdo->prepare('DELETE FROM login_attempts WHERE created_at < :c')->execute([':c' => date('Y-m-d H:i:s', time() - 90 * 86400)]);
$pdo->prepare('DELETE FROM audit_log WHERE created_at < :c')->execute([':c' => date('Y-m-d H:i:s', time() - 365 * 86400)]);
foreach (glob(CRM_ROOT . '/sessions/sess_*') ?: [] as $s) {
    if (filemtime($s) < time() - 43200) @unlink($s);
}
$pdo->exec('PRAGMA optimize');
echo date('c') . ' ' . json_encode($out) . "\n";
