<?php
/**
 * QAZI CLUB CRM — new-lead email notification.
 */

function send_lead_notification(array $L, int $id): bool
{
    $to = setting('notify_email');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $name = trim((string)($L['name'] ?? '')) ?: 'Website Visitor';
    $email = trim((string)($L['email'] ?? ''));
    $category = trim((string)($L['category'] ?? '')) ?: 'Inquiry';
    $subject = '=?UTF-8?B?' . base64_encode("New lead #{$id}: {$name} — {$category} | QAZI CLUB") . '?=';

    $headers = [
        'MIME-Version: 1.0',
        'Content-type: text/html; charset=UTF-8',
        'From: Qazi Club CRM <info@qaziclub.com>',
        'X-Mailer: QaziClub-CRM',
    ];
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $safeReplyName = preg_replace('/[\r\n"<>]/', '', $name);
        $headers[] = 'Reply-To: "' . $safeReplyName . '" <' . $email . '>';
    }

    $rows = [
        'Name' => $name,
        'Phone / WhatsApp' => $L['phone'] ?? '',
        'Email' => $email,
        'City' => $L['city'] ?? '',
        'Category' => $category,
        'Event date' => $L['event_date'] ?? '',
        'Slot / Duration' => $L['slot_or_duration'] ?? '',
        'Expected guests' => $L['expected_guests'] ?? '',
        'Budget currency' => $L['budget'] ?? '',
        'Source' => $L['source'] ?? '',
    ];
    $tr = '';
    foreach ($rows as $k => $v) {
        if (trim((string)$v) === '') {
            continue;
        }
        $tr .= '<tr><td style="padding:8px;color:#7A7366;font-size:11px;font-weight:bold;text-transform:uppercase;width:35%;border-bottom:1px solid #F0ECE4">'
            . h($k) . '</td><td style="padding:8px;font-weight:bold;border-bottom:1px solid #F0ECE4">' . h($v) . '</td></tr>';
    }
    $msg = nl2br(h($L['message'] ?? '')) ?: '<i>No message</i>';
    $link = 'https://qaziclub.com/crm/?p=lead&id=' . $id;
    $score = (int)($L['spam_score'] ?? 0);
    $warn = $score >= setting_int('suspect_threshold')
        ? '<p style="margin:0 0 16px;padding:10px 14px;background:#FFF4E5;border-left:4px solid #F59E0B;border-radius:6px;font-size:13px">⚠ Marked as <b>suspicious</b> (score ' . $score . '). Please verify before replying.</p>'
        : '';

    $html = '<!DOCTYPE html><html><body style="margin:0;padding:20px;background:#FAF8F5;font-family:Arial,Helvetica,sans-serif;color:#141312">'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#fff;border:2px solid #D8AE56;border-radius:14px;overflow:hidden">'
        . '<tr><td style="background:#1A1815;padding:22px;text-align:center;border-bottom:3px solid #D8AE56">'
        . '<div style="color:#F3D084;font-size:22px;font-weight:900;letter-spacing:2px">QAZI CLUB CRM</div>'
        . '<div style="color:#D7D0C0;font-size:12px;letter-spacing:1px;margin-top:4px">NEW LEAD #' . $id . ' · ' . h(now()) . ' IST</div></td></tr>'
        . '<tr><td style="padding:22px">' . $warn
        . '<table width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border-collapse:collapse">' . $tr . '</table>'
        . '<div style="margin-top:18px;font-size:11px;font-weight:bold;color:#7A7366;text-transform:uppercase">Message</div>'
        . '<div style="margin-top:6px;background:#FAF8F5;border:1px solid #E6DFD1;border-radius:10px;padding:14px;line-height:1.6">' . $msg . '</div>'
        . '<div style="margin-top:22px;text-align:center"><a href="' . h($link) . '" style="display:inline-block;padding:12px 26px;background:#B68938;color:#fff;text-decoration:none;font-weight:bold;border-radius:40px">Open in CRM</a></div>'
        . '</td></tr></table></body></html>';

    return @mail($to, $subject, $html, implode("\r\n", $headers), '-f info@qaziclub.com');
}
