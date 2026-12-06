<?php
declare(strict_types=1);

// Run from the project folder:  php tests/lineup_rules_test.php
require_once __DIR__ . '/../src/lineup_rules.php';
// Run code for tests, if the line says ok, the test passed; if it says FAIL, the test failed.  The exit code is 0 if all tests passed, 1 if any failed.
$failures = 0;

function check(string $name, bool $actual, bool $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "ok    $name\n";
    } else {
        echo "FAIL  $name\n";
        $failures++;
    }
}

// Single-slot rules
check('QB can start at QB',          can_fill_slot('QB', 'QB'),     true);
check('RB cannot start at QB',       can_fill_slot('QB', 'RB'),     false);
check('RB fits RB1',                 can_fill_slot('RB1', 'RB'),    true);
check('WR cannot fill RB2',          can_fill_slot('RB2', 'WR'),    false);
check('TE fits TE',                  can_fill_slot('TE', 'TE'),     true);
check('RB fits FLEX',                can_fill_slot('FLEX', 'RB'),   true);
check('WR fits FLEX',                can_fill_slot('FLEX', 'WR'),   true);
check('TE fits FLEX',                can_fill_slot('FLEX', 'TE'),   true);
check('QB cannot fill FLEX',         can_fill_slot('FLEX', 'QB'),   false);
check('QB fits bench',               can_fill_slot('BENCH3', 'QB'),    true);
check('K fits K',                    can_fill_slot('K', 'K'),       true);
check('QB cannot fill K',            can_fill_slot('K', 'QB'),      false);
check('DEF fits DEF',                can_fill_slot('DEF', 'DEF'),   true);
check('K cannot fill DEF',           can_fill_slot('DEF', 'K'),     false);
check('K cannot fill FLEX',          can_fill_slot('FLEX', 'K'),    false);
check('K fits bench',                can_fill_slot('BENCH2', 'K'),  true);
check('DEF fits bench',              can_fill_slot('BENCH2', 'DEF'),true);
check('any position fits IR',        can_fill_slot('IR', 'RB'),     true);
check('empty slot is always fine',   can_fill_slot('WR1', null),    true);
check('unknown slot rejects',        can_fill_slot('BENCH8', 'QB'),    false);

// Swaps
check('WR1 <-> FLEX (WR) is legal',  can_swap('WR1', 'WR', 'FLEX', 'WR'), true);
check('QB <-> bench RB is illegal',  can_swap('QB', 'QB', 'BENCH1', 'RB'),   false);
check('QB <-> bench QB is legal',    can_swap('QB', 'QB', 'BENCH1', 'QB'),   true);
check('move starter to empty bench', can_swap('RB1', 'RB', 'BENCH5', null),  true);
check('move bench WR into empty WR2',can_swap('BENCH2', 'WR', 'WR2', null),  true);
check('IR <-> bench RB is legal',    can_swap('IR', 'RB', 'BENCH1', 'WR'), true);
check('K <-> bench K is legal',      can_swap('K', 'K', 'BENCH1', 'K'),   true);
check('K <-> bench QB is illegal',   can_swap('K', 'K', 'BENCH1', 'QB'),  false);
check('same slot is not a swap',     can_swap('QB', 'QB', 'QB', 'QB'),    false);

// Starter slots
check('QB is a starter slot',        is_starter_slot('QB'),   true);
check('FLEX is a starter slot',      is_starter_slot('FLEX'), true);
check('K is a starter slot',         is_starter_slot('K'),    true);
check('DEF is a starter slot',       is_starter_slot('DEF'),  true);
check('IR is not a starter slot',    is_starter_slot('IR'),   false);
check('BENCH1 is not a starter slot',   is_starter_slot('BENCH1'),  false);
check('BENCH8 does not exist',    in_array('BENCH8', all_slot_labels(), true), false);

// Swap targets for a sample lineup
$lineup = [
    'QB' => 'QB', 'RB1' => 'RB', 'RB2' => null, 'WR1' => 'WR', 'WR2' => 'WR', 'TE' => 'TE', 'FLEX' => 'WR',
    'BENCH1' => 'QB', 'BENCH2' => 'RB', 'BENCH3' => 'RB', 'BENCH4' => 'WR', 'BENCH5' => null, 'BENCH6' => null, 'BENCH7' => null,
    'K' => 'K', 'DEF' => 'DEF', 'IR' => null,
];
$targets = swap_targets('BENCH2', $lineup); // bench RB
check('bench RB can take RB1',       in_array('RB1', $targets, true),  true);
check('bench RB can fill empty RB2', in_array('RB2', $targets, true),  true);
check('bench RB can take FLEX',      in_array('FLEX', $targets, true), true);
check('bench RB cannot take QB',     in_array('QB', $targets, true),   false);
check('bench RB cannot take WR1',    in_array('WR1', $targets, true),  false);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);