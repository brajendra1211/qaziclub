<?php
/**
 * QAZI CLUB — public site config for the mobile contact bar and booking popup.
 * GET /api/site.php?action=config → phone / WhatsApp / email, feature switches, booking categories.
 * Values are edited in CRM → Website.
 */

require '/home/qaziclub/crm_private/lib/bootstrap.php';
require_once '/home/qaziclub/crm_private/lib/whatsapp.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=120');
header('X-Content-Type-Options: nosniff');

$phone = phone_digits(setting('site_phone'));
$tel = $phone === '' ? '' : (strlen($phone) === 10 ? '+91' . $phone : '+' . ltrim($phone, '+'));
$wa = wa_phone(setting('site_whatsapp') ?: setting('site_phone'));
$waLink = wa_phone_ok($wa) ? 'https://wa.me/' . (strlen($wa) === 10 ? '91' . $wa : $wa) . '?text=' . rawurlencode("Namaste! I'd like to book Qazi Touqeer for an event.") : '';
$email = filter_var(setting('site_email'), FILTER_VALIDATE_EMAIL) ? setting('site_email') : '';
$chat = false;
if (setting('ai_enabled') === '1' && setting('ai_api_key') !== '') $chat = true;
// pretty phone for display: +91 98765 43210
$telShow = $tel === '' ? '' : (strlen($phone) === 10 ? '+91 ' . substr($phone, 0, 5) . ' ' . substr($phone, 5) : $tel);

echo json_encode([
    'topbar' => setting('site_topbar') !== '0',
    'tel_display' => $telShow,
    'bar' => setting('site_bar') !== '0',
    'popup' => setting('site_popup') !== '0',
    'desktop_book' => setting('site_desktop_book') !== '0',
    'tel' => $tel,
    'whatsapp' => $waLink,
    'email' => $email,
    'chat' => $chat,
    'categories' => [
        'Live Concerts & Live Shows', 'College Fest', 'Royal Milestones & VIP', 'Corporate Events',
        'Clubs & Superlounges', 'Brand Collaborations & Endorsements', 'Meet Qazi in Person',
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
