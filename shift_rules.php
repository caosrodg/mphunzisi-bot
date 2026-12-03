<?php
declare(strict_types=1);
/**
 * Double-shift rotation.
 *   Learners belong to a GROUP: Shift A (users.shift = 'morning') or Shift B (users.shift = 'afternoon').
 *   The school decides which group learns in the MORNING and which in the AFTERNOON this week.
 *   school_shifts.swapped = 1 means "this week the groups are swapped" (A in the afternoon, B in the morning).
 *   school_shifts.rotate_weekly = 1 flips that automatically every Monday (no cron needed).
 *   The admin can also press "Swap now" for an abrupt change.
 */

function shift_tz(): DateTimeZone { return new DateTimeZone('Africa/Blantyre'); }

/** Adds users.shift and the rotation columns if they are missing. Returns true when rotation is ready. */
function shift_ensure_columns(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $has = fn(string $t, string $c): bool => (int)db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' AND COLUMN_NAME = '$c'")->fetchColumn() > 0;
    try {
        if (!$has('users', 'shift')) db()->exec("ALTER TABLE users ADD COLUMN shift VARCHAR(10) NOT NULL DEFAULT '' AFTER class_level");
        if ($has('school_shifts', 'school_id') && !$has('school_shifts', 'rotate_weekly')) {
            db()->exec('ALTER TABLE school_shifts ADD COLUMN rotate_weekly TINYINT(1) NOT NULL DEFAULT 0,
                                                  ADD COLUMN swapped TINYINT(1) NOT NULL DEFAULT 0,
                                                  ADD COLUMN swap_week DATE NULL');
        }
        return $ok = $has('school_shifts', 'rotate_weekly');
    } catch (Throwable $e) { error_log('shift columns: ' . $e->getMessage()); return $ok = false; }
}

/** Monday 00:00 of the week that $now falls in (Malawi time). */
function shift_monday(?DateTimeImmutable $now = null): DateTimeImmutable {
    $now = $now ?? new DateTimeImmutable('now', shift_tz());
    return $now->setTime(0, 0)->modify('-' . ((int)$now->format('N') - 1) . ' days');
}

/** Are Shift A and Shift B swapped THIS week? Only schools with classes in both shifts can swap. */
function shift_swapped(array $row, ?DateTimeImmutable $now = null): bool {
    if (trim((string)($row['morning_classes'] ?? '')) === '' || trim((string)($row['afternoon_classes'] ?? '')) === '') return false;
    $sw = (int)($row['swapped'] ?? 0) === 1;
    $anchor = (string)($row['swap_week'] ?? '');
    if ((int)($row['rotate_weekly'] ?? 0) === 1 && $anchor !== '') {
        $weeks = intdiv((int)(new DateTimeImmutable($anchor, shift_tz()))->diff(shift_monday($now))->days, 7);
        if ($weeks % 2 === 1) $sw = !$sw;
    }
    return $sw;
}

/** The time slot a group learns in: 'morning' or 'afternoon'. Swapping is its own inverse, so this also maps slot -> group. */
function shift_slot(string $group, bool $swapped): string {
    return $swapped ? ($group === 'morning' ? 'afternoon' : 'morning') : $group;
}

function shift_row(int $sid): ?array {
    try {
        $rot = shift_ensure_columns() ? ', rotate_weekly, swapped, swap_week' : '';
        $st = db()->prepare('SELECT morning_classes, afternoon_classes' . $rot . ' FROM school_shifts WHERE school_id = ? AND is_active = 1');
        $st->execute([$sid]);
        return $st->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}

/** The group ('morning' = Shift A, 'afternoon' = Shift B) that is learning in $slot this week. */
function shift_group_for_slot(int $sid, string $slot): string {
    $row = shift_row($sid);
    return shift_slot($slot, $row ? shift_swapped($row) : false);
}

/** null = this school does not ask for a shift. Otherwise what to show the learner. */
function shift_options(int $sid): ?array {
    $row = shift_row($sid);
    if (!$row) return null;
    $a = trim((string)$row['morning_classes']); $b = trim((string)$row['afternoon_classes']);
    if ($a === '' || $b === '') return null;           // one shift only: nothing to choose
    return ['a' => $a, 'b' => $b, 'note' => shift_swapped($row)
        ? 'This week Shift B is in the morning and Shift A in the afternoon'
        : 'This week Shift A is in the morning and Shift B in the afternoon'];
}
