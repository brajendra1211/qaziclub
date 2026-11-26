<?php
/**
 * QAZI CLUB — visitor tracing helpers: offline IP geolocation (DB-IP Lite, CC BY 4.0 —
 * "IP Geolocation by DB-IP"), network/ISP, datacenter/VPN detection, and user-agent parsing.
 * No visitor data is sent to third parties.
 */

require_once CRM_ROOT . '/vendor/autoload.php';

define('GEO_CITY_DB', CRM_ROOT . '/geo/dbip-city.mmdb');
define('GEO_ASN_DB', CRM_ROOT . '/geo/dbip-asn.mmdb');

const DATACENTER_ASN_WORDS = [
    'amazon', 'aws', 'google cloud', 'google llc', 'microsoft', 'azure', 'digitalocean', 'ovh', 'hetzner', 'linode', 'akamai',
    'vultr', 'contabo', 'oracle', 'alibaba', 'tencent', 'choopa', 'leaseweb', 'm247', 'cloudflare', 'datacamp', 'hostinger',
    'godaddy', 'scaleway', 'packet', 'zenlayer', 'cogent', 'psychz', 'quadranet', 'colocrossing', 'hivelocity', 'servers.com',
    'nordvpn', 'expressvpn', 'surfshark', 'private internet access', 'proton', 'mullvad', 'hosting', 'datacenter', 'data center', 'vps',
];

function geo_lookup(string $ip): array
{
    static $city = false, $asn = false;
    $out = ['city' => '', 'region' => '', 'country' => '', 'cc' => '', 'lat' => '', 'lon' => '', 'isp' => '', 'asn' => '', 'datacenter' => 0];
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return $out;
    }
    try {
        if ($city === false) $city = is_file(GEO_CITY_DB) ? new \MaxMind\Db\Reader(GEO_CITY_DB) : null;
        if ($asn === false) $asn = is_file(GEO_ASN_DB) ? new \MaxMind\Db\Reader(GEO_ASN_DB) : null;
        if ($city) {
            $r = $city->get($ip) ?: [];
            $out['city'] = (string)($r['city']['names']['en'] ?? '');
            $out['region'] = (string)($r['subdivisions'][0]['names']['en'] ?? '');
            $out['country'] = (string)($r['country']['names']['en'] ?? '');
            $out['cc'] = (string)($r['country']['iso_code'] ?? '');
            if (isset($r['location']['latitude'])) {
                $out['lat'] = (string)round((float)$r['location']['latitude'], 4);
                $out['lon'] = (string)round((float)$r['location']['longitude'], 4);
            }
        }
        if ($asn) {
            $a = $asn->get($ip) ?: [];
            $out['isp'] = (string)($a['autonomous_system_organization'] ?? '');
            $out['asn'] = isset($a['autonomous_system_number']) ? 'AS' . $a['autonomous_system_number'] : '';
            $low = strtolower($out['isp']);
            foreach (DATACENTER_ASN_WORDS as $w) {
                if ($low !== '' && str_contains($low, $w)) { $out['datacenter'] = 1; break; }
            }
        }
    } catch (\Throwable $e) {
        error_log('[qazi-geo] ' . $e->getMessage());
    }
    return $out;
}

function flag_emoji(string $cc): string
{
    if (!preg_match('/^[A-Z]{2}$/', $cc)) return '';
    return mb_chr(0x1F1E6 + ord($cc[0]) - 65) . mb_chr(0x1F1E6 + ord($cc[1]) - 65);
}

function geo_label(array $g): string
{
    $parts = array_values(array_unique(array_filter([$g['city'] ?? '', $g['region'] ?? '', $g['country'] ?? ''])));
    return $parts ? trim(flag_emoji((string)($g['cc'] ?? '')) . ' ' . implode(', ', $parts)) : 'Unknown location';
}

/** Lightweight user-agent parser: device type, model, OS, browser, in-app, bot. */
function ua_parse(string $ua): array
{
    $u = $ua;
    $o = ['type' => 'desktop', 'model' => '', 'os' => '', 'browser' => '', 'app' => '', 'bot' => 0];
    if ($u === '') { $o['type'] = 'unknown'; return $o; }
    if (preg_match('~bot|crawler|spider|curl|wget|python|httpclient|okhttp|headless|scrapy|go-http|java/|postman~i', $u)) { $o['bot'] = 1; $o['type'] = 'bot'; }
    if (preg_match('~iPad|Tablet|SM-T\d|Tab(?!le)~i', $u)) $o['type'] = 'tablet';
    elseif (preg_match('~Mobi|iPhone|Android.+Mobile|Windows Phone~i', $u)) $o['type'] = 'mobile';
    elseif (preg_match('~Android~i', $u)) $o['type'] = 'tablet';

    if (preg_match('~Android ([\d.]+)~', $u, $m)) {
        $o['os'] = 'Android ' . $m[1];
        if (preg_match('~Android [\d.]+; (?:[a-z]{2}-[a-z]{2}; )?([^;)]+?)(?: Build|\))~i', $u, $mm) && !preg_match('~^(K|wv|U)$~', trim($mm[1]))) $o['model'] = trim($mm[1]);
    } elseif (preg_match('~iPhone OS ([\d_]+)~', $u, $m)) { $o['os'] = 'iOS ' . str_replace('_', '.', $m[1]); $o['model'] = 'iPhone'; }
    elseif (preg_match('~iPad.*OS ([\d_]+)~', $u, $m)) { $o['os'] = 'iPadOS ' . str_replace('_', '.', $m[1]); $o['model'] = 'iPad'; }
    elseif (preg_match('~Windows NT 10~', $u)) $o['os'] = 'Windows 10/11';
    elseif (preg_match('~Windows NT ([\d.]+)~', $u, $m)) $o['os'] = 'Windows NT ' . $m[1];
    elseif (preg_match('~Mac OS X ([\d_]+)~', $u, $m)) $o['os'] = 'macOS ' . str_replace('_', '.', $m[1]);
    elseif (preg_match('~CrOS~', $u)) $o['os'] = 'ChromeOS';
    elseif (preg_match('~Linux~', $u)) $o['os'] = 'Linux';

    foreach (['Instagram' => '~Instagram~', 'Facebook' => '~FBAN|FBAV|FB_IAB~', 'WhatsApp' => '~WhatsApp~', 'LinkedIn' => '~LinkedInApp~', 'Snapchat' => '~Snapchat~', 'Telegram' => '~Telegram~'] as $app => $re) {
        if (preg_match($re, $u)) { $o['app'] = $app; break; }
    }
    $br = [
        'Edge' => '~Edg(?:e|A|iOS)?/([\d]+)~', 'Opera' => '~OPR/([\d]+)~', 'Samsung Internet' => '~SamsungBrowser/([\d]+)~',
        'UC Browser' => '~UCBrowser/([\d]+)~', 'Firefox' => '~(?:Firefox|FxiOS)/([\d]+)~', 'Chrome' => '~(?:Chrome|CriOS)/([\d]+)~',
        'Safari' => '~Version/([\d]+).*Safari~',
    ];
    foreach ($br as $name => $re) {
        if (preg_match($re, $u, $m)) { $o['browser'] = $name . ' ' . $m[1]; break; }
    }
    if ($o['app'] !== '') $o['browser'] = $o['app'] . ' in-app' . ($o['browser'] ? ' (' . $o['browser'] . ')' : '');
    return $o;
}

function device_label(array $d): string
{
    $icon = ['mobile' => '📱', 'tablet' => '📲', 'desktop' => '💻', 'bot' => '🤖', 'unknown' => '❔'][$d['type'] ?? 'unknown'] ?? '❔';
    return trim($icon . ' ' . implode(' · ', array_filter([ucfirst((string)($d['type'] ?? '')), $d['model'] ?? '', $d['os'] ?? '', $d['browser'] ?? ''])));
}

function referrer_label(string $ref): string
{
    if ($ref === '') return 'Direct / typed URL';
    $h = strtolower((string)parse_url($ref, PHP_URL_HOST));
    foreach (['google' => 'Google', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'fb.' => 'Facebook', 'youtube' => 'YouTube', 'whatsapp' => 'WhatsApp', 't.co' => 'X / Twitter', 'twitter' => 'X / Twitter', 'linkedin' => 'LinkedIn', 'bing' => 'Bing', 'yahoo' => 'Yahoo'] as $k => $v) {
        if ($h !== '' && str_contains($h, $k)) return $v . ' (' . $h . ')';
    }
    return $h !== '' ? $h : $ref;
}

/** Download this month's DB-IP Lite databases (cron, monthly). */
function geo_update(): string
{
    $m = date('Y-m');
    $msg = [];
    foreach (['city' => GEO_CITY_DB, 'asn' => GEO_ASN_DB] as $t => $dest) {
        $url = "https://download.db-ip.com/free/dbip-{$t}-lite-{$m}.mmdb.gz";
        $gz = $dest . '.gz.tmp';
        $ch = curl_init($url);
        $fp = fopen($gz, 'wb');
        curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_TIMEOUT => 600, CURLOPT_FAILONERROR => true, CURLOPT_FOLLOWLOCATION => true]);
        $ok = curl_exec($ch);
        curl_close($ch);
        fclose($fp);
        if (!$ok || filesize($gz) < 100000) { @unlink($gz); $msg[] = "$t: download failed"; continue; }
        $in = gzopen($gz, 'rb');
        $tmp = $dest . '.tmp';
        $out = fopen($tmp, 'wb');
        while (!gzeof($in)) fwrite($out, gzread($in, 1 << 20));
        gzclose($in);
        fclose($out);
        @unlink($gz);
        if (filesize($tmp) > 100000 && rename($tmp, $dest)) { @chmod($dest, 0640); $msg[] = "$t: updated"; } else { @unlink($tmp); $msg[] = "$t: unpack failed"; }
    }
    return implode(', ', $msg);
}
