<?php
declare(strict_types=1);

/*
 * Lineup rules for a fantasy roster.
 * 17 slots, the same labels the database allows in roster_slot.slot_label:
 * QB, RB1, RB2, WR1, WR2, TE, FLEX, K, DEF, BENCH1-BENCH7, IR
 */

// Every slot label, in order.
function all_slot_labels(): array
{
    return ['QB', 'RB1', 'RB2', 'WR1', 'WR2', 'TE', 'FLEX', 'K', 'DEF',
            'BENCH1', 'BENCH2', 'BENCH3', 'BENCH4', 'BENCH5', 'BENCH6', 'BENCH7',
            'IR'];
}

// Starters are every slot except the bench and injured reserve.
function is_starter_slot(string $slot): bool
{
    return in_array($slot, all_slot_labels(), true)
        && !str_starts_with($slot, 'BENCH')
        && $slot !== 'IR';
}

// Which positions each slot accepts. Bench and IR accept any position.
function allowed_positions(string $slot): array
{
    return match (true) {
        $slot === 'QB'                 => ['QB'],
        $slot === 'RB1', $slot === 'RB2' => ['RB'],
        $slot === 'WR1', $slot === 'WR2' => ['WR'],
        $slot === 'TE'                 => ['TE'],
        $slot === 'FLEX'               => ['RB', 'WR', 'TE'],
        $slot === 'K'                  => ['K'],
        $slot === 'DEF'                => ['DEF'],
        $slot === 'IR',
        str_starts_with($slot, 'BENCH') && in_array($slot, all_slot_labels(), true)
                                       => ['QB', 'RB', 'WR', 'TE', 'K', 'DEF'],
        default                        => [], 
    };
}

// Can a player of this position sit in this slot? A null position means an empty slot.
function can_fill_slot(string $slot, ?string $position): bool
{
    if ($position === null) {
        return in_array($slot, all_slot_labels(), true);
    }
    return in_array($position, allowed_positions($slot), true);
}

// Would swapping the contents of two slots leave both of them legal?
function can_swap(string $slotA, ?string $posA, string $slotB, ?string $posB): bool
{
    if ($slotA === $slotB) {
        return false;
    }
    // The player from A goes to B, and the player from B goes to A.
    return can_fill_slot($slotB, $posA) && can_fill_slot($slotA, $posB);
}

// Given the current lineup, list the slots a player in $fromSlot could swap with.
function swap_targets(string $fromSlot, array $lineup): array
{
    $targets = [];
    foreach ($lineup as $slot => $position) {
        if (can_swap($fromSlot, $lineup[$fromSlot] ?? null, $slot, $position)) {
            $targets[] = $slot;
        }
    }
    return $targets;
}