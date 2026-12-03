<?php
declare(strict_types=1);
/**
 * Tru-Treck (The Path Home) as an SMS game.
 * Loaded by sms_core.php. Uses the same sms_state table as the quiz.
 *
 * Commands:
 *   TREK / TRUTREK / PATH / TRUTRECK  – start or resume
 *   1 / 2 / 3                        – choose an option
 *   any 3-digit code                 – Family Talk Bridge
 *   1–6                              – future goal at the end
 *   EXIT / QUIT                      – leave the trek
 *
 * Gender comes from the users table when available; otherwise the learner is asked.
 */

const TREK_GOALS = [
    1 => 'Nurse',
    2 => 'Teacher',
    3 => 'Business owner',
    4 => 'Farmer',
    5 => 'Mechanic',
    6 => 'Lawyer',
];

/** Story data – shortened slightly so each scene + options fit in 1–2 SMS parts. */
function trek_scenes(): array {
    return [
        [
            'place' => 'Home village',
            'text'  => [
                'f' => 'Your body is changing. You feel confused. Mama is busy in the fields and no one has talked to you about growing up. Who do you go to?',
                'm' => 'Your voice and body are changing. Father works far away and no one has talked to you about growing up. Who do you go to?',
            ],
            'ch' => [
                ['t' => 'Ask a friend my age.', 'f' => ['trust' => -5, 'health' => -5], 'r' => 1, 'say' => 'Friends mean well, but most of what they know is myth.'],
                ['t' => 'Quietly ask Auntie or Uncle who always listens.', 'f' => ['trust' => 20, 'health' => 5], 'r' => 0, 'badge' => 'First Question', 'say' => 'Asking was brave. Many adults are waiting for a child to start the conversation.'],
                ['t' => 'Say nothing and hope it passes.', 'f' => ['trust' => -10, 'future' => -5], 'r' => 1, 'say' => 'Silence leaves a gap. Someone else will fill it, often with harmful ideas.'],
            ],
        ],
        [
            'place' => 'Under the mango tree · Myth Buster',
            'text'  => 'Friends say: “A girl cannot get pregnant the first time, or before her first period, or if she is small.” TRUE or FALSE?',
            'ch' => [
                ['t' => 'TRUE. Everyone says so.', 'f' => ['health' => -15, 'future' => -10], 'r' => 1, 'say' => 'FALSE. Pregnancy can happen the very first time, even before a first period. A boy can become a father just as young.'],
                ['t' => 'FALSE. I will check with a health worker.', 'f' => ['health' => 15, 'trust' => 5, 'future' => 5], 'r' => 0, 'badge' => 'Myth Buster', 'say' => 'Correct. Checking facts with a health worker or trusted adult is protection.'],
            ],
        ],
        [
            'place' => 'Neighbour’s TV · Real vs Reel',
            'text'  => 'On TV a young person gets pregnant, has nice clothes, and everything works out. Friends say: “That could be us!”',
            'ch' => [
                ['t' => 'Dramas entertain. Real life has no script.', 'f' => ['health' => 10, 'future' => 10], 'r' => 0, 'badge' => 'Media Smart', 'say' => 'TV hides the hard parts: school stopped, little money, a baby to raise. Real life has real consequences.'],
                ['t' => 'Maybe real life is like that. I want it too.', 'f' => ['future' => -15, 'health' => -5], 'r' => 1, 'say' => 'TV shows the glamour and cuts the hard parts. Choose carefully.'],
            ],
        ],
        [
            'place' => 'After school · The admirer',
            'text'  => [
                'f' => 'An older Form 4 boy buys you a soda and says you look mature. He offers to walk you home every day.',
                'm' => 'An older Form 4 girl gives you gifts and says you look mature. She wants to meet you away from school.',
            ],
            'ch' => [
                ['t' => 'Enjoy the attention and accept the gifts.', 'f' => ['future' => -10, 'trust' => -10], 'r' => 1, 'say' => 'Gifts often come with strings. “You look mature” is a common pressure line. Real care never needs secrecy.'],
                ['t' => 'Be polite, but say: “Let me ask my family first.”', 'f' => ['future' => 10, 'trust' => 10, 'health' => 5], 'r' => 0, 'badge' => 'Strong Voice', 'say' => '“Wait” and “let me ask” are strong words. Someone who respects you will wait.'],
                ['t' => 'Tell a trusted adult or older sibling.', 'f' => ['trust' => 20, 'future' => 10, 'health' => 10], 'r' => 0, 'badge' => 'Trust Builder', 'say' => 'Telling someone you trust is the smartest move. You do not have to handle pressure alone.'],
            ],
        ],
        [
            'place' => 'Dark road home',
            'text'  => 'It is getting dark. The older admirer says: “Come with me, just us. Don’t tell anyone. If you say no, you’ll look like a baby.”',
            'ch' => [
                ['t' => 'Go along so they don’t get angry.', 'f' => ['health' => -20, 'future' => -20, 'school' => -15], 'r' => 1, 'say' => 'This is how many early pregnancies, infections and dropouts begin. Anyone who gets angry at “no” is not safe.'],
                ['t' => 'Say a loud “NO” and walk toward people or a lit house.', 'f' => ['health' => 15, 'future' => 10, 'trust' => 5], 'r' => 0, 'badge' => 'Brave No', 'say' => 'Saying no is your right. Move toward people and light. Telling an adult is protecting yourself.'],
                ['t' => 'Say “My family is waiting” and go to a trusted adult.', 'f' => ['health' => 10, 'trust' => 15, 'future' => 10], 'r' => 0, 'say' => 'Smart. You gave a calm reason, went to safety, and a trusted adult now knows.'],
            ],
        ],
        [
            'place' => 'Weekend gathering',
            'text'  => 'Friends pass around alcohol, chamba and pills. “It makes you feel grown. Just one try. Everyone does it.”',
            'ch' => [
                ['t' => 'Try it once so I fit in.', 'f' => ['health' => -20, 'school' => -15, 'future' => -10], 'r' => 1, 'say' => 'Substances change how you think and make risky situations more dangerous. They steal school, health and money.'],
                ['t' => 'Refuse, and leave with a friend who thinks like me.', 'f' => ['health' => 15, 'school' => 10, 'trust' => 5], 'r' => 0, 'badge' => 'Clear Head', 'say' => 'Real friends respect “no”. Leaving with a good friend is strength.'],
                ['t' => 'Refuse, then tell a teacher or counsellor.', 'f' => ['health' => 15, 'trust' => 15, 'school' => 10], 'r' => 0, 'badge' => 'Safe Guardian', 'say' => 'Telling a trusted adult can protect you and friends who may be struggling.'],
            ],
        ],
        [
            'place' => 'Family compound',
            'text'  => 'There is little money. Relatives say a man has offered bride price: leave school and marry. You are still a child.',
            'ch' => [
                ['t' => 'Accept. I cannot go against my family.', 'f' => ['future' => -30, 'school' => -30, 'health' => -15], 'r' => 1, 'say' => 'Child marriage ends schooling and raises health risks. Malawi law sets 18 as the minimum age to marry.'],
                ['t' => 'Ask Auntie, Uncle or Grandmother to speak with the family.', 'f' => ['future' => 15, 'trust' => 15, 'school' => 10], 'r' => 0, 'say' => 'Elders carry respect. When a trusted elder speaks, families listen.'],
                ['t' => 'Go to the teacher, chief or Social Welfare for help.', 'f' => ['future' => 20, 'school' => 15, 'trust' => 20], 'r' => 0, 'badge' => 'Future Protector', 'say' => 'Chiefs, teachers and Social Welfare have a duty to stop child marriage. Asking for help is courage.'],
            ],
        ],
        [
            'place' => 'A friend is unwell',
            'text'  => 'A friend hides painful symptoms and is afraid of the clinic. “Everyone will judge me.” You know STIs and HIV exist.',
            'ch' => [
                ['t' => 'Tell them to wait or see a traditional healer.', 'f' => ['health' => -15, 'trust' => -5], 'r' => 1, 'say' => 'Waiting makes infections worse. Most, including HIV, can be treated or managed when found early.'],
                ['t' => 'Go together to the youth-friendly clinic.', 'f' => ['health' => 20, 'trust' => 10, 'future' => 5], 'r' => 0, 'badge' => 'Health Hero', 'say' => 'Clinics keep things private. Health workers are trained to help young people without judging.'],
                ['t' => 'Bring a trusted adult so you are not alone.', 'f' => ['health' => 20, 'trust' => 20], 'r' => 0, 'badge' => 'Health Hero', 'say' => 'Support makes it easier to be brave. Neither of you should carry this alone.'],
            ],
        ],
        [
            'place' => 'The Family Talk Bridge',
            'code'  => true,
            'text'  => 'Most important step. Ask a trusted adult: “What do you wish someone had told you when you were my age?” After you talk, they give you a 3-digit code. Reply with that code (any 3 digits for now).',
            'ch'    => [],
        ],
        [
            'place' => 'My Future Plan',
            'goal'  => true,
            'text'  => 'You have walked a long road. What do you want to become?',
            'ch'    => [],
        ],
    ];
}

function trek_default_state(?string $gender = null): array {
    return [
        'phase'  => 'gender',   // gender | scene | feedback | code | goal | done
        'i'      => 0,
        'g'      => $gender,    // 'f' | 'm' | null
        'st'     => ['future' => 50, 'health' => 50, 'trust' => 20, 'school' => 50],
        'risky'  => 0,
        'safe'   => 0,
        'badges' => [],
        'goal'   => null,
        'last_feedback' => null,
    ];
}

function trek_active(string $phone): ?array {
    $st = qstate_get($phone);
    if (!$st || ($st['step'] ?? '') !== 'trek') return null;
    return is_array($st['data'] ?? null) ? $st['data'] : null;
}

function trek_save(string $phone, array $data): void {
    qstate_set($phone, 'trek', $data);
}

function trek_clear(string $phone): void {
    $st = qstate_get($phone);
    if ($st && ($st['step'] ?? '') === 'trek') qstate_clear($phone);
}

function trek_clip(string $s, int $max = 450): string {
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    if (mb_strlen($s) <= $max) return $s;
    return mb_substr($s, 0, $max - 3) . '...';
}

function trek_stats_line(array $st): string {
    return 'Future ' . (int)$st['future']
        . ' · Health ' . (int)$st['health']
        . ' · Trust ' . (int)$st['trust']
        . ' · School ' . (int)$st['school'];
}

function trek_scene_text(array $scene, string $g): string {
    $t = $scene['text'];
    if (is_array($t)) return (string)($t[$g] ?? $t['f'] ?? reset($t));
    return (string)$t;
}

function trek_format_scene(array $data): string {
    $scenes = trek_scenes();
    $i = (int)$data['i'];
    if (!isset($scenes[$i])) return 'Journey complete. Send TREK to play again.';

    $sc = $scenes[$i];
    $g  = $data['g'] ?? 'f';
    $n  = $i + 1;
    $total = count($scenes);

    if (!empty($sc['code'])) {
        return trek_clip(
            "Tru-Treck $n/$total · {$sc['place']}\n"
            . trek_scene_text($sc, $g)
            . "\nReply with the 3-digit code. EXIT = leave."
        );
    }
    if (!empty($sc['goal'])) {
        $opts = [];
        foreach (TREK_GOALS as $k => $name) $opts[] = "$k $name";
        return trek_clip(
            "Tru-Treck $n/$total · {$sc['place']}\n"
            . trek_scene_text($sc, $g)
            . "\nReply " . implode(', ', $opts) . ". EXIT = leave."
        );
    }

    $lines = ["Tru-Treck $n/$total · {$sc['place']}", trek_scene_text($sc, $g)];
    foreach ($sc['ch'] as $k => $ch) {
        $lines[] = ($k + 1) . '. ' . $ch['t'];
    }
    $lines[] = 'Reply 1-' . count($sc['ch']) . '. EXIT = leave.';
    return trek_clip(implode("\n", $lines));
}

function trek_apply(array &$data, array $effects): string {
    $bits = [];
    foreach ($effects as $k => $v) {
        if (!isset($data['st'][$k])) $data['st'][$k] = 50;
        $data['st'][$k] = max(0, min(100, (int)$data['st'][$k] + (int)$v));
        $bits[] = ($v > 0 ? '▲' : '▼') . ' ' . $k . ' ' . ($v > 0 ? '+' : '') . $v;
    }
    return implode(' · ', $bits);
}

function trek_ending(array $data): string {
    $st = $data['st'];
    $tot = ((int)$st['future'] + (int)$st['health'] + (int)$st['trust'] + (int)$st['school']) / 4;
    $goal = $data['goal'] ?? 'your dream';

    if ($tot >= 70) {
        $title = 'A Bright Path';
        $body  = "You finished with a strong voice, good health and people who support you. As a $goal, you can help others too.";
    } elseif ($tot >= 45) {
        $title = 'A Steady Road';
        $body  = "Some choices were hard, but you kept moving. Keep asking trusted adults and looking after your health and school.";
    } else {
        $title = 'A Hard Road, But Not the End';
        $body  = 'Some choices cost a lot. No story is over. Support exists: family, teachers, Social Welfare, clinics and the Child Helpline. Ask for help and begin again.';
    }

    $badges = $data['badges'] ? ('Badges: ' . implode(', ', $data['badges']) . '.') : 'Keep trying for badges next time.';
    $msg = "Journey complete · $title\n$body\n"
        . 'Goal: ' . $goal . "\n"
        . 'Protective choices: ' . (int)$data['safe'] . ' · Risky: ' . (int)$data['risky'] . "\n"
        . trek_stats_line($st) . "\n"
        . $badges . "\n"
        . "Remember: you can say no. You can ask. You can get help. Child Helpline: 116.\n"
        . 'Send MENU for options, or TREK to walk again.';
    return trek_clip($msg, 600);
}

/**
 * Route an SMS into the Tru-Treck game.
 * Returns true when the message was handled (so quiz / AI should not run).
 */
function trek_route(string $phone, array $u, string $text, string $cmd, string $greeting): bool {
    $t = trim($text);
    $data = trek_active($phone);
    $startCmd = (bool)preg_match('/^(trek|trutrek|trutreck|path|tru\s*trek)\b/iu', $t);

    // EXIT while in the game
    if ($data && preg_match('/^(exit|quit|end|leave|stop trek)\W*$/iu', $t)) {
        trek_clear($phone);
        if (function_exists('sms_main_menu_text')) {
            qstate_set($phone, 'menu', []);
            sms_send($phone, 'OK, Tru-Treck paused. ' . sms_main_menu_text());
        } else {
            sms_send($phone, 'OK, Tru-Treck paused. Send MENU for options, or TREK to continue later.');
        }
        return true;
    }

    // Start / restart
    if ($startCmd) {
        // If already mid-game and they just said TREK, resume
        if ($data && ($data['phase'] ?? '') !== 'done' && ($data['phase'] ?? '') !== 'gender') {
            sms_send($phone, ($greeting ?: '') . trek_format_scene($data));
            return true;
        }
        $g = null;
        $ug = strtolower(trim((string)($u['gender'] ?? '')));
        if ($ug === 'f' || $ug === 'girl' || $ug === 'female') $g = 'f';
        if ($ug === 'm' || $ug === 'boy' || $ug === 'male') $g = 'm';

        $data = trek_default_state($g);
        if ($g) {
            $data['phase'] = 'scene';
            trek_save($phone, $data);
            $name = quiz_first_name((string)($u['full_name'] ?? 'friend'));
            sms_send($phone, ($greeting ?: "Welcome, $name! ")
                . "Tru-Treck: The Path Home. Every choice changes your path.\n"
                . trek_format_scene($data));
        } else {
            trek_save($phone, $data);
            sms_send($phone, ($greeting ?: '')
                . "Tru-Treck: The Path Home. Are you a girl or a boy? Reply G or B. (Helps the story fit you.) EXIT = leave.");
        }
        return true;
    }

    // Not in the game and not starting it
    if (!$data) return false;

    $phase = $data['phase'] ?? 'scene';

    // Gender choice
    if ($phase === 'gender') {
        $g = strtoupper($t);
        if (in_array($g, ['G', 'GIRL', 'F'], true)) $data['g'] = 'f';
        elseif (in_array($g, ['B', 'BOY', 'M'], true)) $data['g'] = 'm';
        else {
            sms_send($phone, 'Please reply G (girl) or B (boy). EXIT = leave.');
            return true;
        }
        $data['phase'] = 'scene';
        trek_save($phone, $data);
        sms_send($phone, trek_format_scene($data));
        return true;
    }

    // After feedback, any non-exit message advances (or they can reply CONTINUE / OK / NEXT)
    if ($phase === 'feedback') {
        $data['phase'] = 'scene';
        $data['i'] = (int)$data['i'] + 1;
        $data['last_feedback'] = null;
        $scenes = trek_scenes();
        if ($data['i'] >= count($scenes)) {
            $data['phase'] = 'done';
            trek_save($phone, $data);
            sms_send($phone, trek_ending($data));
            trek_clear($phone);
            return true;
        }
        // Fall through into the new scene
        $phase = 'scene';
        $data['phase'] = 'scene';
        trek_save($phone, $data);
        // If they only sent "ok/continue/next", show scene; if they sent a number, also try to handle it below
        if (preg_match('/^(ok|okay|next|continue|go|yes|y)\W*$/iu', $t)) {
            sms_send($phone, trek_format_scene($data));
            return true;
        }
        // else continue and treat $t as a choice for the new scene
    }

    $scenes = trek_scenes();
    $i = (int)$data['i'];
    $sc = $scenes[$i] ?? null;
    if (!$sc) {
        trek_clear($phone);
        sms_send($phone, 'Journey already complete. Send TREK to play again.');
        return true;
    }

    // Family Talk code
    if (!empty($sc['code']) || $phase === 'code') {
        if (!preg_match('/^\d{3}$/', $t)) {
            sms_send($phone, 'Please reply with the 3-digit code from your trusted adult (any 3 digits for now). EXIT = leave.');
            return true;
        }
        $data['safe'] = (int)$data['safe'] + 1;
        if (!in_array('Family Talker', $data['badges'], true)) $data['badges'][] = 'Family Talker';
        $delta = trek_apply($data, ['trust' => 35, 'future' => 10, 'health' => 10]);
        $data['i'] = $i + 1;
        $data['phase'] = 'scene';
        trek_save($phone, $data);
        sms_send($phone, trek_clip(
            "🎉 Level unlocked! Talking to a trusted adult is strength.\n"
            . "$delta\nBadge: Family Talker\n"
            . "Grandmother: Now you know who to ask when you feel scared. Keep that door open.\n\n"
            . trek_format_scene($data)
        ));
        return true;
    }

    // Goal choice
    if (!empty($sc['goal']) || $phase === 'goal') {
        $num = null;
        if (preg_match('/^[1-6]$/', $t)) $num = (int)$t;
        else {
            foreach (TREK_GOALS as $k => $name) {
                if (strcasecmp($t, $name) === 0) { $num = $k; break; }
            }
        }
        if ($num === null || !isset(TREK_GOALS[$num])) {
            $opts = [];
            foreach (TREK_GOALS as $k => $name) $opts[] = "$k $name";
            sms_send($phone, 'Reply with a number: ' . implode(', ', $opts) . '.');
            return true;
        }
        $data['goal'] = TREK_GOALS[$num];
        trek_apply($data, ['future' => 10]);
        $data['phase'] = 'done';
        trek_save($phone, $data);
        sms_send($phone, trek_ending($data));
        trek_clear($phone);
        return true;
    }

    // Normal scene: expect 1..N
    $choices = $sc['ch'] ?? [];
    $n = count($choices);
    if ($n === 0) {
        // Should not happen; advance
        $data['i'] = $i + 1;
        trek_save($phone, $data);
        sms_send($phone, trek_format_scene($data));
        return true;
    }

    $pick = null;
    if (preg_match('/^[1-9]$/', $t)) $pick = (int)$t - 1;
    if ($pick === null || $pick < 0 || $pick >= $n) {
        sms_send($phone, 'Please reply with a number 1-' . $n . ' for your choice. EXIT = leave the trek.');
        return true;
    }

    $ch = $choices[$pick];
    if (!empty($ch['r'])) $data['risky'] = (int)$data['risky'] + 1;
    else $data['safe'] = (int)$data['safe'] + 1;

    $delta = trek_apply($data, $ch['f'] ?? []);
    $badgeLine = '';
    if (!empty($ch['badge']) && !in_array($ch['badge'], $data['badges'], true)) {
        $data['badges'][] = $ch['badge'];
        $badgeLine = "\nBadge: " . $ch['badge'];
    }

    $kind = !empty($ch['r']) ? 'A risky choice' : 'A protective choice';
    $feedback = "$kind: {$ch['t']}\n$delta$badgeLine\nGrandmother: {$ch['say']}\n\nReply OK or any message to continue.";

    $data['phase'] = 'feedback';
    $data['last_feedback'] = $feedback;
    trek_save($phone, $data);
    sms_send($phone, trek_clip($feedback));
    return true;
}
