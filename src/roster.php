<?php
declare(strict_types=1);

// Initialize weekly roster slots for a team.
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
