<?php
declare(strict_types=1);
// Webhook for SMS Mobile API (SMS_PROVIDER = 'smsmobileapi'): a learner texted your gateway phone.
// Webhook URL:  https://YOUR-DOMAIN/mphuzitsi-glok-quiz/sms_mobileapi.php?key=YOUR_SMS_WEBHOOK_SECRET
define('NO_SESSION', true);
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/sms_core.php';
header('Content-Type: text/plain; charset=utf-8');

if (!webhook_key_ok()) { http_response_code(403); exit('Forbidden'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }

// Accept JSON, form-encoded or query-string delivery.
$raw = file_get_contents('php://input') ?: '';
$j = json_decode($raw, true);
$data = is_array($j) ? $j : array_merge($_GET, $_POST);
unset($data['key']);

// Some providers wrap the message in "data", "payload" or "message".
foreach (['payload', 'data'] as $wrap) {
    if (isset($data[$wrap]) && is_array($data[$wrap])) { $data = array_merge($data, $data[$wrap]); }
}
if (isset($data['message']) && is_array($data['message'])) { $data = array_merge($data, $data['message']); }

// First non-empty value among the possible field names.
$pick = function (array $names) use ($data): string {
    foreach ($names as $n) {
        if (isset($data[$n]) && is_scalar($data[$n]) && trim((string)$data[$n]) !== '') { return trim((string)$data[$n]); }
    }
    return '';
};

$from = $pick(['from', 'sender', 'phone', 'phoneNumber', 'phone_number', 'number', 'msisdn', 'contact']);
$text = $pick(['text', 'message', 'body', 'content', 'sms', 'msg']);
$id   = $pick(['id', 'messageId', 'message_id', 'guid', 'uid']);

// Ignore delivery/sent events and our own outgoing messages so the bot never replies to itself.
$dir = strtolower($pick(['direction', 'type', 'event', 'status']));
if ($dir !== '' && preg_match('/sent|deliver|fail|outgoing|out$/', $dir) && !preg_match('/receiv|incoming/', $dir)) { exit('OK'); }

if ($from === '' || $text === '') {
    // Unknown format: keep a short log (no key) so the field names above can be adjusted. Delete this file afterwards.
    file_put_contents(__DIR__ . '/sms_debug.log', date('c') . ' ' . substr($raw !== '' ? $raw : json_encode($data), 0, 1000) . "\n", FILE_APPEND);
    exit('OK');
}

sms_receive(normalize_phone($from), $text, $id);
exit('OK');