<?php
declare(strict_types=1);

require_once __DIR__ . '/lineup_rules.php';

// Initialize weekly roster slots
function initialize_roster(PDO $pdo, int $teamId): void
{
    $stmt = $pdo->prepare("
        INSERT INTO roster_slot (
            team_id, week_number, slot_label, player_id
        )
        SELECT :team_id, w.week_number, s.slot_label, NULL
        FROM generate_series(1, 18) AS w(week_number)
        CROSS JOIN (
            VALUES
                ('QB'), ('RB1'), ('RB2'),
                ('WR1'), ('WR2'), ('TE'), ('FLEX'),
                ('BENCH1'), ('BENCH2'), ('BENCH3'),
                ('BENCH4'), ('BENCH5'), ('BENCH6'),
                ('BENCH7'), ('K'), ('DEF'), ('IR')
        ) AS s(slot_label)
        ON CONFLICT (team_id, week_number, slot_label)
        DO NOTHING
    ");

    $stmt->execute(['team_id' => $teamId]);
}

// Validate the selected week
function validate_roster_week(int $week): void
{
    if ($week < 1 || $week > 18) {
        throw new RuntimeException("Invalid week.");
    }
}

// Find the last completed matchup week
function last_completed_week(PDO $pdo, int $leagueId): int
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(MAX(week_number), 0)
        FROM matchup
        WHERE league_id = :league_id
            AND result IS NOT NULL
    ");

    $stmt->execute([
        'league_id' => $leagueId
    ]);

    return (int) $stmt->fetchColumn();
}

// The week roster moves start from: the first week not yet finalized
function current_week(PDO $pdo, int $leagueId): int
{
    return min(18, last_completed_week($pdo, $leagueId) + 1);
}

// Check whether a week can be edited
function roster_week_editable(
    PDO $pdo,
    int $leagueId,
    int $week
): bool {
    return $week >= 1
        && $week <= 18
        && $week > last_completed_week($pdo, $leagueId);
}

// Protect historical rosters
function require_editable_week(
    PDO $pdo,
    int $leagueId,
    int $week
): void {
    validate_roster_week($week);

    if (!roster_week_editable($pdo, $leagueId, $week)) {
        throw new RuntimeException(
            "This week is locked because matchups have been completed."
        );
    }
}

// Lock the league and find the user's team
function lock_roster_team(
    PDO $pdo,
    int $leagueId,
    int $userId
): int {
    $stmt = $pdo->prepare("
        SELECT league_id
        FROM league
        WHERE league_id = :league_id
        FOR UPDATE
    ");

    $stmt->execute([
        'league_id' => $leagueId
    ]);

    if ($stmt->fetchColumn() === false) {
        throw new RuntimeException("League not found.");
    }

    $stmt = $pdo->prepare("
        SELECT team_id
        FROM team
        WHERE league_id = :league_id
            AND user_id = :user_id
    ");

    $stmt->execute([
        'league_id' => $leagueId,
        'user_id' => $userId
    ]);

    $teamId = $stmt->fetchColumn();

    if ($teamId === false) {
        throw new RuntimeException(
            "You do not belong to this league."
        );
    }

    return (int) $teamId;
}

// Record a roster transaction
function record_roster_transaction(
    PDO $pdo,
    string $type,
    int $leagueId,
    int $teamId
): int {
    $stmt = $pdo->prepare("
        INSERT INTO transaction (
            transaction_type,
            league_id,
            team_id
        )
        VALUES (
            :transaction_type,
            :league_id,
            :team_id
        )
        RETURNING transaction_id
    ");

    $stmt->execute([
        'transaction_type' => $type,
        'league_id' => $leagueId,
        'team_id' => $teamId
    ]);

    return (int) $stmt->fetchColumn();
}

// Record a player movement
function record_transaction_line(
    PDO $pdo,
    int $transactionId,
    int $lineNumber,
    int $playerId,
    ?int $fromTeam,
    ?int $toTeam,
    int $leagueId
): void {
    $stmt = $pdo->prepare("
        INSERT INTO transaction_line (
            transaction_id,
            line_number,
            player_id,
            from_team_id,
            to_team_id,
            league_id
        )
        VALUES (
            :transaction_id,
            :line_number,
            :player_id,
            :from_team_id,
            :to_team_id,
            :league_id
        )
    ");

    $stmt->execute([
        'transaction_id' => $transactionId,
        'line_number' => $lineNumber,
        'player_id' => $playerId,
        'from_team_id' => $fromTeam,
        'to_team_id' => $toTeam,
        'league_id' => $leagueId
    ]);
}

// Find a player's owner in a league and week
function roster_player_owner(
    PDO $pdo,
    int $leagueId,
    int $playerId,
    int $week
): ?int {
    $stmt = $pdo->prepare("
        SELECT r.team_id
        FROM roster_slot r
        JOIN team t ON r.team_id = t.team_id
        WHERE t.league_id = :league_id
            AND r.week_number = :week_number
            AND r.player_id = :player_id
    ");

    $stmt->execute([
        'league_id' => $leagueId,
        'week_number' => $week,
        'player_id' => $playerId
    ]);

    $owners = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (count($owners) > 1) {
        throw new RuntimeException(
            "Duplicate player ownership detected in Week $week."
        );
    }

    return $owners === [] ? null : (int) $owners[0];
}

// Retrieve a player's position
function roster_player_position(
    PDO $pdo,
    int $playerId
): string {
    $stmt = $pdo->prepare("
        SELECT position
        FROM player
        WHERE player_id = :player_id
    ");

    $stmt->execute([
        'player_id' => $playerId
    ]);

    $position = $stmt->fetchColumn();

    if ($position === false) {
        throw new RuntimeException("Player not found.");
    }

    return (string) $position;
}

// Retrieve empty roster slots
function empty_roster_slots(
    PDO $pdo,
    int $teamId,
    int $week
): array {
    $stmt = $pdo->prepare("
        SELECT slot_label
        FROM roster_slot
        WHERE team_id = :team_id
            AND week_number = :week_number
            AND player_id IS NULL
            AND slot_label <> 'IR'
        ORDER BY
            CASE
                WHEN slot_label LIKE 'BENCH%' THEN 3
                WHEN slot_label = 'FLEX' THEN 2
                ELSE 1
            END,
            slot_label
        FOR UPDATE
    ");

    $stmt->execute([
        'team_id' => $teamId,
        'week_number' => $week
    ]);

    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

// Assign a player to an empty slot
function fill_roster_slot(
    PDO $pdo,
    int $teamId,
    int $week,
    string $slot,
    int $playerId
): void {
    $stmt = $pdo->prepare("
        UPDATE roster_slot
        SET player_id = :player_id
        WHERE team_id = :team_id
            AND week_number = :week_number
            AND slot_label = :slot_label
            AND player_id IS NULL
    ");

    $stmt->execute([
        'player_id' => $playerId,
        'team_id' => $teamId,
        'week_number' => $week,
        'slot_label' => $slot
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(
            "Unable to assign player in Week $week."
        );
    }
}

// Remove a player from one week
function clear_roster_player(
    PDO $pdo,
    int $teamId,
    int $week,
    int $playerId
): void {
    $stmt = $pdo->prepare("
        UPDATE roster_slot
        SET player_id = NULL
        WHERE team_id = :team_id
            AND week_number = :week_number
            AND player_id = :player_id
    ");

    $stmt->execute([
        'team_id' => $teamId,
        'week_number' => $week,
        'player_id' => $playerId
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(
            "Unable to remove player in Week $week."
        );
    }
}

// Find an eligible slot for a player
function place_roster_player(
    PDO $pdo,
    int $teamId,
    int $week,
    int $playerId,
    string $position
): void {
    $slots = empty_roster_slots(
        $pdo,
        $teamId,
        $week
    );

    foreach ($slots as $slot) {
        if (can_fill_slot($slot, $position)) {
            fill_roster_slot(
                $pdo,
                $teamId,
                $week,
                $slot,
                $playerId
            );

            return;
        }
    }

    throw new RuntimeException(
        "No eligible roster slots available in Week $week."
    );
}

// Add a player to current and future weeks
function add_player(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $playerId,
    int $week
): void {
    validate_roster_week($week);

    try {
        $pdo->beginTransaction();

        $teamId = lock_roster_team(
            $pdo,
            $leagueId,
            $userId
        );

        require_editable_week(
            $pdo,
            $leagueId,
            $week
        );

        $position = roster_player_position(
            $pdo,
            $playerId
        );

        $owner = roster_player_owner(
            $pdo,
            $leagueId,
            $playerId,
            $week
        );

        if ($owner !== null) {
            throw new RuntimeException(
                "This player is already rostered."
            );
        }

        // Update all remaining weeks
        for ($w = $week; $w <= 18; $w++) {
            $owner = roster_player_owner(
                $pdo,
                $leagueId,
                $playerId,
                $w
            );

            if ($owner === $teamId) {
                continue;
            }

            if ($owner !== null) {
                throw new RuntimeException(
                    "This player belongs to another team in Week $w."
                );
            }

            place_roster_player(
                $pdo,
                $teamId,
                $w,
                $playerId,
                $position
            );
        }

        // Record one ADD transaction
        $transactionId = record_roster_transaction(
            $pdo,
            'ADD',
            $leagueId,
            $teamId
        );

        record_transaction_line(
            $pdo,
            $transactionId,
            1,
            $playerId,
            null,
            $teamId,
            $leagueId
        );

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// Drop a player from current and future weeks
function drop_player(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $playerId,
    int $week
): void {
    validate_roster_week($week);

    try {
        $pdo->beginTransaction();

        $teamId = lock_roster_team(
            $pdo,
            $leagueId,
            $userId
        );

        require_editable_week(
            $pdo,
            $leagueId,
            $week
        );

        $owner = roster_player_owner(
            $pdo,
            $leagueId,
            $playerId,
            $week
        );

        if ($owner !== $teamId) {
            throw new RuntimeException(
                "This player is not on your roster."
            );
        }

        // Remove the player from remaining weeks
        for ($w = $week; $w <= 18; $w++) {
            $owner = roster_player_owner(
                $pdo,
                $leagueId,
                $playerId,
                $w
            );

            if ($owner === null) {
                continue;
            }

            if ($owner !== $teamId) {
                throw new RuntimeException(
                    "Player ownership conflicts in Week $w."
                );
            }

            clear_roster_player(
                $pdo,
                $teamId,
                $w,
                $playerId
            );
        }

        // Record one DROP transaction
        $transactionId = record_roster_transaction(
            $pdo,
            'DROP',
            $leagueId,
            $teamId
        );

        record_transaction_line(
            $pdo,
            $transactionId,
            1,
            $playerId,
            $teamId,
            null,
            $leagueId
        );

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// Find valid slots for incoming players
function assign_to_slots(
    array $slots,
    array $positions
): ?array {
    $playerIds = array_keys($positions);

    $place = function (
        int $index,
        array $freeSlots,
        array $result
    ) use (&$place, $playerIds, $positions): ?array {
        if ($index === count($playerIds)) {
            return $result;
        }

        $playerId = $playerIds[$index];

        foreach ($freeSlots as $key => $slot) {
            if (!can_fill_slot(
                $slot,
                $positions[$playerId]
            )) {
                continue;
            }

            $remaining = $freeSlots;
            unset($remaining[$key]);

            $found = $place(
                $index + 1,
                $remaining,
                $result + [$playerId => $slot]
            );

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    };

    return $place(0, $slots, []);
}

// Trade players between teams
function trade_players(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $otherTeamId,
    array $givePlayerIds,
    array $getPlayerIds,
    int $week
): void {
    validate_roster_week($week);

    $give = array_values(array_unique(
        array_map('intval', $givePlayerIds)
    ));

    $get = array_values(array_unique(
        array_map('intval', $getPlayerIds)
    ));

    if (!$give || !$get) {
        throw new RuntimeException(
            "Pick at least one player from each team."
        );
    }

    if (min($give) <= 0 || min($get) <= 0) {
        throw new RuntimeException("Invalid player.");
    }

    if (count($give) !== count($get)) {
        throw new RuntimeException(
            "Both teams must trade the same number of players."
        );
    }

    if (count($give) > 5) {
        throw new RuntimeException(
            "A trade can include at most 5 players per team."
        );
    }

    if (array_intersect($give, $get)) {
        throw new RuntimeException(
            "Invalid trade players."
        );
    }

    try {
        $pdo->beginTransaction();

        $myTeamId = lock_roster_team(
            $pdo,
            $leagueId,
            $userId
        );

        require_editable_week(
            $pdo,
            $leagueId,
            $week
        );

        if ($otherTeamId === $myTeamId) {
            throw new RuntimeException(
                "You cannot trade with your own team."
            );
        }

        // Verify the other team
        $stmt = $pdo->prepare("
            SELECT team_id
            FROM team
            WHERE team_id = :team_id
                AND league_id = :league_id
        ");

        $stmt->execute([
            'team_id' => $otherTeamId,
            'league_id' => $leagueId
        ]);

        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException(
                "That team is not in this league."
            );
        }

        // Retrieve player positions
        $givePositions = [];
        $getPositions = [];

        foreach ($give as $playerId) {
            $givePositions[$playerId] =
                roster_player_position($pdo, $playerId);
        }

        foreach ($get as $playerId) {
            $getPositions[$playerId] =
                roster_player_position($pdo, $playerId);
        }

        // Transfer players for all remaining weeks
        for ($w = $week; $w <= 18; $w++) {

            // Verify outgoing player ownership
            foreach ($give as $playerId) {
                $owner = roster_player_owner(
                    $pdo,
                    $leagueId,
                    $playerId,
                    $w
                );

                if ($owner !== $myTeamId) {
                    throw new RuntimeException(
                        "Outgoing player ownership conflicts in Week $w."
                    );
                }
            }

            // Verify incoming player ownership
            foreach ($get as $playerId) {
                $owner = roster_player_owner(
                    $pdo,
                    $leagueId,
                    $playerId,
                    $w
                );

                if ($owner !== $otherTeamId) {
                    throw new RuntimeException(
                        "Incoming player ownership conflicts in Week $w."
                    );
                }
            }

            // Remove outgoing players
            foreach ($give as $playerId) {
                clear_roster_player(
                    $pdo,
                    $myTeamId,
                    $w,
                    $playerId
                );
            }

            foreach ($get as $playerId) {
                clear_roster_player(
                    $pdo,
                    $otherTeamId,
                    $w,
                    $playerId
                );
            }

            // Find valid slots for both teams
            $myAssign = assign_to_slots(
                empty_roster_slots($pdo, $myTeamId, $w),
                $getPositions
            );

            $theirAssign = assign_to_slots(
                empty_roster_slots($pdo, $otherTeamId, $w),
                $givePositions
            );

            if ($myAssign === null || $theirAssign === null) {
                throw new RuntimeException(
                    "Traded players do not fit available slots in Week $w."
                );
            }

            // Assign incoming players
            foreach ($myAssign as $playerId => $slot) {
                fill_roster_slot(
                    $pdo,
                    $myTeamId,
                    $w,
                    $slot,
                    (int) $playerId
                );
            }

            foreach ($theirAssign as $playerId => $slot) {
                fill_roster_slot(
                    $pdo,
                    $otherTeamId,
                    $w,
                    $slot,
                    (int) $playerId
                );
            }
        }

        // Record one TRADE transaction
        $transactionId = record_roster_transaction(
            $pdo,
            'TRADE',
            $leagueId,
            $myTeamId
        );

        $lineNumber = 1;

        foreach ($give as $playerId) {
            record_transaction_line(
                $pdo,
                $transactionId,
                $lineNumber++,
                $playerId,
                $myTeamId,
                $otherTeamId,
                $leagueId
            );
        }

        foreach ($get as $playerId) {
            record_transaction_line(
                $pdo,
                $transactionId,
                $lineNumber++,
                $playerId,
                $otherTeamId,
                $myTeamId,
                $leagueId
            );
        }

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// Move or swap players for one week
function swap_players(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $week,
    string $fromSlot,
    string $toSlot
): void {
    validate_roster_week($week);

    if (
        !in_array($fromSlot, all_slot_labels(), true)
        || !in_array($toSlot, all_slot_labels(), true)
        || $fromSlot === $toSlot
    ) {
        throw new RuntimeException(
            "Invalid roster slots."
        );
    }

    try {
        $pdo->beginTransaction();

        $teamId = lock_roster_team(
            $pdo,
            $leagueId,
            $userId
        );

        require_editable_week(
            $pdo,
            $leagueId,
            $week
        );

        // Retrieve both slots
        $stmt = $pdo->prepare("
            SELECT
                r.slot_label,
                r.player_id,
                p.position
            FROM roster_slot r
            LEFT JOIN player p
                ON r.player_id = p.player_id
            WHERE r.team_id = :team_id
                AND r.week_number = :week_number
                AND r.slot_label IN (:from_slot, :to_slot)
            FOR UPDATE OF r
        ");

        $stmt->execute([
            'team_id' => $teamId,
            'week_number' => $week,
            'from_slot' => $fromSlot,
            'to_slot' => $toSlot
        ]);

        $slots = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slots[$row['slot_label']] = $row;
        }

        if (!isset($slots[$fromSlot], $slots[$toSlot])) {
            throw new RuntimeException(
                "Roster slots not found."
            );
        }

        $fromPlayer = $slots[$fromSlot]['player_id'];
        $toPlayer = $slots[$toSlot]['player_id'];

        if ($fromPlayer === null) {
            throw new RuntimeException(
                "Source slot is empty."
            );
        }

        if (!can_swap(
            $fromSlot,
            $slots[$fromSlot]['position'],
            $toSlot,
            $slots[$toSlot]['position']
        )) {
            throw new RuntimeException(
                "These players cannot swap positions."
            );
        }

        // Clear both slots before swapping
        $stmt = $pdo->prepare("
            UPDATE roster_slot
            SET player_id = NULL
            WHERE team_id = :team_id
                AND week_number = :week_number
                AND slot_label IN (:from_slot, :to_slot)
        ");

        $stmt->execute([
            'team_id' => $teamId,
            'week_number' => $week,
            'from_slot' => $fromSlot,
            'to_slot' => $toSlot
        ]);

        // Move the first player
        fill_roster_slot(
            $pdo,
            $teamId,
            $week,
            $toSlot,
            (int) $fromPlayer
        );

        // Move the second player if present
        if ($toPlayer !== null) {
            fill_roster_slot(
                $pdo,
                $teamId,
                $week,
                $fromSlot,
                (int) $toPlayer
            );
        }

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}