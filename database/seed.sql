BEGIN;

-- Sample players
INSERT INTO player (
    player_id,
    nfl_team,
    jersey_number,
    player_name,
    position
)
OVERRIDING SYSTEM VALUE
VALUES
    (254, 'Sample Team', 5, 'Mike Evans', 'WR'),
    (122, 'Seahawks', 11, 'Jaxon Smith-Njigba', 'WR'),
    (111, 'Seahawks', NULL, 'Seattle', 'DEF'),
    (123, 'Sample Team', NULL, 'Sample Quarterback', 'QB'),
    (120, 'Sample Team', NULL, 'Sample Running Back', 'RB'),
    (121, 'Sample Team', NULL, 'Sample Tight End', 'TE');

-- Sample users
INSERT INTO account_user (
    user_id,
    username
)
OVERRIDING SYSTEM VALUE
VALUES
    (20, 'davidbeltran'),
    (21, 'markuspersson'),
    (22, 'janeausten');

-- Sample leagues
INSERT INTO league (
    league_id,
    league_name,
    season_year,
    user_id,
    invite_code
)
OVERRIDING SYSTEM VALUE
VALUES
    (9, 'Bennys League', 2026, 20, 'SAMPLE000009'),
    (8, 'TDs and Fantasies', 2026, 21, 'SAMPLE000008'),
    (7, 'Bengal Family', 2026, 22, 'SAMPLE000007');

-- Sample teams
INSERT INTO team (
    team_id,
    team_name,
    league_id,
    user_id
)
OVERRIDING SYSTEM VALUE
VALUES
    (901, 'Dangerous Dave', 9, 20),
    (902, 'Notch', 9, 21),
    (903, 'Pride and Prejudice', 9, 22),
    (801, 'Notch', 8, 21),
    (802, 'Dangerous Dave', 8, 20),
    (701, 'Pride and Prejudice', 7, 22),
    (702, 'Notch', 7, 21);

-- Sample matchups
INSERT INTO matchup (
    matchup_number,
    league_id,
    week_number,
    team_a_id,
    team_b_id
)
OVERRIDING SYSTEM VALUE
VALUES
    (1, 9, 1, 901, 902),
    (2, 9, 2, 902, 903),
    (3, 9, 3, 903, 901);

-- Sample transactions
INSERT INTO transaction (
    transaction_id,
    transaction_date,
    transaction_type,
    league_id,
    team_id
)
OVERRIDING SYSTEM VALUE
VALUES
    (1, '2026-09-03 10:15:00', 'ADD', 9, 901),
    (2, '2026-09-10 14:30:00', 'DROP', 9, 902),
    (3, '2026-09-17 09:00:00', 'TRADE', 9, 901),
    (4, '2026-09-24 18:45:00', 'ADD', 9, 903);

-- Sample transaction lines
INSERT INTO transaction_line (
    transaction_id,
    line_number,
    player_id,
    league_id,
    from_team_id,
    to_team_id
)
VALUES
    (1, 1, 123, 9, NULL, 901),
    (2, 1, 254, 9, 902, NULL),
    (3, 1, 120, 9, 901, 902),
    (3, 2, 121, 9, 902, 901),
    (4, 1, 122, 9, NULL, 903);

-- Sample starting rosters
INSERT INTO roster_slot (
    slot_label,
    week_number,
    team_id,
    player_id
)
VALUES
    ('QB', 1, 901, 123),
    ('RB1', 1, 901, 120),
    ('TE', 1, 902, 121),
    ('WR1', 1, 902, 254),
    ('WR1', 1, 903, 122);

-- Initialize remaining roster slots
INSERT INTO roster_slot (
    team_id,
    week_number,
    slot_label
)
SELECT
    t.team_id,
    w.week_number,
    s.slot_label
FROM team t
CROSS JOIN generate_series(1, 18) AS w(week_number)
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
DO NOTHING;

-- Sample weekly statistics
INSERT INTO player_game_stat (
    season_year,
    week_number,
    player_id,
    fumbles_lost,
    receptions,
    rushing_tds,
    rushing_yrds,
    passing_yards,
    passing_tds,
    receiving_tds
)
VALUES
    (2026, 1, 123, 1, 0, 0, 8, 245, 2, 0),
    (2026, 1, 121, 0, 6, 0, 0, 0, 0, 1),
    (2026, 1, 120, 0, 3, 1, 78, 0, 0, 0),
    (2026, 1, 254, 0, 7, 0, 0, 0, 0, 1),
    (2026, 1, 122, 1, 9, 0, 0, 0, 0, 0),
    (2026, 1, 111, 0, 0, 0, 0, 0, 0, 0),
    (2026, 2, 123, 0, 0, 0, 5, 198, 1, 0),
    (2026, 2, 121, 0, 4, 0, 0, 0, 0, 0),
    (2026, 2, 120, 0, 2, 0, 64, 0, 0, 0),
    (2026, 2, 254, 1, 5, 0, 0, 0, 0, 0),
    (2026, 2, 122, 0, 8, 0, 0, 0, 0, 1);

-- Calculate sample PPR points
UPDATE player_game_stat
SET fantasy_points =
    passing_yards * 0.04
    + passing_tds * 4
    + rushing_yrds * 0.1
    + receiving_yds * 0.1
    + rushing_tds * 6
    + receiving_tds * 6
    + receptions
    - fumbles_lost * 2
    - interceptions * 2;

-- Reset identity sequences
SELECT setval(
    pg_get_serial_sequence('player', 'player_id'),
    (SELECT MAX(player_id) FROM player)
);

SELECT setval(
    pg_get_serial_sequence('account_user', 'user_id'),
    (SELECT MAX(user_id) FROM account_user)
);

SELECT setval(
    pg_get_serial_sequence('league', 'league_id'),
    (SELECT MAX(league_id) FROM league)
);

SELECT setval(
    pg_get_serial_sequence('team', 'team_id'),
    (SELECT MAX(team_id) FROM team)
);

SELECT setval(
    pg_get_serial_sequence('matchup', 'matchup_number'),
    (SELECT MAX(matchup_number) FROM matchup)
);

SELECT setval(
    pg_get_serial_sequence('transaction', 'transaction_id'),
    (SELECT MAX(transaction_id) FROM transaction)
);

SELECT setval(
    'transaction_line_number_seq',
    (SELECT MAX(line_number) FROM transaction_line)
);

COMMIT;