<?php
declare(strict_types=1);
// Webhook for SMS Mobile API (SMS_PROVIDER = 'smsmobileapi'): a learner texted your gateway phone.
// Dashboard -> Webhooks -> Add destination, event: sms.received only.
// URL:  https://YOUR-DOMAIN/mphuzitsi-glok-quiz/sms_mobileapi.php?key=YOUR_SMS_WEBHOOK_SECRET
define('NO_SESSION', true);
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/sms_core.php';
header('Content-Type: text/plain; charset=utf-8');

if (!webhook_key_ok()) { http_response_code(403); exit('Forbidden'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$j = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($j)) { exit('OK'); }

// Only react to incoming messages. Sent / delivered / api.submitted events are acknowledged and ignored,
// so the bot can never answer its own replies.
if (($j['type'] ?? '') !== 'sms.received') { exit('OK'); }

$d    = is_array($j['data'] ?? null) ? $j['data'] : [];
$from = trim((string)($d['from'] ?? ''));
$text = trim((string)($d['message'] ?? ''));
$id   = (string)($d['guid'] ?? ($j['id'] ?? ''));

if ($from === '' || $text === '') { exit('OK'); }

// ---- Dashboard test events: acknowledge but don't reply to the fake number ----
if (!empty($d['test_mode'])) {
    file_put_contents(__DIR__ . '/sms_log.txt', date('c') . " TEST EVENT OK (no reply sent)\n", FILE_APPEND);
    exit('OK');
}

// ---- Only reply to real people's phone numbers ----
// Blocks sender names (Airtel, TNM, NBM...) and short codes (322, 321...).
$clean = preg_replace('/[\s\-\(\)]/', '', $from);
if (!preg_match('/^\+?\d{9,15}$/', $clean)) {
    file_put_contents(__DIR__ . '/sms_log.txt', date('c') . " SKIPPED non-person sender: $from\n", FILE_APPEND);
    exit('OK');
}

// ---- Optional: Malawi numbers only (delete this block to allow all countries) ----
if (!preg_match('/^(\+265|265|0)(8|9)\d{8}$/', $clean)) {
    file_put_contents(__DIR__ . '/sms_log.txt', date('c') . " SKIPPED non-Malawi sender: $from\n", FILE_APPEND);
    exit('OK');
}

// ---- Optional: numbers you never want answered (banks, Saccos with long numbers) ----
$blocked = [];   // e.g. ['+265999000111', '0888123456']
if (in_array($clean, $blocked, true)) {
    file_put_contents(__DIR__ . '/sms_log.txt', date('c') . " SKIPPED blocked sender: $from\n", FILE_APPEND);
    exit('OK');
}

sms_receive(normalize_phone($from), $text, $id);
exit('OK');