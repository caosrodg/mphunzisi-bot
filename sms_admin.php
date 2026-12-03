<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/sms_rules.php';

$action = (string)($_GET['action'] ?? '');

// ---------------------------------------------------------------- page (HTML) for admins only
if ($action === '') {
    if (($_SESSION['role'] ?? '') !== 'admin') { header('Location: index.php'); exit; }
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/sms_admin.html');
    exit;
}

// ---------------------------------------------------------------- JSON API
$admin = require_admin();
csrf_guard();
$b = $_SERVER['REQUEST_METHOD'] === 'POST' ? body() : [];
$hm = fn($v) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v) ? (string)$v : null;
$ymd = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : null;

// "form 2,Form 1" -> "Form 1, Form 2"  (only Form 1-4 are accepted)
$norm = function ($s): string {
    preg_match_all('/form\s*([1-4])/i', (string)$s, $m);
    $n = array_values(array_unique($m[1])); sort($n);
    return implode(', ', array_map(fn($x) => "Form $x", $n));
};

switch ($action) {
    case 'users': {
        $q = trim((string)($_GET['q'] ?? '')); $f = (string)($_GET['f'] ?? 'all'); $page = max(1, (int)($_GET['page'] ?? 1));
        $w = ['1=1']; $p = [];
        if ($q !== '') { $w[] = '(u.full_name LIKE ? OR u.phone LIKE ? OR s.name LIKE ?)'; $l = "%$q%"; array_push($p, $l, $l, $l); }
        if ($f === 'active') $w[] = 'u.is_active = 1';
        if ($f === 'paused') $w[] = 'u.is_active = 0';
        if ($f === 'incomplete') $w[] = "(u.role <> 'admin' AND (u.school_id IS NULL OR COALESCE(u.district,'') = '' OR COALESCE(u.class_level,'') = '' OR (u.shift = '' AND u.school_id IN (SELECT school_id FROM school_shifts WHERE is_active = 1 AND morning_classes <> '' AND afternoon_classes <> ''))))";
        $from = 'FROM users u LEFT JOIN schools s ON s.id = u.school_id WHERE ' . implode(' AND ', $w);
        $c = db()->prepare("SELECT COUNT(*) $from"); $c->execute($p);
        $off = ($page - 1) * 25;
        $st = db()->prepare("SELECT u.id, u.full_name, u.phone, u.username, u.role, u.school_id, s.name AS school, u.district, u.class_level, u.language, u.gender, u.shift, u.is_active, u.channel, u.last_seen $from ORDER BY u.id DESC LIMIT 25 OFFSET $off");
        $st->execute($p);
        $rows = $st->fetchAll();
        foreach ($rows as &$r) {
            $r['locked'] = $r['phone'] ? (sms_gate($r) !== null) : false;
            $m = [];                                   // what is still missing from this person's registration
            if ($r['role'] !== 'admin') {
                if (!(int)$r['school_id']) $m[] = 'school';
                if (trim((string)$r['district']) === '') $m[] = 'district';
                if (trim((string)$r['class_level']) === '') $m[] = 'class';
                if ((int)$r['school_id'] && school_has_shift((int)$r['school_id']) && trim((string)$r['shift']) === '') $m[] = 'shift';
            }
            $r['missing'] = $m;
        }
        unset($r);
        out(['rows' => $rows, 'total' => (int)$c->fetchColumn(), 'page' => $page]);
    }
    case 'user_update': {
        $id = (int)($b['id'] ?? 0);
        $name = mb_substr(trim((string)($b['full_name'] ?? '')), 0, 100);
        $school = trim((string)($b['school'] ?? '')); $district = district_canonical(mb_substr(trim((string)($b['district'] ?? '')), 0, 60));
        $class = mb_substr(trim((string)($b['class_level'] ?? '')), 0, 30);
        $lang = in_array($b['language'] ?? '', ['auto', 'en', 'ny'], true) ? $b['language'] : 'auto';
        $gender = in_array($b['gender'] ?? '', ['f', 'm'], true) ? $b['gender'] : '';
        $shift = ['A' => 'morning', 'B' => 'afternoon'][$b['shift'] ?? ''] ?? '';
        if ($id < 1 || $name === '') out(['error' => 'Name is required.'], 422);
        $sid = null;
        if ($school !== '') { $sch = sms_find_school($school); $sid = $sch ? (int)$sch['id'] : find_or_create_school($school, $district); if ($sch && $district === '') $district = (string)$sch['district']; }
        if (!$sid || !school_has_shift((int)$sid)) $shift = '';        // only a registered shift school has shifts
        db()->prepare('UPDATE users SET full_name=?, school_id=?, district=?, class_level=?, language=?, gender=?, shift=? WHERE id=?')->execute([$name, $sid, $district, $class, $lang, $gender, $shift, $id]);
        if ($sid && $district !== '') {            // fill the school's own missing district too
            try { db()->prepare("UPDATE schools SET district = ? WHERE id = ? AND (district IS NULL OR district = '')")->execute([$district, $sid]); } catch (Throwable $e) {}
        }
        out(['ok' => true]);
    }
    case 'school_shift': {   // is the school typed in the Edit dialog a registered shift school?
        $sch = sms_find_school(trim((string)($_GET['q'] ?? '')));
        out(['shift' => $sch ? shift_options((int)$sch['id']) : null]);
    }
    case 'user_toggle': {
        $id = (int)($b['id'] ?? 0);
        $r = db()->prepare("UPDATE users SET is_active = ? WHERE id = ? AND role <> 'admin'");
        $r->execute([!empty($b['active']) ? 1 : 0, $id]);
        out(['ok' => true]);
    }
    case 'user_delete': {
        $id = (int)($b['id'] ?? 0);
        $st = db()->prepare("SELECT phone FROM users WHERE id = ? AND role <> 'admin'"); $st->execute([$id]);
        $u = $st->fetch();
        if (!$u) out(['error' => 'User not found, or an admin (admins cannot be deleted here).'], 404);
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);          // past questions stay, anonymised
        if ($u['phone']) {
            db()->prepare('DELETE FROM sms_log WHERE phone = ?')->execute([$u['phone']]);
            try { db()->prepare('DELETE FROM sms_state WHERE phone = ?')->execute([$u['phone']]); } catch (Throwable $e) {}
        }
        out(['ok' => true]);
    }
    case 'schools': {
        $st = db()->prepare('SELECT id, name, district FROM schools WHERE name LIKE ? ORDER BY name LIMIT 20');
        $st->execute(['%' . trim((string)($_GET['q'] ?? '')) . '%']);
        out(['rows' => $st->fetchAll()]);
    }

    // ------------------------------------------------ SHIFTS (A = morning, B = afternoon)
    case 'shifts': {
        $rot = shift_ensure_columns() ? ', h.rotate_weekly, h.swapped, h.swap_week' : ', 0 AS rotate_weekly, 0 AS swapped, NULL AS swap_week';
        $rows = db()->query('SELECT h.id, h.school_id, s.name, s.district,
                h.morning_classes, SUBSTR(h.a_lock_start,1,5) a_lock_start, SUBSTR(h.a_lock_end,1,5) a_lock_end,
                h.afternoon_classes, SUBSTR(h.lock_start,1,5) lock_start, SUBSTR(h.lock_end,1,5) lock_end, h.is_active' . $rot . '
                FROM school_shifts h JOIN schools s ON s.id = h.school_id ORDER BY s.name')->fetchAll();
        foreach ($rows as &$r) $r['swapped_now'] = shift_swapped($r) ? 1 : 0;   // is the school swapped THIS week?
        unset($r);
        out(['rows' => $rows]);
    }

    case 'shift_save': {
        $name = trim((string)($b['school'] ?? ''));
        $aC = $norm($b['a_classes'] ?? ''); $bC = $norm($b['classes'] ?? '');
        $as = $hm($b['a_start'] ?? '06:30'); $ae = $hm($b['a_end'] ?? '12:00');
        $bs = $hm($b['lock_start'] ?? '12:00'); $be = $hm($b['lock_end'] ?? '18:00');
        if ($name === '') out(['error' => 'Enter the school name.'], 422);
        if ($aC === '' && $bC === '') out(['error' => 'Pick at least one class for Shift A or Shift B.'], 422);
        if (array_intersect(explode(', ', $aC), explode(', ', $bC)) && $aC !== '' && $bC !== '') out(['error' => 'A class cannot be in both shifts.'], 422);
        if (!$as || !$ae || !$bs || !$be) out(['error' => 'Enter valid lock times.'], 422);
        if ($aC !== '' && $as >= $ae) out(['error' => 'Shift A must start before it ends.'], 422);
        if ($bC !== '' && $bs >= $be) out(['error' => 'Shift B must start before it ends.'], 422);
        $sch = sms_find_school($name); $sid = $sch ? (int)$sch['id'] : find_or_create_school($name, '');
        db()->prepare('INSERT INTO school_shifts (school_id, morning_classes, a_lock_start, a_lock_end, afternoon_classes, lock_start, lock_end, is_active)
                       VALUES (?,?,?,?,?,?,?,1)
                       ON DUPLICATE KEY UPDATE morning_classes=VALUES(morning_classes), a_lock_start=VALUES(a_lock_start), a_lock_end=VALUES(a_lock_end),
                         afternoon_classes=VALUES(afternoon_classes), lock_start=VALUES(lock_start), lock_end=VALUES(lock_end), is_active=1')
            ->execute([$sid, $aC, $as . ':00', $ae . ':00', $bC, $bs . ':00', $be . ':00']);
        if (shift_ensure_columns()) {          // which group is in the morning THIS week, and does it swap every week?
            db()->prepare('UPDATE school_shifts SET rotate_weekly = ?, swapped = ?, swap_week = ? WHERE school_id = ?')
                ->execute([!empty($b['rotate']) ? 1 : 0, (($b['this_week'] ?? 'morning') === 'afternoon') ? 1 : 0, shift_monday()->format('Y-m-d'), $sid]);
        }
        out(['ok' => true]);
    }
    case 'shift_bulk': {   // School | A: Form 1, Form 2 | B: Form 3, Form 4     (a plain "| Form 3, Form 4" counts as Shift B)
        $n = 0;
        $ins = db()->prepare('INSERT INTO school_shifts (school_id, morning_classes, afternoon_classes) VALUES (?,?,?)
                              ON DUPLICATE KEY UPDATE morning_classes=VALUES(morning_classes), afternoon_classes=VALUES(afternoon_classes), is_active=1');
        foreach (preg_split('/\R/', (string)($b['text'] ?? '')) as $line) {
            $parts = array_map('trim', explode('|', $line));
            if ($parts[0] === '') continue;
            $a = $bb = '';
            foreach (array_slice($parts, 1) as $p) {
                if (preg_match('/^A\s*:(.*)$/i', $p, $m)) $a = $norm($m[1]);
                elseif (preg_match('/^B\s*:(.*)$/i', $p, $m)) $bb = $norm($m[1]);
                else $bb = $norm($p);
            }
            $sch = sms_find_school($parts[0]); $sid = $sch ? (int)$sch['id'] : find_or_create_school($parts[0], '');
            if ($sid) { $ins->execute([$sid, $a, $bb]); $n++; }
        }
        out(['ok' => true, 'count' => $n]);
    }
    case 'shift_swap': {   // abrupt change: swap Shift A and Shift B for this week, right now
        if (!shift_ensure_columns()) out(['error' => 'Could not add the rotation columns. Run add_shift_rotation.sql in phpMyAdmin.'], 500);
        $st = db()->prepare('SELECT morning_classes, afternoon_classes, rotate_weekly, swapped, swap_week FROM school_shifts WHERE id = ?');
        $st->execute([(int)($b['id'] ?? 0)]); $r = $st->fetch();
        if (!$r) out(['error' => 'School not found.'], 404);
        if (trim((string)$r['morning_classes']) === '' || trim((string)$r['afternoon_classes']) === '') out(['error' => 'Both Shift A and Shift B need classes before they can swap.'], 422);
        $now = shift_swapped($r) ? 0 : 1;
        db()->prepare('UPDATE school_shifts SET swapped = ?, swap_week = ? WHERE id = ?')->execute([$now, shift_monday()->format('Y-m-d'), (int)($b['id'] ?? 0)]);
        out(['ok' => true, 'swapped_now' => $now]);
    }
    case 'shift_toggle': db()->prepare('UPDATE school_shifts SET is_active = ? WHERE id = ?')->execute([!empty($b['active']) ? 1 : 0, (int)($b['id'] ?? 0)]); out(['ok' => true]);
    case 'shift_delete': db()->prepare('DELETE FROM school_shifts WHERE id = ?')->execute([(int)($b['id'] ?? 0)]); out(['ok' => true]);


    // ------------------------------------------------ ADMINISTRATORS (only an admin can create or remove one)
    case 'admin_list':
        out(['me' => (int)$admin['id'], 'rows' => db()->query("SELECT id, username, full_name, last_seen, is_active FROM users WHERE role = 'admin' ORDER BY id")->fetchAll()]);
    case 'admin_create': {
        $un = strtolower(trim((string)($b['username'] ?? ''))); $pw = (string)($b['password'] ?? '');
        $nm = mb_substr(trim((string)($b['full_name'] ?? '')), 0, 100);
        if (!preg_match('/^[a-z0-9_.]{3,30}$/', $un)) out(['error' => 'Username must be 3-30 letters, numbers, dot or underscore.'], 422);
        if (strlen($pw) < 8) out(['error' => 'An administrator password needs at least 8 characters.'], 422);
        if ($nm === '') out(['error' => 'Enter the administrator\'s full name.'], 422);
        try {
            db()->prepare("INSERT INTO users (username, password_hash, full_name, role, channel, consent_at, last_seen) VALUES (?,?,?,'admin','web',NOW(),NULL)")
                ->execute([$un, password_hash($pw, PASSWORD_DEFAULT), $nm]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') out(['error' => 'That username is taken.'], 409);
            throw $e;
        }
        out(['ok' => true]);
    }
    case 'admin_set_role': {   // promote a web user to admin, or take admin rights away
        $id = (int)($b['id'] ?? 0); $role = ($b['role'] ?? '') === 'admin' ? 'admin' : 'teacher';
        if ($id === (int)$admin['id']) out(['error' => 'You cannot change your own role.'], 422);
        $st = db()->prepare('SELECT username, password_hash, role FROM users WHERE id = ?'); $st->execute([$id]);
        $u = $st->fetch();
        if (!$u) out(['error' => 'User not found.'], 404);
        if ($role === 'admin' && (!$u['username'] || !$u['password_hash'])) out(['error' => 'This person has no web login. Create a new administrator instead.'], 422);
        if ($role === 'teacher' && $u['role'] === 'admin' && (int)db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() < 2) out(['error' => 'There must be at least one administrator.'], 422);
        db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
        out(['ok' => true]);
    }

    // ------------------------------------------------ HOURS & HOLIDAYS
    case 'settings':
        out(['weekday_open' => sms_setting('weekday_open', '14:00'), 'weekend_open' => sms_setting('weekend_open', '06:00'), 'close_time' => sms_setting('close_time', '21:00'),
             'holidays' => db()->query('SELECT id, label, start_date, end_date FROM sms_holidays ORDER BY start_date DESC LIMIT 50')->fetchAll()]);
    case 'settings_save': {
        $ins = db()->prepare('INSERT INTO sms_settings (k, v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
        foreach (['weekday_open', 'weekend_open', 'close_time'] as $k) { $v = $hm($b[$k] ?? ''); if (!$v) out(['error' => "Invalid time for $k."], 422); $ins->execute([$k, $v]); }
        out(['ok' => true]);
    }
    case 'holiday_add': {
        $s = $ymd($b['start'] ?? ''); $e = $ymd($b['end'] ?? ''); $l = mb_substr(trim((string)($b['label'] ?? '')), 0, 80);
        if (!$s || !$e || $s > $e || $l === '') out(['error' => 'Enter a label and a valid start and end date.'], 422);
        db()->prepare('INSERT INTO sms_holidays (label, start_date, end_date) VALUES (?,?,?)')->execute([$l, $s, $e]);
        out(['ok' => true]);
    }
    case 'holiday_delete': db()->prepare('DELETE FROM sms_holidays WHERE id = ?')->execute([(int)($b['id'] ?? 0)]); out(['ok' => true]);
}
out(['error' => 'Unknown action.'], 400);
