<?php
// CLI only: re-score every lead with current rules; untouched "new" leads above threshold -> spam.
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/spam.php';
$pdo = db();
$th = setting_int('spam_threshold');
$upd = $pdo->prepare('UPDATE inquiries SET spam_score = :s, spam_reasons = :r, is_duplicate = :d, status = :st WHERE id = :id');
$moved = []; $sus = 0; $n = 0;
foreach ($pdo->query('SELECT * FROM inquiries WHERE is_deleted = 0 ORDER BY id ASC')->fetchAll() as $L) {
    [$score, $why, $dup] = lead_spam_score($L, ['ip' => (string)$L['ip_address'], 'check_mx' => true], $pdo);
    $st = (string)$L['status'];
    if ($st === 'new' && $score >= $th) {
        $st = 'spam';
        $moved[] = '#' . $L['id'] . ' score ' . $score . ': ' . implode('; ', $why);
        log_activity((int)$L['id'], 'system', 'spam', 'Moved to Spam by initial junk check (score ' . $score . ')');
    } elseif ($score >= setting_int('suspect_threshold')) {
        $sus++;
    }
    $upd->execute([':s' => $score, ':r' => implode("\n", $why), ':d' => $dup ? 1 : 0, ':st' => $st, ':id' => $L['id']]);
    $n++;
}
echo "checked=$n moved_to_spam=" . count($moved) . " suspicious_kept=$sus\n";
foreach ($moved as $m) echo "  $m\n";
