<?php
// Monthly refresh of the offline IP-geolocation databases (DB-IP Lite, CC BY 4.0). CLI only.
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/track.php';
echo date('c') . ' ' . geo_update() . ' | ' . cloudflare_ranges_update() . "\n";
