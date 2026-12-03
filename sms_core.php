<?php
declare(strict_types=1);
require_once __DIR__ . '/school_names.php';
// Provider-independent SMS logic: store, answer with AI, reply, remember.
// Used by sms.php (Africa's Talking) and sms_gateway.php (your own Android phone).
require_once __DIR__ . '/quiz_core.php';   // the quiz game: registration, questions, levels, reports
require_once __DIR__ . '/trutrek_core.php'; // Tru-Treck story game by SMS
require_once __DIR__ . '/sms_rules.php';   // opening hours, double-shift lock, paused users

const REG_HELP = 'To register send: REG Your name, School, District, Class (e.g. REG Grace Banda, Kawale Primary, Lilongwe, Std 5). Ask a parent or teacher first. By registering you agree we keep your number, school and questions to help learners better. Send STOP to delete your data.';
const MORE_PROMPT = 'Please explain that again in a bit more detail, with a simple Malawian example.';

// ---------- Bilingual welcome (fits in ONE SMS) ----------
const REG_WELCOME = "WELCOME/TAKULANDILANI/TAMUPOKELANI to Mphuzisi! What is your full name? / Dzina lanu lonse ndani? Eg: Grace Banda";
const REG_WELCOME_SHORT = "TAKULANDILANI/WELCOME! ";

const REG_DISTRICTS = ['Lilongwe','Blantyre','Mzuzu','Zomba','Kasungu','Mangochi','Salima','Dedza','Ntcheu','Mchinji','Dowa','Ntchisi','Nkhotakota','Nkhata Bay','Rumphi','Karonga','Chitipa','Mzimba','Likoma','Machinga','Balaka','Chiradzulu','Thyolo','Mulanje','Phalombe','Chikwawa','Nsanje','Mwanza','Neno'];
const REG_FILLER = ['a','an','the','student','pupil','learner','at','from','in','of','is','am','and','my','name','i','im','good','morning','afternoon','evening','please','school','ku','pa','ndine','learning','studying','study'];
const REG_NOT_NAMES = ['hi','hello','hie','hey','moni','menu','start','play','quiz','help','stop','score','more','exit','reg','register','yes','no','ok','okay','skip','chichewa','english','auto','fine','well','good','here','sorry','sure','ready','thanks','thank'];

function sms_receive(string $phone, string $text, string $providerId): void {
    if ($phone === '' || $text === '') { echo 'OK'; return; }

    // 1. STORE every incoming message (a repeated delivery of the same message id is ignored).
    $ins = db()->prepare("INSERT IGNORE INTO sms_log (direction, phone, message, provider_id) VALUES ('in', ?, ?, ?)");
    $ins->execute([$phone, mb_substr($text, 0, 1000), $providerId !== '' ? $providerId : null]);
    if ($ins->rowCount() === 0) { echo 'OK'; return; }

    // 2. Tell the sender "received" straight away, then do the slow work (search + AI + reply).
    ignore_user_abort(true);
    set_time_limit(90);
    while (ob_get_level() > 0) ob_end_clean();   // drop stray output so Content-Length is exact
    header('Content-Length: 2');
    header('Connection: close');
    echo 'OK';
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

    if (sms_throttled($phone)) return;   // too many messages in a short time
    try {
        handle_sms($phone, $text);
    } catch (Throwable $e) {
        error_log('sms: ' . $e->getMessage());
        try { sms_send($phone, 'Sorry, something went wrong. Please try again in a minute.'); } catch (Throwable $e2) { error_log('sms reply: ' . $e2->getMessage()); }
    }
}

function handle_sms(string $phone, string $text): void {
    $st = db()->prepare('SELECT id, full_name, school_id, district, class_level, shift, language, gender, last_seen, is_active FROM users WHERE phone = ?');
    $st->execute([$phone]);
    $u = $st->fetch();
    $cmd = strtoupper(trim($text));

    if ($cmd === 'STOP') {                                   // delete my data
        if ($u) db()->prepare('DELETE FROM users WHERE id = ?')->execute([$u['id']]);   // past questions stay, anonymised
        db()->prepare('DELETE FROM sms_log WHERE phone = ?')->execute([$phone]);
        qstate_clear($phone);
        sms_send($phone, 'Your details and messages have been deleted. Send REG any time to register again.', false);
        return;
    }

    if ($u && preg_match('/^SHIFT\s*([AB])$/i', trim($text), $sm)) {       // a learner changes their own shift
        if (!school_has_shift((int)($u['school_id'] ?? 0))) { sms_send($phone, 'Your school does not use shifts, so there is nothing to change.'); return; }
        db()->prepare('UPDATE users SET shift = ? WHERE id = ?')->execute([strtoupper($sm[1]) === 'A' ? 'morning' : 'afternoon', $u['id']]);
        sms_send($phone, 'Shift updated: Shift ' . strtoupper($sm[1]) . '. / Gulu lasinthidwa.');
        return;
    }

    if (preg_match('/^REG(?:ISTER)?\b/i', $text)) {          // REG in any format
        reg_flow($phone, $text, $u ?: null);
        return;
    }

    // Not registered, details unfinished, or answering the girl/boy question: the registration flow takes it
    $qs = qstate_get($phone);
    if (!$u || reg_incomplete($u) || ($qs && $qs['step'] === 'gender')) {
        if (reg_flow($phone, $text, $u ?: null)) return;
    }

    // Strict rules: paused users, night, school hours and double-shift afternoon learners get one short notice and no AI answer.
    if (($closed = sms_gate($u)) !== null) { sms_notify_once($phone, $closed); return; }

    // Keep active sessions: Tru-Treck, main menu, ask-mode, games menu. Clear leftover sign-up only.
    $qsKeep = qstate_get($phone);
    $keepSteps = ['trek', 'menu', 'games', 'ask'];
    if (!$qsKeep || !in_array((string)($qsKeep['step'] ?? ''), $keepSteps, true)) {
        qstate_clear($phone);
    }
    // "Welcome back, Grace!" on the first message after a few hours away.
    $greeting = (empty($u['last_seen']) || strtotime((string)$u['last_seen']) < time() - 6 * 3600)
        ? 'Welcome back, ' . quiz_first_name((string)$u['full_name']) . '! ' : '';

    if ($cmd === 'HELP') {
        sms_send($phone, 'MENU: 1 Ask a question, 2 Play quiz, 3 Play games. EXIT = leave quiz/game. SCORE = quiz results. MORE = longer explanation. CHICHEWA / ENGLISH / AUTO = language. REG name, school, district, class = update details. SHIFT A or B = change shift. STOP = delete data.');
        return;
    }
    $langs = ['CHICHEWA' => ['ny', 'Chichewa'], 'ENGLISH' => ['en', 'English'], 'AUTO' => ['auto', 'the same language as your question']];
    if (isset($langs[$cmd])) {
        db()->prepare('UPDATE users SET language = ? WHERE id = ?')->execute([$langs[$cmd][0], $u['id']]);
        sms_send($phone, 'OK, I will answer in ' . $langs[$cmd][1] . '. Send CHICHEWA, ENGLISH or AUTO to change.');
        return;
    }

    // Main menu: HI / MENU / START (and after registration).
    if (preg_match('/^(hi|hello|hie|hey|moni|menu|start)\W*$/iu', $text)) {
        try { db()->prepare('DELETE FROM quiz_active WHERE user_id = ?')->execute([(int)$u['id']]); } catch (Throwable $e) {}
        // Leave trek only when they explicitly open the menu (not mid-trek number replies).
        trek_clear($phone);
        qstate_set($phone, 'menu', []);
        sms_send($phone, $greeting . sms_main_menu_text());
        db()->prepare('UPDATE users SET last_seen = NOW() WHERE id = ?')->execute([$u['id']]);
        return;
    }

    // TRU-TRECK story game — before menu digits so 1/2/3 inside a trek stay in the story.
    if (trek_route($phone, $u, $text, $cmd, $greeting)) {
        db()->prepare('UPDATE users SET last_seen = NOW() WHERE id = ?')->execute([$u['id']]);
        return;
    }

    // Main menu choice 1 / 2 / 3, or games submenu.
    if (sms_menu_route($phone, $u, $text, $cmd, $greeting)) {
        db()->prepare('UPDATE users SET last_seen = NOW() WHERE id = ?')->execute([$u['id']]);
        return;
    }

    // QUIZ GAME: subject choice, A/B/C answers, SCORE, PLAY.
    if (quiz_route($phone, $u, $text, $cmd, $greeting)) {
        db()->prepare('UPDATE users SET last_seen = NOW() WHERE id = ?')->execute([$u['id']]);
        return;
    }

    $history = sms_history((int)$u['id']);
    $isMore = ($cmd === 'MORE');
    if ($isMore) {
        if (!$history) { sms_send($phone, 'Ask me a question first, then send MORE for a longer explanation.'); return; }
        $ask = MORE_PROMPT;
    } else {
        $ask = $text;
    }

    if (over_limit((int)$u['id'])) { sms_send($phone, 'You have reached today\'s question limit. Please try again tomorrow.'); return; }

    // 3. AI ANSWER: books first, then the web; follow-ups use the last exchange.
    $res = answer_question($ask, $u, true, $history);
    $reply = $greeting . sms_clean($res['answer']);
    if ($res['books']) $reply .= ' (Book: ' . $res['books'][0]['title'] . ' p' . $res['books'][0]['page'] . ')';
    if (mb_strlen($reply) > 459) $reply = mb_substr($reply, 0, 456) . '...';        // 3 SMS parts at most
    if ($reply === '') $reply = 'Sorry, I could not find an answer. Please try asking in a different way.';

    // 4. STORE the question for the reports, remember it for follow-ups, and SEND the reply.
    if (!$isMore) log_query($u, 'sms', $text, $res, null, null);
    sms_remember((int)$u['id'], $isMore ? $history['q'] : $text, $res['answer']);
    db()->prepare('UPDATE users SET last_seen = NOW() WHERE id = ?')->execute([$u['id']]);
    sms_send($phone, $reply);
}

// ====================== FLEXIBLE BILINGUAL REGISTRATION ======================

function reg_incomplete(array $u): bool {
    if (empty($u['school_id']) || trim((string)($u['class_level'] ?? '')) === '' || trim((string)($u['district'] ?? '')) === '') return true;
    // a double-shift school: we also need to know the learner's shift
    return school_has_shift((int)$u['school_id']) && trim((string)($u['shift'] ?? '')) === '';
}

// Does this school have an active double-shift row (set up in sms_admin.php > Double-shift schools)?
function school_has_shift(?int $sid): bool {
    static $cache = [];
    if (!$sid) return false;
    if (isset($cache[$sid])) return $cache[$sid];
    try {
        return $cache[$sid] = (shift_options($sid) !== null);      // asks only when the school has classes in BOTH shifts
    } catch (Throwable $e) { return $cache[$sid] = false; }   // table not created yet
}

// "M", "morning", "m'mawa" -> morning;  "A", "afternoon", "masana" -> afternoon
function reg_parse_shift(string $t, int $sid = 0): string {
    $x = mb_strtolower(trim($t));
    $x = preg_replace('/[^\p{L}\' ]/u', '', $x);
    $x = trim((string)preg_replace('/^shift\s+/u', '', $x));
    if ($x === 'a') return 'morning';          // Shift A
    if ($x === 'b') return 'afternoon';        // Shift B
    $slot = '';
    if (preg_match('/^(m|morning|morning shift|am|mmawa|m\'?mawa)$/u', $x))       $slot = 'morning';
    elseif (preg_match('/^(afternoon|afternoon shift|pm|masana)$/u', $x))         $slot = 'afternoon';
    if ($slot === '') return '';
    return $sid > 0 ? shift_group_for_slot($sid, $slot) : $slot;   // "morning" = whichever group is in the morning this week
}

/** A district from the learner's answer: an official one, or (after one failed try) whatever sensible word they typed. */
function reg_parse_district(string $t, bool $loose = false): string {
    $t = trim($t);
    foreach (REG_DISTRICTS as $dn) if (preg_match('/\b' . preg_quote($dn, '/') . '\b/iu', $t)) return district_canonical($dn);
    $c = district_canonical($t);
    if (in_array($c, malawi_districts(), true)) return $c;
    return ($loose && preg_match('/^[\p{L}\' -]{3,30}$/u', $t)) ? $c : '';
}

function shift_school_id(array $d): int {
    $s = sms_find_school((string)($d['school'] ?? ''));
    return $s ? (int)$s['id'] : 0;
}

function looks_like_question(string $t): bool {
    $t = trim($t);
    if (mb_strlen($t) < 20) return false;
    return str_contains($t, '?') || (bool)preg_match(
        '/\b(explain|what|why|how|define|describe|difference|meaning|solve|calculate|tell me|can you|fotokozani|ndi chiyani|chifukwa)\b/iu', $t);
}

function guest_can_ask(string $phone): bool {      // registration prompts also count, so the limit is higher
    $st = db()->prepare("SELECT COUNT(*) FROM sms_log WHERE direction='out' AND phone=? AND created_at >= CURDATE()");
    $st->execute([$phone]);
    return (int)$st->fetchColumn() < 8;
}

function guest_answer(string $phone, string $text, string $suffix = '', string $class = ''): void {
    $guest = ['id' => 0, 'class_level' => $class, 'language' => 'auto', 'school_id' => null, 'district' => ''];
    $res   = answer_question($text, $guest, true, []);
    $reply = sms_clean($res['answer']);
    if ($reply === '') $reply = 'Sorry, I could not find an answer. Please try asking in a different way.';
    $room = 459 - mb_strlen($suffix);
    if (mb_strlen($reply) > $room) $reply = mb_substr($reply, 0, $room - 3) . '...';
    sms_send($phone, $reply . $suffix);
}

function reg_plausible(string $s): bool {          // could this fragment be a name or a school?
    if (!preg_match('/^[\p{L}][\p{L} \'.\-]{1,80}$/u', $s)) return false;
    $words = preg_split('/\s+/u', mb_strtolower($s));
    if (count($words) > 5) return false;
    foreach ($words as $w) if (in_array($w, REG_FILLER, true) || in_array($w, REG_NOT_NAMES, true)) return false;
    return true;
}

function reg_trim_name(string $s): string {        // "Grace from Kawale" -> "Grace"
    $out = [];
    foreach (preg_split('/\s+/u', trim($s)) as $w) {
        $lw = mb_strtolower($w);
        if (in_array($lw, REG_FILLER, true) || in_array($lw, REG_NOT_NAMES, true)) break;
        $out[] = $w;
    }
    return implode(' ', $out);
}

// Pull name / school / district / class out of ANY message. $known = what we already have.
function reg_parse(string $text, array $known, bool $allowLoose = true): array {
    $o = ['name' => '', 'school' => '', 'district' => '', 'class' => ''];
    $t = trim(preg_replace('/\s+/u', ' ', $text));
    $t = preg_replace('/^REG(?:ISTER)?\b[\s:,\-]*/iu', '', $t);
    $t = preg_replace('/^(?:good\s+(?:morning|afternoon|evening)|hello|hie|hi|hey|moni)\b[\s,.!]*/iu', '', $t);
    if ($t === '') return $o;

    // the whole message is just a class: "5", "std5", "Form 2"
    if (preg_match('/^(?:standard|std|class|form|f|s)?\s*\.?\s*[1-8]$/iu', $t) && ($c = quiz_class_norm($t)) !== '') {
        $o['class'] = $c; return $o;
    }

    // "standard five" -> "standard 5"
    $nums = ['one'=>1,'two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6,'seven'=>7,'eight'=>8];
    $t = preg_replace_callback('/\b(standard|std|class|form)\s+(one|two|three|four|five|six|seven|eight)\b/iu',
        fn($m) => $m[1] . ' ' . $nums[strtolower($m[2])], $t);

    // 1. class anywhere in the text
    if (preg_match('/\b(?:standard|std|class|form|f|s)\s*\.?\s*[1-8]\b/iu', $t, $m) && ($c = quiz_class_norm($m[0])) !== '') {
        $o['class'] = $c;
        $t = trim(preg_replace('/' . preg_quote($m[0], '/') . '/iu', ' ', $t, 1));
    }

    // 2. school: up to 3 words before Primary / Secondary / School / CDSS ...
    if (preg_match('/((?:[\p{L}\'\-]+\s+){0,3}\b(?:primary|secondary|school|css|cdss|academy|college|institute|seminary))\b/iu', $t, $m)) {
        $words = preg_split('/\s+/u', trim($m[1]));
        $last = -1;
        foreach ($words as $i => $w) if ($i < count($words) - 1 && in_array(mb_strtolower($w), REG_FILLER, true)) $last = $i;
        $words = array_slice($words, $last + 1);
        if (count($words) >= 2) {
            $o['school'] = implode(' ', $words);
            $t = trim(str_replace($m[1], ' ', $t));
        }
    }

    // 3. district from the list of Malawi districts
    foreach (REG_DISTRICTS as $dn) {
        if (preg_match('/\b' . preg_quote($dn, '/') . '\b/iu', $t)) {
            $o['district'] = $dn;
            $t = trim(preg_replace('/\b' . preg_quote($dn, '/') . '\b/iu', ' ', $t, 1));
            break;
        }
    }

    // 4. name: "my name is Grace", "I am Grace", "ndine Grace"
    if (preg_match('/(?:my name is|name is|name\s*[:=]|i am|i\'m|\bim\b|ndine|dzina langa ndi(?:ne)?)\s+([\p{L}\'.\-]+(?:\s+[\p{L}\'.\-]+){0,2})/iu', $t, $m)) {
        $w = reg_trim_name($m[1]);
        if ($w !== '') { $o['name'] = $w; $t = trim(str_replace($m[0], ' ', $t)); }
    }

    // 5. loose pieces left over ("Grace, Kawale"): fill the missing fields in order
    if ($allowLoose) {
        $frags = array_values(array_filter(array_map('trim', preg_split('/[,;\n]+/u', $t)), fn($x) => $x !== ''));
        foreach ($frags as $fr) {
            if (!reg_plausible($fr)) continue;
            foreach (['name', 'school', 'district'] as $f) {
                if ($f === 'district' && count($frags) < 3) continue;
                if (($known[$f] ?? '') === '' && $o[$f] === '') { $o[$f] = $fr; continue 2; }
            }
        }
    }
    foreach (['name', 'school', 'district'] as $f) $o[$f] = mb_substr($o[$f], 0, $f === 'name' ? 100 : 150);
    return $o;
}

function reg_next(array $d): string {              // what is still missing? Order: name, school, shift (shift schools only), class
    if (($d['name'] ?? '') === '') return 'name';
    $words = preg_split('/\s+/u', trim((string)$d['name']), -1, PREG_SPLIT_NO_EMPTY);
    if (count($words) < 2 && empty($d['sn_asked'])) return 'surname';   // ask for the full name once
    if (($d['school'] ?? '') === '') return 'school';
    if (($d['district'] ?? '') === '') return 'district';               // reports and broadcasts depend on it
    if (!empty($d['shift_school']) && ($d['shift'] ?? '') === '') return 'shift';
    if (($d['class'] ?? '') === '') return 'class';
    return '';
}

function reg_prompt(string $need, array $d): string {
    $first = ($d['name'] ?? '') !== '' ? quiz_first_name((string)$d['name']) : '';
    switch ($need) {
        case 'name':
            return 'Please send your FULL NAME, e.g. Grace Banda. / Tumizani dzina lanu lonse, mwachitsanzo: Grace Banda.';
        case 'surname':
            return "Zikomo, $first! Please send your surname too (full name), e.g. Grace Banda. / Tumizaninso dzina la banja lanu.";
        case 'school':
            return ($first ? "Zikomo, $first! " : '') . 'Which school are you at? / Mukuphunzira pa sukulu iti? (e.g. Kawale Primary, Lilongwe)';
        case 'district':
            return 'Which district is ' . ($d['school'] ?: 'your school') . ' in? e.g. Mzimba, Lilongwe. / Sukulu ili m\'boma liti? Mwachitsanzo: Mzimba, Lilongwe.';
        case 'shift':
            $o = shift_options(shift_school_id($d));
            return 'Which shift are you in? Reply A or B.' . ($o ? ' Shift A: ' . $o['a'] . '. Shift B: ' . $o['b'] . '. ' . $o['note'] . '.' : '')
                 . ' / Muli gulu liti? Yankhani A kapena B.';
        default:
            return 'Which class are you in? Reply like Std 5 or Form 2. / Muli m\'kalasi liti? Mwachitsanzo: Std 5 kapena Form 2.';
    }
}

function reg_save(string $phone, array $d): void { // saved as soon as we have the name
    if (($d['name'] ?? '') === '') return;
    $sid = null; $district = district_canonical((string)($d['district'] ?? ''));
    if (($d['school'] ?? '') !== '') {
        $sch = sms_find_school((string)$d['school']);          // an existing school (same name) keeps its district and shift rules
        if ($sch) {
            $sid = (int)$sch['id']; if ($district === '') $district = (string)$sch['district'];
            if ($district !== '' && trim((string)$sch['district']) === '') {      // the learner fills the school's missing district
                try { db()->prepare("UPDATE schools SET district = ? WHERE id = ? AND (district IS NULL OR district = '')")->execute([$district, $sid]); } catch (Throwable $e) {}
            }
        }
        else      { $sid = find_or_create_school((string)$d['school'], $district); }
    }
    $sh = ($sid && school_has_shift((int)$sid)) ? (string)($d['shift'] ?? '') : '';        // a shift is stored only for a registered shift school
    db()->prepare("INSERT INTO users (phone, full_name, school_id, district, class_level, shift, channel, consent_at, last_seen)
                   VALUES (?,?,?,?,?,?,'sms',NOW(),NOW())
                   ON DUPLICATE KEY UPDATE full_name=VALUES(full_name), school_id=VALUES(school_id), district=VALUES(district), class_level=VALUES(class_level), shift=VALUES(shift), last_seen=NOW()")
        ->execute([$phone, mb_substr((string)$d['name'], 0, 100), $sid, mb_substr($district, 0, 60), (string)($d['class'] ?? ''), $sh]);
}

// Returns true when the message was handled as registration.
function reg_flow(string $phone, string $text, ?array $u): bool {
    $st   = qstate_get($phone);
    $step = $st['step'] ?? '';
    $t    = trim(preg_replace('/\s+/u', ' ', $text));

    // Optional last question: girl or boy
    if ($step === 'gender' && $u) {
        $g = strtoupper($t);
        if (in_array($g, ['G', 'GIRL', 'B', 'BOY', 'SKIP'], true)) {
            if ($g !== 'SKIP') {
                db()->prepare('UPDATE users SET gender = ? WHERE id = ?')->execute([in_array($g, ['G', 'GIRL'], true) ? 'f' : 'm', $u['id']]);
            }
            qstate_set($phone, 'menu', []);
            sms_send($phone, 'Thank you! / Zikomo! ' . sms_main_menu_text());
            return true;
        }
        qstate_clear($phone);
        return false;
    }

    // Known learners with unfinished details can still ask questions and use simple commands
    if ($u && (looks_like_question($t) || preg_match('/^(help|more|score|chichewa|english|auto)$/i', $t))) return false;

    // What we know so far (database first, then the saved conversation)
    $d = $st['data'] ?? [];
    if ($u) {
        if (!empty($u['full_name']))   $d['name']     = (string)$u['full_name'];
        if (!empty($u['district']))    $d['district'] = (string)$u['district'];
        if (!empty($u['class_level'])) $d['class']    = (string)$u['class_level'];
        if (!empty($u['shift']))       $d['shift']    = (string)$u['shift'];
        if (!empty($u['school_id'])) {
            $sn = db()->prepare('SELECT name FROM schools WHERE id = ?'); $sn->execute([$u['school_id']]);
            $d['school'] = (string)$sn->fetchColumn();
        }
        $d['sn_asked'] = 1;                                   // never re-ask existing learners for a surname
    }
    foreach (['name', 'school', 'district', 'class', 'shift'] as $f) $d[$f] = $d[$f] ?? '';
    $d['sn_asked'] = $d['sn_asked'] ?? 0;
    $prevSchool = (string)$d['school'];

    $isNew = !$u && !$st;
    $isQ   = looks_like_question($t) && !preg_match('/^REG/i', $t);

    if ($step === 'surname' && !$isQ && reg_plausible($t)) {  // the learner was asked for a surname: join it to the first name
        $fw = mb_strtolower(explode(' ', trim((string)$d['name']))[0] ?? '');
        $tw = preg_split('/\s+/u', $t);
        $d['name'] = (mb_strtolower($tw[0]) === $fw) ? $t : trim($d['name'] . ' ' . $t);
        $d['name'] = mb_substr($d['name'], 0, 100);
        $d['sn_asked'] = 1;
        $learned = ['name' => $d['name']];
    } elseif ($step === 'district' && !$isQ && ($dn = reg_parse_district($t, !empty($d['dist_fail']))) !== '') {   // answer to the district question
        $d['district'] = $dn;
        $learned = ['district' => $dn];
    } elseif ($step === 'shift' && !$isQ && ($sa = reg_parse_shift($t, shift_school_id($d))) !== '') {   // M / A answer to the shift question
        $d['shift'] = $sa;
        $learned = ['shift' => $sa];
    } else {
        if ($step === 'surname') $d['sn_asked'] = 1;          // they answered something else: do not ask again
        if ($step === 'district') $d['dist_fail'] = 1;        // next time accept any sensible district name
        $p = reg_parse($t, $d, !$isQ);
        $learned = array_filter($p, fn($v) => $v !== '');
        foreach ($learned as $f => $v) $d[$f] = $v;
        if (preg_match('/\b(morning|afternoon)\s+shift\b|\bshift\s+([ab])\b/i', $t, $sm) && ($sa = reg_parse_shift($sm[1] ?: ($sm[2] ?? ''), shift_school_id($d))) !== '') { $d['shift'] = $sa; $learned['shift'] = $sa; }
    }

    // Is the school a double-shift school? (changing school clears an old shift answer)
    if (($d['school'] ?? '') !== '') {
        if (isset($learned['school']) && mb_strtolower($prevSchool) !== mb_strtolower((string)$d['school'])) $d['shift'] = '';
        $sch = sms_find_school((string)$d['school']);
        if ($sch && ($d['district'] ?? '') === '' && trim((string)$sch['district']) !== '') $d['district'] = (string)$sch['district'];   // known school: no need to ask
        $d['shift_school'] = ($sch && school_has_shift((int)$sch['id'])) ? 1 : 0;
        if (!$d['shift_school']) $d['shift'] = '';
    }

    // Brand new number and nothing useful in the message: the welcome, which asks for the name only (one SMS)
    if ($isNew && !$learned && !$isQ) {
        if (sms_welcome_limited($phone)) return true;
        qstate_set($phone, 'name', $d);
        sms_send($phone, REG_WELCOME);
        return true;
    }

    $need = reg_next($d);
    if ($need === 'surname') $d['sn_asked'] = 1;              // ask for it only once
    reg_save($phone, $d);                                      // name + phone saved immediately

    // A question from someone still registering: answer first, then ask for what is missing
    if ($isQ) {
        if ($need !== '') { qstate_set($phone, $need, $d); $suffix = ' ' . reg_prompt($need, $d); }
        else              { qstate_set($phone, 'menu', []); $suffix = ' ' . sms_main_menu_text(); }
        if (($lock = sms_lock_message(['school_id' => 0, 'class_level' => (string)$d['class']])) !== null) sms_send($phone, $lock . ($need !== '' ? ' ' . reg_prompt($need, $d) : ''));
        elseif (guest_can_ask($phone)) guest_answer($phone, $t, $suffix, (string)$d['class']);
        else sms_send($phone, 'Please register so I can answer more questions. / Lembetsani kuti ndikuyankheni mafunso ambiri. ' . ($need !== '' ? reg_prompt($need, $d) : ''));
        return true;
    }

    // Everything is known
    if ($need === '') {
        $where = $d['school'] . ($d['shift'] !== '' ? ' (Shift ' . ($d['shift'] === 'morning' ? 'A' : 'B') . ')' : '') . ', ' . $d['class'];
        if ($u && !reg_incomplete($u) && $learned) {           // an existing learner updating details
            qstate_clear($phone);
            sms_send($phone, 'Details updated / Zasinthidwa: ' . $d['name'] . ', ' . $where . '.');
            return true;
        }
        if ($u && !reg_incomplete($u)) {
            qstate_clear($phone);
            sms_send($phone, 'To update your details send: REG full name, school, district, class.');
            return true;
        }
        qstate_set($phone, 'gender', $d);
        sms_send($phone, 'Welcome ' . $d['name'] . '! Takulandilani! Registered: ' . $where
            . '. We keep your details to help learners; send STOP to delete. Optional: G=girl, B=boy or SKIP.');
        return true;
    }

    // Still missing something: ask for the next piece (brand new numbers also get the short welcome)
    qstate_set($phone, $need, $d);
    $sorry   = ($st && !$learned) ? 'Sorry, I did not understand that. / Pepani, sindinamvetse. ' : '';
    $welcome = $isNew ? REG_WELCOME_SHORT : '';
    sms_send($phone, $welcome . $sorry . reg_prompt($need, $d));
    return true;
}


// ====================== MAIN SMS MENU (1 ask · 2 quiz · 3 games) ======================

function sms_main_menu_text(): string {
    return "Mphuzisi menu:\n"
        . "1 Ask a question\n"
        . "2 Play quiz\n"
        . "3 Play games\n"
        . "Reply 1, 2 or 3. MENU = this list again.";
}

function sms_games_menu_text(): string {
    return "Games:\n"
        . "1 Tru-Treck (The Journey) — story choices by SMS\n"
        . "2 Label diagram, Order steps, Pattern fill, Sort categories — play these on the website\n"
        . "Reply 1 to start Tru-Treck. MENU = main menu.";
}

/**
 * Handle main menu (step=menu) and games submenu (step=games).
 * Returns true when the message was handled.
 */
function sms_menu_route(string $phone, array $u, string $text, string $cmd, string $greeting): bool {
    $st = qstate_get($phone);
    $step = $st['step'] ?? '';
    $t = trim($text);

    // ----- Games submenu -----
    if ($step === 'games') {
        if (preg_match('/^(1|trek|trutrek|trutreck|path|journey)\b/iu', $t)) {
            qstate_clear($phone);   // trek_route will set step=trek
            // Re-enter as if they texted TREK
            return trek_route($phone, $u, 'TREK', 'TREK', $greeting);
        }
        if (preg_match('/^[2-9]$/', $t)) {
            sms_send($phone, 'That game is on the website (not by SMS yet). Reply 1 for Tru-Treck, or MENU for the main menu.');
            return true;
        }
        if (preg_match('/^(menu|back)\W*$/iu', $t)) {
            qstate_set($phone, 'menu', []);
            sms_send($phone, sms_main_menu_text());
            return true;
        }
        sms_send($phone, sms_games_menu_text());
        return true;
    }

    // ----- Main menu waiting for 1/2/3 -----
    if ($step === 'menu') {
        // 1 = Ask a question
        if ($t === '1' || preg_match('/^ask\b/iu', $t)) {
            qstate_set($phone, 'ask', []);
            sms_send($phone, 'OK — type your question and send it. (MENU = main menu.)');
            return true;
        }
        // 2 = Play quiz
        if ($t === '2' || preg_match('/^quiz\b/iu', $t)) {
            qstate_clear($phone);
            try { db()->prepare('DELETE FROM quiz_active WHERE user_id = ?')->execute([(int)$u['id']]); } catch (Throwable $e) {}
            sms_send($phone, ($greeting ?: '') . quiz_menu_text((string)($u['class_level'] ?? '')));
            return true;
        }
        // 3 = Play games
        if ($t === '3' || preg_match('/^games?\b/iu', $t)) {
            qstate_set($phone, 'games', []);
            sms_send($phone, sms_games_menu_text());
            return true;
        }
        sms_send($phone, "Please reply 1, 2 or 3.\n" . sms_main_menu_text());
        return true;
    }

    // ----- Ask mode: any non-command text falls through to the AI answer below -----
    // (We only "claim" MENU/EXIT here; free text returns false so handle_sms answers it.)
    if ($step === 'ask') {
        if (preg_match('/^(menu|back)\W*$/iu', $t)) {
            qstate_set($phone, 'menu', []);
            sms_send($phone, sms_main_menu_text());
            return true;
        }
        // Leave step=ask so the next question still works; AI path runs when we return false.
        return false;
    }

    return false;
}
