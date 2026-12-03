<?php
declare(strict_types=1);
/**
 * One clean name per school.  "Kafukule Community Day Secondary School (Mzimba North)" -> "Kafukule CDSS"
 *   BSS = boarding   PVT = private   CDSS = community / day / DEC   SS = any other secondary
 *   Primary schools keep "Primary" ("Kawale Primary"); academies and colleges keep the name as typed.
 * Used by lib.php (find_or_create_school) and sms_rules.php (sms_find_school), so every way of
 * registering (web, SMS, quiz, admin) ends on the same school record.
 */

function school_type(string $raw): string {
    $s = mb_strtolower($raw);
    if (preg_match('/\b(academy|college|institute|seminary|university)\b/u', $s)) return '';
    if (preg_match('/\b(primary|ps)\b/u', $s))        return 'PRIMARY';
    if (preg_match('/\b(boarding|bss)\b/u', $s))      return 'BSS';
    if (preg_match('/\b(private|pvt)\b/u', $s))       return 'PVT';
    if (preg_match('/\b(dec|community)\b|cdss/u', $s)) return 'CDSS';
    return 'SS';
}

/** Primary and secondary schools with the same name are different schools. */
function school_family(string $raw): string { return school_type($raw) === 'PRIMARY' ? 'P' : 'S'; }

/** The school's own name without type words or "(district)": "Kafukule". */
function school_core(string $raw): string {
    $s = mb_strtolower((string)preg_replace('/\([^)]*\)/u', ' ', $raw));
    $s = (string)preg_replace("/['’]/u", '', $s);                // St Mary's -> st marys
    $s = (string)preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $s);
    $drop = ['secondary','school','sch','community','day','boarding','private','dec','cdss','bss','pvt','ss','csss',
             'primary','ps','district','education','centre','center'];
    $out = [];
    foreach (preg_split('/\s+/u', trim($s)) as $w) {
        if ($w === '' || in_array($w, $drop, true) || preg_match('/cdss$/', $w)) continue;
        $out[] = $w;
    }
    return mb_convert_case(implode(' ', $out), MB_CASE_TITLE);
}

/** The name to store. */
function school_canonical(string $raw): string {
    $raw  = trim((string)preg_replace('/\s+/u', ' ', $raw));
    $core = school_core($raw);
    if ($core === '') return $raw;
    $t = school_type($raw);
    return $t === '' ? $core : ($t === 'PRIMARY' ? $core . ' Primary' : $core . ' ' . $t);
}

/** The 28 districts of Malawi. The single list for the whole app. */
function malawi_districts(): array {
    return ['Balaka','Blantyre','Chikwawa','Chiradzulu','Chitipa','Dedza','Dowa','Karonga','Kasungu','Likoma',
            'Lilongwe','Machinga','Mangochi','Mchinji','Mulanje','Mwanza','Mzimba','Neno','Nkhata Bay','Nkhotakota',
            'Nsanje','Ntcheu','Ntchisi','Phalombe','Rumphi','Salima','Thyolo','Zomba'];
}

/** lowercase, punctuation removed, "district" dropped: "Mzimba District" -> "mzimba" */
function district_simple(string $d): string {
    $d = mb_strtolower((string)preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $d));
    $w = array_filter(preg_split('/\s+/u', trim($d)), fn($x) => $x !== '' && $x !== 'district');
    return implode(' ', $w);
}

/** Official district name for whatever was typed; unknown text is returned unchanged.
 *  Edit $alias to change how councils and sub-areas are counted. */
function district_canonical(string $d): string {
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (malawi_districts() as $x) $map[district_simple($x)] = $x;
        $alias = ['mzimba north' => 'Mzimba', 'mzimba south' => 'Mzimba', 'mzuzu' => 'Mzimba', 'mzuzu city' => 'Mzimba',
                  'blantyre city' => 'Blantyre', 'lilongwe city' => 'Lilongwe', 'zomba city' => 'Zomba',
                  'nkhatabay' => 'Nkhata Bay', 'likoma island' => 'Likoma'];
        foreach ($alias as $k => $v) $map[$k] = $v;
    }
    return $map[district_simple($d)] ?? trim($d);
}

/** Comparison key: same district whatever the spelling. */
function district_key(string $d): string {
    $c = district_canonical($d);
    return in_array($c, malawi_districts(), true) ? mb_strtolower($c) : district_simple($d);
}

/** CDSS / BSS / PVT beat a plain SS, because a plain "secondary" tells us less. */
function school_rank(string $raw): int { return school_type($raw) === 'SS' ? 1 : 2; }

/** Find the existing record for a typed name, whatever way it was spelt. Same name in another district = another school. */
function school_lookup(string $name, string $district = ''): ?array {
    $core = mb_strtolower(school_core($name));
    if ($core === '') return null;
    $fam = school_family($name);
    $words = explode(' ', $core);
    usort($words, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $st = db()->prepare('SELECT id, name, district FROM schools WHERE name LIKE ? ORDER BY id LIMIT 300');
    $st->execute(['%' . addcslashes($words[0], '%_\\') . '%']);
    $d = district_key($district);
    $best = null;
    foreach ($st->fetchAll() as $r) {
        if (mb_strtolower(school_core($r['name'])) !== $core || school_family($r['name']) !== $fam) continue;
        $rd = district_key((string)$r['district']);
        if ($d !== '' && $rd !== '' && $rd !== $d) continue;
        if ($best === null || ($d !== '' && $rd === $d && district_key((string)$best['district']) !== $d)) $best = $r;
    }
    return $best;
}
