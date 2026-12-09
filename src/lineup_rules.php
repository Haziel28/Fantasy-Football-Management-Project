<?php
declare(strict_types=1);

// Return all 14 roster slots in display order
function all_slot_labels(): array
{
    return [
        'QB', 'RB1', 'RB2', 'WR1', 'WR2', 'TE', 'FLEX',
        'BENCH1', 'BENCH2', 'BENCH3', 'BENCH4',
        'BENCH5', 'BENCH6', 'BENCH7'
    ];
}

// Determine whether a slot is a starting position
function is_starter_slot(string $slot): bool
{
    return in_array($slot, all_slot_labels(), true)
        && !str_starts_with($slot, 'BENCH');
}

// Sort roster slots in display order
function slot_order_sql(string $column = 'slot_label'): string
{
    $sql = "CASE $column";

    foreach (all_slot_labels() as $i => $label) {
        $sql .= " WHEN '" . $label . "' THEN " . ($i + 1);
    }

    return $sql . ' ELSE ' . (count(all_slot_labels()) + 1) . ' END';
}

// Return the positions allowed in each slot
function allowed_positions(string $slot): array
{
    return match (true) {
        $slot === 'QB' => ['QB'],

        $slot === 'RB1',
        $slot === 'RB2' => ['RB'],

        $slot === 'WR1',
        $slot === 'WR2' => ['WR'],

        $slot === 'TE' => ['TE'],

        $slot === 'FLEX' => ['QB', 'RB', 'WR', 'TE', 'K', 'DEF'],

        str_starts_with($slot, 'BENCH')
            && in_array($slot, all_slot_labels(), true)
            => ['QB', 'RB', 'WR', 'TE', 'K', 'DEF'],

        default => []
    };
}

// Check whether a player can occupy a slot
function can_fill_slot(string $slot, ?string $position): bool
{
    if ($position === null) {
        return in_array($slot, all_slot_labels(), true);
    }

    return in_array(
        $position,
        allowed_positions($slot),
        true
    );
}

// Check whether two slots can exchange players
function can_swap(
    string $slotA,
    ?string $posA,
    string $slotB,
    ?string $posB
): bool {
    if ($slotA === $slotB) {
        return false;
    }

    return can_fill_slot($slotB, $posA)
        && can_fill_slot($slotA, $posB);
}

// Return valid destinations for a player
function swap_targets(string $fromSlot, array $lineup): array
{
    $targets = [];

    if (!array_key_exists($fromSlot, $lineup)
        || $lineup[$fromSlot] === null) {
        return $targets;
    }

    foreach ($lineup as $slot => $position) {
        if (can_swap(
            $fromSlot,
            $lineup[$fromSlot],
            $slot,
            $position
        )) {
            $targets[] = $slot;
        }
    }

    return $targets;
}