<?php
declare(strict_types=1);
// Webhook for "SMS Gateway for Android" (SMS_PROVIDER = 'gateway'): your own phone and SIM card.
// Webhook URL:  https://YOUR-DOMAIN/mphuzisi-php/sms_gateway.php?key=YOUR_SMS_WEBHOOK_SECRET
// Register it for you by opening check.php?key=...&register=1
define('NO_SESSION', true);
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/sms_core.php';
header('Content-Type: text/plain; charset=utf-8');

if (!webhook_key_ok()) { http_response_code(403); exit('Forbidden'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$raw = file_get_contents('php://input') ?: '';
if (GATEWAY_SIGNING_KEY !== '') {                          // optional extra check: the app signs each webhook
    $sig = (string)($_SERVER['HTTP_X_SIGNATURE'] ?? '');
    $ts  = (string)($_SERVER['HTTP_X_TIMESTAMP'] ?? '');
    if ($sig === '' || !hash_equals(hash_hmac('sha256', $raw . $ts, GATEWAY_SIGNING_KEY), $sig) || abs(time() - (int)$ts) > 600) {
        http_response_code(401); exit('Bad signature');
    }
}

$j = json_decode($raw, true);
if (!is_array($j)) exit('OK');
$event = (string)($j['event'] ?? '');
$p = is_array($j['payload'] ?? null) ? $j['payload'] : [];

if ($event === 'sms:received') {                           // a learner texted the phone
    sms_receive(normalize_phone((string)($p['phoneNumber'] ?? '')), trim((string)($p['message'] ?? '')), (string)($p['messageId'] ?? ''));
    exit;
}

$states = ['sms:sent' => 'Sent', 'sms:delivered' => 'Delivered', 'sms:failed' => 'Failed'];   // delivery updates for replies we sent
if (isset($states[$event]) && !empty($p['messageId'])) {
    $status = $states[$event] . (($event === 'sms:failed' && !empty($p['reason'])) ? ': ' . $p['reason'] : '');
    db()->prepare("UPDATE sms_log SET status = ? WHERE direction = 'out' AND provider_id = ?")
        ->execute([mb_substr($status, 0, 60), (string)$p['messageId']]);
}
echo 'OK';
