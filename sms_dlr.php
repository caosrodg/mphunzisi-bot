<?php
declare(strict_types=1);
// Delivery-report webhook (Africa's Talking "Delivery Reports" callback). Updates the status of each SMS we sent.
// Callback URL:  https://YOUR-DOMAIN/mphuzisi-php/sms_dlr.php?key=YOUR_SMS_WEBHOOK_SECRET
define('NO_SESSION', true);
require __DIR__ . '/config.php';
header('Content-Type: text/plain; charset=utf-8');

if (!webhook_key_ok()) { http_response_code(403); exit('Forbidden'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$id     = (string)($_POST['id'] ?? '');
$status = trim((string)($_POST['status'] ?? ''));
$reason = trim((string)($_POST['failureReason'] ?? ''));
if ($id !== '' && $status !== '') {
    db()->prepare("UPDATE sms_log SET status = ? WHERE direction = 'out' AND provider_id = ?")
        ->execute([mb_substr($reason !== '' ? "$status: $reason" : $status, 0, 60), $id]);
}
echo 'OK';
