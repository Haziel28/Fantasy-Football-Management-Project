<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/lineup_rules.php';

$failures = 0;

// Compare actual and expected results
function check(string $name, bool $actual, bool $expected): void
{
    global $failures;

    if ($actual === $expected) {
        echo "PASS  $name\n";
    } else {
        echo "FAIL  $name\n";
        $failures++;
    }
}

// Test roster size
check('Roster has 17 slots', count(all_slot_labels()) === 17, true);

check('Roster has 9 starters', count(array_filter(
    all_slot_labels(),
    'is_starter_slot'
)) === 9, true);

// Test position eligibility
check('QB fits QB', can_fill_slot('QB', 'QB'), true);
check('RB cannot fill QB', can_fill_slot('QB', 'RB'), false);
check('RB fits RB1', can_fill_slot('RB1', 'RB'), true);
check('WR cannot fill RB2', can_fill_slot('RB2', 'WR'), false);
check('TE fits TE', can_fill_slot('TE', 'TE'), true);

check('QB fits FLEX', can_fill_slot('FLEX', 'QB'), true);
check('RB fits FLEX', can_fill_slot('FLEX', 'RB'), true);
check('WR fits FLEX', can_fill_slot('FLEX', 'WR'), true);
check('TE fits FLEX', can_fill_slot('FLEX', 'TE'), true);
check('K does not fit FLEX', can_fill_slot('FLEX', 'K'), false);
check('DEF does not fit FLEX', can_fill_slot('FLEX', 'DEF'), false);

check('K fits K', can_fill_slot('K', 'K'), true);
check('DEF fits DEF', can_fill_slot('DEF', 'DEF'), true);
check('RB cannot fill K', can_fill_slot('K', 'RB'), false);
check('K cannot fill DEF', can_fill_slot('DEF', 'K'), false);
check('QB fits IR', can_fill_slot('IR', 'QB'), true);
check('DEF fits IR', can_fill_slot('IR', 'DEF'), true);

check('QB fits bench', can_fill_slot('BENCH3', 'QB'), true);
check('K fits bench', can_fill_slot('BENCH1', 'K'), true);
check('DEF fits bench', can_fill_slot('BENCH2', 'DEF'), true);

check('Empty slot is valid', can_fill_slot('WR1', null), true);
check('Invalid slot rejected', can_fill_slot('BENCH8', 'QB'), false);
check('Invalid position rejected', can_fill_slot('FLEX', 'INVALID'), false);

// Test player swaps
check('WR and FLEX swap', can_swap('WR1', 'WR', 'FLEX', 'WR'), true);

check('QB and bench RB cannot swap',
    can_swap('QB', 'QB', 'BENCH1', 'RB'), false);

check('QB and bench QB can swap',
    can_swap('QB', 'QB', 'BENCH1', 'QB'), true);

check('Move starter to empty bench',
    can_swap('RB1', 'RB', 'BENCH5', null), true);

check('Move bench WR to empty WR2',
    can_swap('BENCH2', 'WR', 'WR2', null), true);

check('Cannot swap same slot',
    can_swap('QB', 'QB', 'QB', 'QB'), false);

// Test starting positions
check('QB is starter', is_starter_slot('QB'), true);
check('FLEX is starter', is_starter_slot('FLEX'), true);
check('K is starter', is_starter_slot('K'), true);
check('DEF is starter', is_starter_slot('DEF'), true);
check('BENCH1 is not starter', is_starter_slot('BENCH1'), false);
check('IR is not starter', is_starter_slot('IR'), false);
check('Invalid slot is not starter', is_starter_slot('BENCH8'), false);

// Create a sample lineup
$lineup = [
    'QB' => 'QB',
    'RB1' => 'RB',
    'RB2' => null,
    'WR1' => 'WR',
    'WR2' => 'WR',
    'TE' => 'TE',
    'FLEX' => 'WR',
    'K' => 'K',
    'DEF' => null,
    'BENCH1' => 'QB',
    'BENCH2' => 'RB',
    'BENCH3' => 'RB',
    'BENCH4' => 'WR',
    'BENCH5' => null,
    'BENCH6' => null,
    'BENCH7' => null,
    'IR' => null
];

// Test available swap destinations
$targets = swap_targets('BENCH2', $lineup);

check('Bench RB can take RB1',
    in_array('RB1', $targets, true), true);

check('Bench RB can fill empty RB2',
    in_array('RB2', $targets, true), true);

check('Bench RB can take FLEX',
    in_array('FLEX', $targets, true), true);

check('Bench RB cannot take QB',
    in_array('QB', $targets, true), false);

check('Bench RB cannot take WR1',
    in_array('WR1', $targets, true), false);

check('Bench RB can move to IR',
    in_array('IR', $targets, true), true);

check('Kicker cannot take DEF slot',
    in_array('DEF', swap_targets('K', $lineup), true), false);

check('Empty source has no targets',
    swap_targets('BENCH5', $lineup) === [], true);

check('Invalid source has no targets',
    swap_targets('BENCH8', $lineup) === [], true);

// Display test results
echo $failures === 0
    ? "\nAll checks passed.\n"
    : "\n$failures check(s) failed.\n";

exit($failures === 0 ? 0 : 1);