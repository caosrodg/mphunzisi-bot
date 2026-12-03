<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_admin();

$days = max(1, min(365, (int)($_GET['days'] ?? 30)));   // integer, safe to place in SQL
$since = "q.created_at >= NOW() - INTERVAL $days DAY";

$sets = [
  'totals' => "SELECT COUNT(*) questions, COUNT(DISTINCT q.user_id) users, COUNT(DISTINCT q.school_id) schools,
                 COALESCE(SUM(q.channel='sms'),0) sms, COALESCE(SUM(q.channel='web'),0) web,
                 COALESCE(SUM(q.source IN ('web','both')),0) used_web, COALESCE(SUM(q.source='none'),0) unanswered
               FROM queries q WHERE $since",
  'top_questions' => "SELECT MIN(q.question) question, COUNT(*) asked, MAX(q.topic) topic, COUNT(DISTINCT q.school_id) schools
               FROM queries q WHERE $since GROUP BY q.q_key ORDER BY asked DESC LIMIT 25",
  'unanswered' => "SELECT MIN(q.question) question, COUNT(*) asked, MAX(q.topic) topic
               FROM queries q WHERE $since AND q.source = 'none' GROUP BY q.q_key ORDER BY asked DESC LIMIT 25",
  'topics' => "SELECT q.topic, COUNT(*) asked FROM queries q WHERE $since GROUP BY q.topic ORDER BY asked DESC LIMIT 25",
  'classes' => "SELECT IF(q.class_level='','(not given)',q.class_level) class_level, COUNT(*) asked
               FROM queries q WHERE $since GROUP BY 1 ORDER BY asked DESC",
  'districts' => "SELECT IF(q.district='','(not given)',q.district) district, COUNT(*) asked, COUNT(DISTINCT q.user_id) users
               FROM queries q WHERE $since GROUP BY 1 ORDER BY asked DESC",
  'schools' => "SELECT s.name school, s.district, COUNT(*) asked, COUNT(DISTINCT q.user_id) users,
                 (SELECT q2.topic FROM queries q2 WHERE q2.school_id = s.id AND q2.created_at >= NOW() - INTERVAL $days DAY
                  GROUP BY q2.topic ORDER BY COUNT(*) DESC LIMIT 1) top_topic, s.lat, s.lng
               FROM queries q JOIN schools s ON s.id = q.school_id WHERE $since GROUP BY s.id ORDER BY asked DESC LIMIT 100",
  'frequent_users' => "SELECT u.full_name, u.channel, u.class_level, s.name school, u.district, COUNT(*) asked,
                 MAX(q.created_at) last_asked, u.phone
               FROM queries q JOIN users u ON u.id = q.user_id LEFT JOIN schools s ON s.id = u.school_id
               WHERE $since GROUP BY u.id ORDER BY asked DESC LIMIT 25",
  'sms_delivery' => "SELECT COALESCE(l.status,'(waiting)') status, COUNT(*) messages FROM sms_log l
               WHERE l.direction='out' AND l.created_at >= NOW() - INTERVAL $days DAY GROUP BY 1 ORDER BY messages DESC",
  'sms_stats' => "SELECT l.direction, COUNT(*) messages FROM sms_log l WHERE l.created_at >= NOW() - INTERVAL $days DAY GROUP BY l.direction",
  'sms_users' => "SELECT COUNT(*) users FROM users WHERE phone IS NOT NULL",
  'broadcasts' => "SELECT b.created_at, b.audience, b.recipients, b.sent, b.failed, b.message FROM broadcasts b ORDER BY b.id DESC LIMIT 20",
  'school_options' => "SELECT id, name, district FROM schools ORDER BY name LIMIT 1000",
  'daily' => "SELECT DATE(q.created_at) day, COUNT(*) asked FROM queries q WHERE $since GROUP BY day ORDER BY day",
  'points' => "SELECT q.lat, q.lng, q.topic, q.class_level FROM queries q WHERE q.lat IS NOT NULL AND $since ORDER BY q.id DESC LIMIT 2000",
];

$data = [];
foreach ($sets as $k => $sql) $data[$k] = db()->query($sql)->fetchAll();

foreach ($data['frequent_users'] as &$row) {          // show only part of the phone number
    $p = (string)$row['phone'];
    $row['phone'] = $p === '' ? '' : substr($p, 0, 4) . '***' . substr($p, -3);
}
unset($row);

if (isset($_GET['export']) && isset($data[$_GET['export']]) && !in_array($_GET['export'], ['totals', 'school_options', 'sms_users'], true)) {
    $k = $_GET['export'];
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"mphuzisi-$k.csv\"");
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v;   // stop spreadsheet formula injection
    if ($data[$k]) {
        fputcsv($f, array_keys($data[$k][0]));
        foreach ($data[$k] as $r) fputcsv($f, array_map($safe, $r));
    }
    exit;
}

$data['totals'] = $data['totals'][0];
$data['sms_users'] = (int)$data['sms_users'][0]['users'];
out(['days' => $days] + $data);
