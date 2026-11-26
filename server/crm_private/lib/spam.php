<?php
/**
 * QAZI CLUB CRM — junk / spam scoring.
 * Returns a score (0..200) and human-readable reasons. Nothing is ever rejected
 * here: high scores are quarantined into the Spam folder so a real lead can be restored.
 */

const DISPOSABLE_DOMAINS = [
    'mailinator.com', 'yopmail.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org',
    'trashmail.com', 'getnada.com', 'sharklasers.com', 'dispostable.com', 'maildrop.cc', 'fakeinbox.com',
    'throwawaymail.com', 'mintemail.com', 'emailondeck.com', 'mohmal.com', 'tempail.com', 'burnermail.io',
];
const COMMON_DOMAINS = [
    'gmail.com', 'yahoo.com', 'yahoo.co.in', 'yahoo.in', 'outlook.com', 'hotmail.com', 'live.com', 'icloud.com',
    'rediffmail.com', 'protonmail.com', 'proton.me', 'aol.com', 'zoho.com', 'msn.com', 'me.com', 'qaziclub.com',
];
const DOMAIN_TYPOS = ['gamil.com', 'gmial.com', 'gmai.com', 'gmail.co', 'gmail.con', 'gmaill.com', 'gnail.com', 'yaho.com', 'hotmal.com'];

/**
 * @param array $L   lead fields (name, email, phone, city, category, message, event_date, expected_guests, id?)
 * @param array $ctx live => bool (new web submission), ua, origin, referer, honeypot, ip, check_mx
 * @return array{0:int,1:array<string>,2:bool} [score, reasons, isDuplicate]
 */
function lead_spam_score(array $L, array $ctx, PDO $pdo): array
{
    $score = 0;
    $why = [];
    $add = function (int $pts, string $reason) use (&$score, &$why): void {
        $score += $pts;
        $why[] = $reason . ' (+' . $pts . ')';
    };

    $name   = trim((string)($L['name'] ?? ''));
    $email  = strtolower(trim((string)($L['email'] ?? '')));
    $phone  = trim((string)($L['phone'] ?? ''));
    $msg    = trim((string)($L['message'] ?? ''));
    $city   = trim((string)($L['city'] ?? ''));
    $ip     = (string)($ctx['ip'] ?? ($L['ip_address'] ?? ''));
    $selfId = (int)($L['id'] ?? 0);
    $digits = phone_digits($phone);
    $local  = (strlen($digits) === 12 && str_starts_with($digits, '91')) ? substr($digits, 2) : $digits;
    if (strlen($local) === 11 && $local[0] === '0') {
        $local = substr($local, 1);
    }
    $domain = str_contains($email, '@') ? substr((string)strrchr($email, '@'), 1) : '';

    // 1) Honeypot (hidden form field only bots fill)
    if (!empty($ctx['honeypot'])) {
        $add(100, 'Hidden honeypot field was filled');
    }

    // 2) Blocklist
    $block = $pdo->prepare('SELECT kind, value FROM blocklist');
    $block->execute();
    $keywords = [];
    foreach ($block->fetchAll() as $b) {
        $val = strtolower((string)$b['value']);
        switch ($b['kind']) {
            case 'ip':
                if ($ip !== '' && $ip === $val) $add(100, 'Blocked IP');
                break;
            case 'email':
                if ($email !== '' && $email === $val) $add(100, 'Blocked email');
                break;
            case 'domain':
                if ($domain !== '' && $domain === $val) $add(100, 'Blocked email domain');
                break;
            case 'phone':
                $bd = phone_digits($val);
                if ($bd !== '' && $local !== '' && str_ends_with($local, substr($bd, -10))) $add(100, 'Blocked phone');
                break;
            case 'keyword':
                $keywords[] = $val;
                break;
        }
    }

    // 3) Live request signals (only for fresh web submissions)
    if (!empty($ctx['live'])) {
        $ua = strtolower((string)($ctx['ua'] ?? ''));
        if ($ua === '') {
            $add(40, 'No browser user-agent');
        } elseif (preg_match('~curl|wget|python|httpclient|okhttp|go-http|java/|libwww|scrapy|\bbot\b|spider|crawler|headless|postman|insomnia|axios|node-fetch|php/|guzzle~', $ua)) {
            $add(45, 'Automated client (not a browser)');
        }
        $origin = (string)($ctx['origin'] ?? '');
        if ($origin === '') {
            $origin = (string)($ctx['referer'] ?? '');
        }
        if ($origin === '') {
            $add(25, 'No Origin/Referer header');
        } elseif (!preg_match('~^https?://(www\.)?qaziclub\.com(/|:|$)~i', $origin)) {
            $add(40, 'Submitted from a foreign website');
        }
        if (!empty($ctx['datacenter'])) {
            $add(20, 'Visitor network is a datacenter / VPN');
        }
        if ($ip !== '') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE ip_address = :ip AND created_at >= :s");
            $st->execute([':ip' => $ip, ':s' => date('Y-m-d H:i:s', time() - 86400)]);
            if ((int)$st->fetchColumn() >= 3) {
                $add(20, 'Many submissions from same IP today');
            }
        }
    }

    // 4) Contact details
    if ($email === '' && $local === '') {
        $add(30, 'No email and no phone');
    }
    if ($email !== '') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $add(30, 'Invalid email format');
        } else {
            if (in_array($domain, DISPOSABLE_DOMAINS, true)) {
                $add(40, 'Disposable email address');
            } elseif (in_array($domain, DOMAIN_TYPOS, true)) {
                $add(10, 'Email domain looks mistyped');
            } elseif (!in_array($domain, COMMON_DOMAINS, true) && !empty($ctx['check_mx']) && function_exists('checkdnsrr')) {
                if (!@checkdnsrr($domain, 'MX') && !@checkdnsrr($domain, 'A')) {
                    $add(30, 'Email domain does not exist');
                }
            }
        }
    }
    if ($phone !== '') {
        $indian = strlen($local) === 10 && preg_match('/^[6-9]/', $local);
        $intl = str_starts_with($phone, '+') && strlen($digits) >= 8 && strlen($digits) <= 15;
        if (!$indian && !$intl) {
            $add(strlen($digits) >= 8 && strlen($digits) <= 15 ? 10 : 25, 'Unusual phone number');
        }
        if (preg_match('/^(\d)\1{6,}$/', $local) || in_array($local, ['1234567890', '0123456789', '9876543210', '9999999999'], true)) {
            $add(35, 'Fake phone pattern');
        }
    }

    // 5) Name
    $junk = '/\b(test|testing|xyz|asdf|asd|qwerty|abc|dummy|sample|fake|null|undefined|lorem|ipsum|aaa+|xxx+)\b/i';
    if ($name === '') {
        $add(10, 'No name');
    } elseif (mb_strlen($name) < 2 || preg_match('/^[\d\W_]+$/u', $name)) {
        $add(25, 'Invalid name');
    } elseif (preg_match($junk, $name)) {
        $add(30, 'Junk / test name');
    } elseif (preg_match('/[bcdfghjklmnpqrstvwxz]{6,}/i', str_replace(' ', '', $name))) {
        $add(20, 'Gibberish name');
    }

    // 6) Message content
    $text = strtolower($name . ' ' . $msg . ' ' . $city);
    if ($msg !== '' && preg_match($junk, $msg)) {
        $add(30, 'Junk / test words in message');
    }
    $links = preg_match_all('~https?://|www\.~i', $msg);
    if ($links >= 2) {
        $add(30, 'Several links in message');
    } elseif ($links === 1) {
        $add(10, 'Link in message');
    }
    $kwList = array_merge(array_filter(array_map('trim', explode("\n", strtolower(setting('spam_keywords'))))), $keywords);
    foreach (array_unique($kwList) as $kw) {
        if ($kw !== '' && str_contains($text, $kw)) {
            $add(35, 'Spam keyword "' . $kw . '"');
            break;
        }
    }
    if (preg_match('/[\x{0400}-\x{04FF}\x{4E00}-\x{9FFF}]/u', $msg . $name)) {
        $add(25, 'Cyrillic/Chinese text');
    }

    // 7) Event date sanity
    $ev = trim((string)($L['event_date'] ?? ''));
    if ($ev !== '') {
        $ts = strtotime($ev);
        if ($ts === false) {
            $add(10, 'Unreadable event date');
        } elseif ($ts < strtotime('-1 day', strtotime(substr((string)($L['created_at'] ?? now()), 0, 10)))) {
            $add(15, 'Event date already passed when submitted');
        } elseif ($ts > strtotime('+3 years')) {
            $add(15, 'Event date unrealistically far');
        }
    }
    $guests = phone_digits((string)($L['expected_guests'] ?? ''));
    if ($guests !== '' && strlen($guests) >= 7) {
        $add(10, 'Guest count looks like a phone number');
    }

    // 8) Duplicate of a recent lead (same phone or email in 7 days)
    $dup = false;
    if ($local !== '' || $email !== '') {
        $sql = "SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0 AND id <> :id AND created_at >= :s AND (";
        $p = [':id' => $selfId, ':s' => date('Y-m-d H:i:s', strtotime((string)($L['created_at'] ?? now())) - 7 * 86400)];
        $or = [];
        if (strlen($local) >= 8) {
            $or[] = 'phone LIKE :ph';
            $p[':ph'] = '%' . substr($local, -10);
        }
        if ($email !== '') {
            $or[] = 'LOWER(email) = :em';
            $p[':em'] = $email;
        }
        if ($or) {
            if ($selfId > 0) {
                $sql .= implode(' OR ', $or) . ') AND id < :id2';
                $p[':id2'] = $selfId;
            } else {
                $sql .= implode(' OR ', $or) . ')';
            }
            $st = $pdo->prepare($sql);
            $st->execute($p);
            if ((int)$st->fetchColumn() > 0) {
                $dup = true;
                $add(25, 'Duplicate of a recent lead');
            }
        }
    }

    return [min($score, 200), $why, $dup];
}
