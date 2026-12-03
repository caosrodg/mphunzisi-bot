<?php
declare(strict_types=1);
/**
 * One-time cleanup: merge duplicate schools into one clean record each.
 * In the browser, while logged in as an admin:
 *    school_clean.php            dry run, only prints the plan
 *    school_clean.php?apply=1    does it (BACK UP THE DATABASE FIRST)
 * Or in a terminal:  php school_clean.php   /   php school_clean.php --apply
 * Delete this file when you are done.
 */
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';          // also loads school_names.php
header('Content-Type: text/plain; charset=utf-8');

$cli = PHP_SAPI === 'cli';
if (!$cli && ($_SESSION['role'] ?? '') !== 'admin') { http_response_code(403); exit('Forbidden. Log in as an admin first, then open this page again.'); }
$apply = $cli ? in_array('--apply', $argv, true) : !empty($_GET['apply']);
$pdo   = db();
$rows  = $pdo->query('SELECT id, name, district FROM schools ORDER BY id')->fetchAll();
// every table that points at a school (users, queries, quiz answers, school_shifts ...)
$refs  = $pdo->query("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'school_id' AND TABLE_NAME <> 'schools'")
             ->fetchAll(PDO::FETCH_COLUMN);

// YOUR DECISIONS: learners who typed their own name in the school box, and typos. Format: duplicate id => id to merge into.
// Check each one in the dry run first, and delete any line you do not agree with.
$alias = [3 => 1, 5 => 1, 7 => 1, 9 => 1, 12 => 1, 16 => 1, 18 => 1];

$byId = []; foreach ($rows as $r) $byId[(int)$r['id']] = $r;
$groups = []; $review = [];
foreach ($rows as $r) {
    if (isset($alias[(int)$r['id']], $byId[$alias[(int)$r['id']]])) {      // treat as the target school
        $t = $byId[$alias[(int)$r['id']]]; $r['orig'] = $r['name']; $r['name'] = $t['name']; $r['district'] = $t['district'];
    }
    $core = school_core($r['name']);
    if ($core === '') { $review[] = "No school name found: #{$r['id']} \"{$r['name']}\""; continue; }
    $groups[mb_strtolower($core) . '|' . school_family($r['name'])][] = $r + ['core' => $core, 'type' => school_type($r['name'])];
}

foreach ($groups as $g) {
    $districts = array_unique(array_filter(array_map(fn($x) => district_key((string)$x['district']), $g)));
    $types     = array_unique(array_filter(array_map(fn($x) => $x['type'] !== 'SS' ? $x['type'] : null, $g)));
    if (count($districts) > 1 || count($types) > 1) {
        $review[] = 'Check by hand (different districts or types): ' . implode(' | ', array_map(fn($x) => "#{$x['id']} {$x['name']} [{$x['district']}]", $g));
        continue;
    }
    usort($g, fn($a, $b) => (school_rank($b['name']) <=> school_rank($a['name'])) ?: ($a['id'] <=> $b['id']));
    $keep  = $g[0];
    $final = school_canonical($keep['name']);
    $dups  = array_slice($g, 1);
    $district = trim((string)$keep['district']);
    foreach ($dups as $d) if ($district === '' && trim((string)$d['district']) !== '') $district = trim((string)$d['district']);
    $district = district_canonical($district);
    if (!$dups && $keep['name'] === $final) continue;

    echo "KEEP  #{$keep['id']} -> \"$final\"" . ($district !== '' ? " ($district)" : '') . "\n";
    foreach ($dups as $d) echo "   merge #{$d['id']} \"" . ($d['orig'] ?? $d['name']) . "\"\n";
    if (!$apply) continue;

    try {
        $pdo->beginTransaction();
        foreach ($dups as $d) {
            foreach ($refs as $t) {
                $pdo->prepare("UPDATE IGNORE `$t` SET school_id = ? WHERE school_id = ?")->execute([$keep['id'], $d['id']]);
            }
            $pdo->prepare('DELETE FROM schools WHERE id = ?')->execute([$d['id']]);
        }
        $pdo->prepare('UPDATE schools SET name = ?, district = ? WHERE id = ?')->execute([mb_substr($final, 0, 150), $district, $keep['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo "   FAILED, rolled back: {$e->getMessage()}\n";
    }
}

// Districts: "Mzimba North" -> "Mzimba" everywhere a district is stored (only values that match the official list)
foreach ($pdo->query("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'district'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    foreach ($pdo->query("SELECT DISTINCT district FROM `$t` WHERE district <> ''")->fetchAll(PDO::FETCH_COLUMN) as $old) {
        $new = district_canonical((string)$old);
        if ($new === $old || !in_array($new, malawi_districts(), true)) continue;
        echo "DISTRICT in $t: \"$old\" -> \"$new\"\n";
        if (!$apply) continue;
        try { $pdo->prepare("UPDATE IGNORE `$t` SET district = ? WHERE district = ?")->execute([$new, $old]); }
        catch (Throwable $e) { echo "   FAILED: {$e->getMessage()}\n"; }
    }
}

// Probable matches the rules cannot be sure about: typos, or a learner's name typed in the school box
$keys = array_keys($groups);
foreach ($keys as $a) foreach ($keys as $b) {
    if ($a === $b) continue;
    [$ca, $fa] = explode('|', $a); [$cb, $fb] = explode('|', $b);
    if ($fa !== $fb) continue;
    $near   = mb_strlen($ca) >= 5 && mb_strlen($cb) >= 5 && levenshtein($ca, $cb) <= 1 && $ca < $cb;
    $inside = strpos($cb, ' ') === false && in_array($cb, explode(' ', $ca), true);
    if ($near || $inside) $review[] = "Maybe the same school: \"{$groups[$a][0]['name']}\" and \"{$groups[$b][0]['name']}\"";
}

echo "\n" . ($apply ? "Applied.\n" : "Dry run only. Add --apply (or &apply=1 in the browser) to do it.\n");
if ($review) echo "\nNeeds a human decision (merge these in phpMyAdmin or ask me for a merge screen):\n - " . implode("\n - ", array_unique($review)) . "\n";
