<?php
declare(strict_types=1);

require_once __DIR__ . '/lineup_rules.php';
require_once __DIR__ . '/lineup_rules.php';

// Initialize weekly roster slots
function initialize_roster(PDO $pdo, int $teamId): void
{
    $stmt = $pdo->prepare("
        INSERT INTO roster_slot (
            team_id,
            week_number,
            slot_label,
            player_id
        )
        SELECT
            :team_id,
            w.week_number,
            s.slot_label,
            NULL
        FROM generate_series(1, 18) AS w(week_number)
        CROSS JOIN (
            VALUES
                ('QB'),
                ('RB1'),
                ('RB2'),
                ('WR1'),
                ('WR2'),
                ('TE'),
                ('FLEX'),
                ('BENCH1'),
                ('BENCH2'),
                ('BENCH3'),
                ('BENCH4'),
                ('BENCH5'),
                ('BENCH6'),
                ('BENCH7')
        ) AS s(slot_label)
        ON CONFLICT (team_id, week_number, slot_label)
        DO NOTHING
    ");

    $stmt->execute([
        'team_id' => $teamId
    ]);
}

// Add a player and record the transaction
function add_player(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $playerId,
    int $week
): void {
    if ($week < 1 || $week > 18) {
        throw new RuntimeException("Invalid week.");
    }

    try {
        $pdo->beginTransaction();

        // Lock the league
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

        // Find the user's team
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

        // Verify the player exists
        $stmt = $pdo->prepare("
            SELECT player_position
            FROM player
            WHERE player_id = :player_id
                AND sleeper_player_id IS NOT NULL
        ");

        $stmt->execute([
            'player_id' => $playerId
        ]);

        $position = $stmt->fetchColumn();

        if ($position === false) {
            throw new RuntimeException("Player not found.");
        }

        // Check player availability
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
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

        if ((int) $stmt->fetchColumn() > 0) {
            throw new RuntimeException(
                "This player is already rostered."
            );
        }

        // Find an eligible empty slot
        $stmt = $pdo->prepare("
            SELECT slot_label
            FROM roster_slot
            WHERE team_id = :team_id
                AND week_number = :week_number
                AND player_id IS NULL
                AND (
                    slot_label LIKE :position
                    OR slot_label = 'FLEX'
                    OR slot_label LIKE 'BENCH%'
                )
            ORDER BY
                CASE
                    WHEN slot_label LIKE 'BENCH%' THEN 3
                    WHEN slot_label = 'FLEX' THEN 2
                    ELSE 1
                END,
                slot_label
            LIMIT 1
        ");

        $stmt->execute([
            'team_id' => $teamId,
            'week_number' => $week,
            'position' => $position . '%'
        ]);

        $slot = $stmt->fetchColumn();

        if ($slot === false) {
            throw new RuntimeException(
                "No eligible roster slots available."
            );
        }

        // Assign the player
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
                "Unable to assign player."
            );
        }

        // Record the addition
        $stmt = $pdo->prepare("
            INSERT INTO league_transaction (
                transaction_type,
                league_id,
                team_id
            )
            VALUES (
                'ADD',
                :league_id,
                :team_id
            )
            RETURNING transaction_id
        ");

        $stmt->execute([
            'league_id' => $leagueId,
            'team_id' => $teamId
        ]);

        $transactionId = $stmt->fetchColumn();

        // Record the player and receiving team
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
                1,
                :player_id,
                NULL,
                :team_id,
                :league_id
            )
        ");

        $stmt->execute([
            'transaction_id' => $transactionId,
            'player_id' => $playerId,
            'team_id' => $teamId,
            'league_id' => $leagueId
        ]);

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// Drop a player and record the transaction
function drop_player(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $playerId,
    int $week
): void {
    if ($week < 1 || $week > 18) {
        throw new RuntimeException("Invalid week.");
    }

    try {
        $pdo->beginTransaction();

        // Lock the league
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

        // Find the user's team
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

        // Remove the player from the roster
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
                "This player is not on your roster."
            );
        }

        // Record the drop
        $stmt = $pdo->prepare("
            INSERT INTO league_transaction (
                transaction_type,
                league_id,
                team_id
            )
            VALUES (
                'DROP',
                :league_id,
                :team_id
            )
            RETURNING transaction_id
        ");

        $stmt->execute([
            'league_id' => $leagueId,
            'team_id' => $teamId
        ]);

        $transactionId = $stmt->fetchColumn();

        // Record the player and releasing team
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
                1,
                :player_id,
                :team_id,
                NULL,
                :league_id
            )
        ");

        $stmt->execute([
            'transaction_id' => $transactionId,
            'player_id' => $playerId,
            'team_id' => $teamId,
            'league_id' => $leagueId
        ]);

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// Find a legal way to put incoming players into the slots that were just freed.
// $slots is a list of slot labels, $positions maps player_id => position.
// Returns player_id => slot_label, or null if some player would not fit.
function assign_to_slots(array $slots, array $positions): ?array
{
    $playerIds = array_keys($positions);

    $place = function (int $index, array $freeSlots, array $result) use (&$place, $playerIds, $positions): ?array {
        if ($index === count($playerIds)) {
            return $result;
        }

        $playerId = $playerIds[$index];

        foreach ($freeSlots as $key => $slot) {
            if (!can_fill_slot($slot, $positions[$playerId])) {
                continue;
            }

            $remaining = $freeSlots;
            unset($remaining[$key]);

            $found = $place($index + 1, $remaining, $result + [$playerId => $slot]);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    };

    return $place(0, $slots, []);
}

// Trade players between the user's team and another team in the same league.
// Both sides send the same number of players. The trade happens right away.
function trade_players(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $otherTeamId,
    array $givePlayerIds,
    array $getPlayerIds,
    int $week
): void {
    if ($week < 1 || $week > 18) {
        throw new RuntimeException("Invalid week.");
    }

    $give = array_values(array_unique(array_map('intval', $givePlayerIds)));
    $get = array_values(array_unique(array_map('intval', $getPlayerIds)));

    if (count($give) === 0 || count($get) === 0) {
        throw new RuntimeException("Pick at least one player from each team.");
    }

    if (count($give) !== count($get)) {
        throw new RuntimeException("Both teams must trade the same number of players.");
    }

    if (count($give) > 5) {
        throw new RuntimeException("A trade can include at most 5 players per team.");
    }

    try {
        $pdo->beginTransaction();

        // Lock the league
        $stmt = $pdo->prepare("
            SELECT league_id
            FROM league
            WHERE league_id = :league_id
            FOR UPDATE
        ");

        $stmt->execute(['league_id' => $leagueId]);

        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException("League not found.");
        }

        // Find the user's team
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

        $myTeamId = $stmt->fetchColumn();

        if ($myTeamId === false) {
            throw new RuntimeException("You do not belong to this league.");
        }

        $myTeamId = (int) $myTeamId;

        // The other team must be a different team in the same league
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
            throw new RuntimeException("That team is not in this league.");
        }

        if ($otherTeamId === $myTeamId) {
            throw new RuntimeException("You cannot trade with your own team.");
        }

        // Look up where each traded player sits this week
        $lookup = function (int $teamId, array $playerIds) use ($pdo, $week): array {
            $marks = implode(',', array_fill(0, count($playerIds), '?'));

            $stmt = $pdo->prepare("
                SELECT r.player_id, r.slot_label, p.player_position
                FROM roster_slot r
                JOIN player p ON p.player_id = r.player_id
                WHERE r.team_id = ?
                    AND r.week_number = ?
                    AND r.player_id IN ($marks)
            ");

            $stmt->execute(array_merge([$teamId, $week], $playerIds));

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };

        $mine = $lookup($myTeamId, $give);
        $theirs = $lookup($otherTeamId, $get);

        if (count($mine) !== count($give)) {
            throw new RuntimeException("One of the players you are sending is not on your roster.");
        }

        if (count($theirs) !== count($get)) {
            throw new RuntimeException("One of the players you want is not on that team's roster.");
        }

        // Each incoming player takes a slot freed by an outgoing player
        $mySlots = array_column($mine, 'slot_label');
        $theirSlots = array_column($theirs, 'slot_label');

        $incomingToMe = array_column($theirs, 'player_position', 'player_id');
        $incomingToThem = array_column($mine, 'player_position', 'player_id');

        $myAssign = assign_to_slots($mySlots, $incomingToMe);
        $theirAssign = assign_to_slots($theirSlots, $incomingToThem);

        if ($myAssign === null || $theirAssign === null) {
            throw new RuntimeException(
                "Those players do not fit the open lineup slots. Try trading players at the same position, or bench players."
            );
        }

        // Empty the old slots first so the unique player-per-week rule is never broken
        $clear = $pdo->prepare("
            UPDATE roster_slot
            SET player_id = NULL
            WHERE team_id = :team_id
                AND week_number = :week_number
                AND slot_label = :slot_label
                AND player_id = :player_id
        ");

        foreach ($mine as $row) {
            $clear->execute([
                'team_id' => $myTeamId,
                'week_number' => $week,
                'slot_label' => $row['slot_label'],
                'player_id' => $row['player_id']
            ]);
        }

        foreach ($theirs as $row) {
            $clear->execute([
                'team_id' => $otherTeamId,
                'week_number' => $week,
                'slot_label' => $row['slot_label'],
                'player_id' => $row['player_id']
            ]);
        }

        // Put the incoming players in
        $fill = $pdo->prepare("
            UPDATE roster_slot
            SET player_id = :player_id
            WHERE team_id = :team_id
                AND week_number = :week_number
                AND slot_label = :slot_label
                AND player_id IS NULL
        ");

        foreach ([[$myTeamId, $myAssign], [$otherTeamId, $theirAssign]] as [$teamId, $assign]) {
            foreach ($assign as $playerId => $slot) {
                $fill->execute([
                    'player_id' => $playerId,
                    'team_id' => $teamId,
                    'week_number' => $week,
                    'slot_label' => $slot
                ]);

                if ($fill->rowCount() !== 1) {
                    throw new RuntimeException("Unable to complete the trade.");
                }
            }
        }

        // Record the trade, made by the user's team
        $stmt = $pdo->prepare("
            INSERT INTO league_transaction (
                transaction_type,
                league_id,
                team_id
            )
            VALUES (
                'TRADE',
                :league_id,
                :team_id
            )
            RETURNING transaction_id
        ");

        $stmt->execute([
            'league_id' => $leagueId,
            'team_id' => $myTeamId
        ]);

        $transactionId = $stmt->fetchColumn();

        // One line per player moved
        $line = $pdo->prepare("
            INSERT INTO transaction_line (
                transaction_id,
                player_id,
                from_team_id,
                to_team_id,
                league_id
            )
            VALUES (
                :transaction_id,
                :player_id,
                :from_team_id,
                :to_team_id,
                :league_id
            )
        ");

        foreach ($give as $playerId) {
            $line->execute([
                'transaction_id' => $transactionId,
                'player_id' => $playerId,
                'from_team_id' => $myTeamId,
                'to_team_id' => $otherTeamId,
                'league_id' => $leagueId
            ]);
        }

        foreach ($get as $playerId) {
            $line->execute([
                'transaction_id' => $transactionId,
                'player_id' => $playerId,
                'from_team_id' => $otherTeamId,
                'to_team_id' => $myTeamId,
                'league_id' => $leagueId
            ]);
        }

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

 // Move or swap players between roster slots
function swap_players(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $week,
    string $fromSlot,
    string $toSlot
): void {
    if ($week < 1 || $week > 18) {
        throw new RuntimeException("Invalid week.");
    }

    if (
        !in_array($fromSlot, all_slot_labels(), true)
        || !in_array($toSlot, all_slot_labels(), true)
        || $fromSlot === $toSlot
    ) {
        throw new RuntimeException("Invalid roster slots.");
    }

    try {
        $pdo->beginTransaction();

        // Lock the league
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

        // Find the user's team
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

        // Retrieve both roster slots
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
            throw new RuntimeException("Roster slots not found.");
        }

        $fromPlayer = $slots[$fromSlot]['player_id'];
        $toPlayer = $slots[$toSlot]['player_id'];

        $fromPosition = $slots[$fromSlot]['position'];
        $toPosition = $slots[$toSlot]['position'];

        if ($fromPlayer === null) {
            throw new RuntimeException("Source slot is empty.");
        }

        // Validate both player positions
        if (!can_swap(
            $fromSlot,
            $fromPosition,
            $toSlot,
            $toPosition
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

        // Assign players to their new slots
        $stmt = $pdo->prepare("
            UPDATE roster_slot
            SET player_id = :player_id
            WHERE team_id = :team_id
                AND week_number = :week_number
                AND slot_label = :slot_label
        ");

        $stmt->execute([
            'player_id' => $fromPlayer,
            'team_id' => $teamId,
            'week_number' => $week,
            'slot_label' => $toSlot
        ]);

        $stmt->execute([
            'player_id' => $toPlayer,
            'team_id' => $teamId,
            'week_number' => $week,
            'slot_label' => $fromSlot
        ]);

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}
