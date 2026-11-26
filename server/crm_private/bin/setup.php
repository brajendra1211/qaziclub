<?php
// CLI only: php setup.php <old_sqlite_path>   (password read from STDIN)
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../lib/bootstrap.php';
$old = $argv[1] ?? '';
if (!is_file(CRM_DB) && $old !== '' && is_file($old)) {
    copy($old, CRM_DB);
    echo "imported $old\n";
}
$pdo = db();
echo 'leads: ' . $pdo->query('SELECT COUNT(*) FROM inquiries')->fetchColumn() . "\n";
$pw = trim((string)fgets(STDIN));
if ($pw !== '') {
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    $st = $pdo->prepare('INSERT INTO users (username, pass_hash, created_at) VALUES (:u, :h, :t)
        ON CONFLICT(username) DO UPDATE SET pass_hash = excluded.pass_hash');
    $st->execute([':u' => 'qaziadmin', ':h' => password_hash($pw, $algo), ':t' => now()]);
    echo "user qaziadmin ready\n";
}
// Backfill: log creation event for existing leads that have no activity yet
$pdo->exec("INSERT INTO activity (lead_id, created_at, actor, type, body)
    SELECT id, created_at, 'system', 'created', 'Lead received via \"' || COALESCE(source,'website') || '\"'
    FROM inquiries WHERE id NOT IN (SELECT DISTINCT lead_id FROM activity)");
