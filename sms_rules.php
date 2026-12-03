<?php
declare(strict_types=1);
require_once __DIR__ . '/school_names.php';
require_once __DIR__ . '/shift_rules.php';
// When may a learner use Mphuzitsi by SMS? All times are Malawi time (Africa/Blantyre).
//  - Weekends and school holidays: open all day (weekend_open to close_time).
//  - School days, normal school: open from weekday_open (14:00) to close_time (21:00).
//  - School days, double-shift school: Shift A (morning) learners are LOCKED between a_lock_start and a_lock_end,
//    Shift B (afternoon) learners between lock_start and lock_end. Open before and after (still never at night).
//  - Paused users (users.is_active = 0): always locked.

function sms_setting(string $k, string $def): string {
    static $c = null;
    if ($c === null) {
        $c = [];
        try { foreach (db()->query('SELECT k, v FROM sms_settings') as $r) $c[$r['k']] = $r['v']; } catch (Throwable $e) { /* table not created yet */ }
    }
    return $c[$k] ?? $def;
}

function sms_pretty(string $hm): string {
    return (new DateTimeImmutable('2000-01-01 ' . substr($hm, 0, 5)))->format('g:ia');
}

function sms_class_key(string $c): string {
    return preg_replace('/\s+/', '', mb_strtolower($c));
}

// Look a school up by name first, so "kafukule cdss" and "Kafukule CDSS" are the same school.
function sms_find_school(string $name): ?array {
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    if ($name === '') return null;
    return school_lookup($name, '');          // same school however it was spelt (see school_names.php)
}

function sms_is_holiday(DateTimeImmutable $now): bool {
    static $cache = [];
    $d = $now->format('Y-m-d');
    if (!isset($cache[$d])) {
        try {
            $st = db()->prepare('SELECT COUNT(*) FROM sms_holidays WHERE ? BETWEEN start_date AND end_date');
            $st->execute([$d]);
            $cache[$d] = (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) { $cache[$d] = false; }
    }
    return $cache[$d];
}

// null = the learner may use SMS now; otherwise the text to send back.
function sms_lock_message(array $u, ?DateTimeImmutable $now = null): ?string {
    $now = $now ?? new DateTimeImmutable('now', new DateTimeZone('Africa/Blantyre'));
    $hm = $now->format('H:i');
    $first = sms_setting('weekend_open', '06:00');
    $close = sms_setting('close_time', '21:00');
    if ($hm < $first || $hm >= $close) {
        return 'Mphuzitsi is resting now. I am open every day from ' . sms_pretty($first) . ' to ' . sms_pretty($close) . '. Zikomo!';
    }
    if ((int)$now->format('N') >= 6 || sms_is_holiday($now)) return null;   // weekend or school holiday

    $sid = (int)($u['school_id'] ?? 0);
    if ($sid > 0) {
        try {
            $rot = shift_ensure_columns() ? ', rotate_weekly, swapped, swap_week' : '';
            $st = db()->prepare('SELECT morning_classes, a_lock_start, a_lock_end, afternoon_classes, lock_start, lock_end' . $rot . ' FROM school_shifts WHERE school_id = ? AND is_active = 1');
            $st->execute([$sid]);
            if ($row = $st->fetch()) {
                $keys  = fn(string $v): array => array_values(array_filter(array_map('sms_class_key', explode(',', $v))));
                $mList = $keys((string)($row['morning_classes'] ?? ''));     // Shift A
                $bList = $keys((string)$row['afternoon_classes']);            // Shift B
                $sh    = (string)($u['shift'] ?? '');                         // the learner's own answer wins
                if ($sh === '') {                                             // blank = use the class lists
                    $ck = sms_class_key((string)($u['class_level'] ?? ''));
                    if (!$mList && !$bList)            $sh = 'afternoon';     // old rows with no classes = whole school on Shift B
                    elseif (in_array($ck, $mList, true)) $sh = 'morning';
                    elseif (in_array($ck, $bList, true)) $sh = 'afternoon';
                }
                // Shift A = morning, Shift B = afternoon. Locked only while that shift is in class; open before and after.
                // The learner's group (A/B) learns in the morning or afternoon slot depending on this week's rotation.
                $slot = ($sh === '') ? '' : shift_slot($sh, shift_swapped($row, $now));
                if ($slot === 'morning' && $mList) { $a = substr((string)$row['a_lock_start'], 0, 5); $b = substr((string)$row['a_lock_end'], 0, 5); $name = 'morning'; }
                elseif ($slot === 'afternoon')    { $a = substr((string)$row['lock_start'], 0, 5);   $b = substr((string)$row['lock_end'], 0, 5);   $name = 'afternoon'; }
                if (isset($a, $b)) {
                    return ($hm >= $a && $hm < $b)
                        ? 'Mphuzitsi is locked while your ' . $name . ' shift is in class. I open again at ' . sms_pretty($b) . '. Keep learning!'
                        : null;
                }
            }
        } catch (Throwable $e) { error_log('sms shift: ' . $e->getMessage()); }
    }
    $open = sms_setting('weekday_open', '14:00');
    return $hm < $open
        ? 'Mphuzitsi opens at ' . sms_pretty($open) . ' on school days and all day on weekends. Please focus in class now. Zikomo!'
        : null;
}

// Pause + time rules in one call. null = allowed.
function sms_gate(array $u): ?string {
    if ((int)($u['is_active'] ?? 1) === 0) return 'Your Mphuzitsi access is paused. Please ask your teacher or head teacher.';
    return sms_lock_message($u);
}

// Send a "closed" notice, but only once every 3 hours per phone (saves your SMS bill).
function sms_notify_once(string $phone, string $msg): void {
    $st = db()->prepare("SELECT COUNT(*) FROM sms_log WHERE direction='out' AND phone=? AND message=? AND created_at >= NOW() - INTERVAL 3 HOUR");
    $st->execute([$phone, mb_substr(sms_ascii($msg), 0, 1000)]);
    if ((int)$st->fetchColumn() === 0) sms_send($phone, $msg);
}
