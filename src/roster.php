<?php
declare(strict_types=1);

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
            SELECT position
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
            INSERT INTO transaction (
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
            INSERT INTO transaction (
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
