<?php
// Lead scoring run (cron every 30 min, CLI only):
//  1) AI + rules for changed leads and open leads never scored by AI (max 25 per run)
//  2) rules-only refresh for open leads not re-scored in 20 hours (date proximity / staleness change daily)
//  3) clear the badge on leads that are no longer open
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/scoring.php';
$pdo = db();
$open = "'" . implode("','", SCORE_OPEN_STATUSES) . "'";
$ai = 0;
foreach ($pdo->query("SELECT id FROM inquiries WHERE is_deleted = 0 AND status IN ($open) AND (score_dirty = 1 OR ai_scored_at = '')
    ORDER BY score_dirty DESC, id DESC LIMIT 25")->fetchAll(PDO::FETCH_COLUMN) as $id) {
    $r = score_lead((int)$id, true);
    if ($r && $r['ai'] !== null) $ai++;
}
$rules = 0;
$st = $pdo->prepare("SELECT id FROM inquiries WHERE is_deleted = 0 AND status IN ($open) AND (scored_at = '' OR scored_at < :t) LIMIT 500");
$st->execute([':t' => date('Y-m-d H:i:s', time() - 20 * 3600)]);
foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
    score_lead((int)$id, false);
    $rules++;
}
$cleared = $pdo->exec("UPDATE inquiries SET lead_temp = '', score_dirty = 0 WHERE lead_temp <> '' AND (is_deleted = 1 OR status NOT IN ($open))");
echo date('c') . " ai_scored=$ai rules_refreshed=$rules cleared=$cleared\n";
