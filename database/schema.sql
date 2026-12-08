BEGIN;

CREATE TABLE account_user (
    user_id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    email VARCHAR(255) UNIQUE,
    password_hash VARCHAR(255)
);

CREATE TABLE league (
    league_id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    league_name VARCHAR(100) NOT NULL,
    season_year INT NOT NULL,
    user_id INT NOT NULL,
    invite_code VARCHAR(12) UNIQUE,

    CONSTRAINT fk_league_user
        FOREIGN KEY (user_id) REFERENCES account_user(user_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT chk_season_year
        CHECK (season_year >= 2000)
);

CREATE TABLE team (
    team_id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    team_name VARCHAR(100) NOT NULL,
    league_id INT NOT NULL,
    user_id INT NOT NULL,

    CONSTRAINT fk_team_league
        FOREIGN KEY (league_id) REFERENCES league(league_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT fk_team_user
        FOREIGN KEY (user_id) REFERENCES account_user(user_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT uq_team_id_league
        UNIQUE (team_id, league_id),

    CONSTRAINT uq_team_league_user
        UNIQUE (league_id, user_id)
);

CREATE TABLE player (
    player_id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    player_name VARCHAR(100) NOT NULL,
    nfl_team VARCHAR(50),
    jersey_number INT,
    position VARCHAR(5) NOT NULL,
    sleeper_player_id VARCHAR(50),
    gsis_id VARCHAR(20),

    CONSTRAINT chk_player_position
        CHECK (position IN ('QB', 'RB', 'WR', 'TE', 'K', 'DEF')),

    CONSTRAINT chk_jersey_number
        CHECK (jersey_number BETWEEN 0 AND 99)
);

CREATE UNIQUE INDEX idx_player_sleeper_id
ON player(sleeper_player_id);

CREATE UNIQUE INDEX idx_player_gsis_id
ON player(gsis_id);

CREATE TABLE matchup (
    matchup_number INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    league_id INT NOT NULL,
    week_number INT NOT NULL,
    team_a_id INT NOT NULL,
    team_b_id INT NOT NULL,
    result VARCHAR(20),

    CONSTRAINT fk_matchup_league
        FOREIGN KEY (league_id) REFERENCES league(league_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT fk_matchup_team_a
        FOREIGN KEY (team_a_id, league_id)
        REFERENCES team(team_id, league_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT fk_matchup_team_b
        FOREIGN KEY (team_b_id, league_id)
        REFERENCES team(team_id, league_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT chk_matchup_week
        CHECK (week_number BETWEEN 1 AND 18),

    CONSTRAINT chk_different_teams
        CHECK (team_a_id <> team_b_id),

    CONSTRAINT chk_matchup_result
        CHECK (result IN ('TEAM_A', 'TEAM_B', 'TIE'))
);

CREATE TABLE transaction (
    transaction_id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    transaction_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    transaction_type VARCHAR(10) NOT NULL,
    league_id INT NOT NULL,
    team_id INT NOT NULL,

    CONSTRAINT fk_transaction_league
        FOREIGN KEY (league_id) REFERENCES league(league_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT fk_transaction_team
        FOREIGN KEY (team_id, league_id)
        REFERENCES team(team_id, league_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT uq_transaction_id_league
        UNIQUE (transaction_id, league_id),

    CONSTRAINT chk_transaction_type
        CHECK (transaction_type IN ('ADD', 'DROP', 'TRADE'))
);

CREATE SEQUENCE transaction_line_number_seq
    START WITH 1
    INCREMENT BY 1;

CREATE TABLE transaction_line (
    transaction_id INT NOT NULL,
    line_number INT NOT NULL
        DEFAULT nextval('transaction_line_number_seq'),
    player_id INT NOT NULL,
    from_team_id INT,
    to_team_id INT,
    league_id INT NOT NULL,

    CONSTRAINT pk_transaction_line
        PRIMARY KEY (transaction_id, line_number),

    CONSTRAINT uq_transaction_player
        UNIQUE (transaction_id, player_id),

    CONSTRAINT fk_line_transaction
        FOREIGN KEY (transaction_id, league_id)
        REFERENCES transaction(transaction_id, league_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT fk_line_player
        FOREIGN KEY (player_id) REFERENCES player(player_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT fk_line_from_team
        FOREIGN KEY (from_team_id, league_id)
        REFERENCES team(team_id, league_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT fk_line_to_team
        FOREIGN KEY (to_team_id, league_id)
        REFERENCES team(team_id, league_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT chk_line_number
        CHECK (line_number > 0),

    CONSTRAINT chk_different_transaction_teams
        CHECK (
            from_team_id IS NULL
            OR to_team_id IS NULL
            OR from_team_id <> to_team_id
        ),

    CONSTRAINT chk_transaction_has_team
        CHECK (
            from_team_id IS NOT NULL
            OR to_team_id IS NOT NULL
        )
);

CREATE TABLE roster_slot (
    team_id INT NOT NULL,
    week_number INT NOT NULL,
    slot_label VARCHAR(10) NOT NULL,
    player_id INT,

    CONSTRAINT pk_roster_slot
        PRIMARY KEY (team_id, week_number, slot_label),

    CONSTRAINT fk_roster_team
        FOREIGN KEY (team_id) REFERENCES team(team_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT fk_roster_player
        FOREIGN KEY (player_id) REFERENCES player(player_id)
        ON DELETE SET NULL ON UPDATE CASCADE,

    CONSTRAINT chk_roster_week
        CHECK (week_number BETWEEN 1 AND 18),

    CONSTRAINT chk_slot_label
        CHECK (slot_label IN (
            'QB', 'RB1', 'RB2', 'WR1', 'WR2', 'TE', 'FLEX',
            'K', 'DEF',
            'BENCH1', 'BENCH2', 'BENCH3', 'BENCH4',
            'BENCH5', 'BENCH6', 'BENCH7',
            'IR'
        )),

    CONSTRAINT uq_roster_player_week
        UNIQUE (team_id, week_number, player_id)
);

CREATE TABLE player_game_stat (
    player_id INT NOT NULL,
    season_year INT NOT NULL,
    week_number INT NOT NULL,
    fantasy_points NUMERIC(6,2) NOT NULL DEFAULT 0,
    fumbles_lost INT NOT NULL DEFAULT 0,
    receptions INT NOT NULL DEFAULT 0,
    rushing_tds INT NOT NULL DEFAULT 0,
    rushing_yrds INT NOT NULL DEFAULT 0,
    receiving_tds INT NOT NULL DEFAULT 0,
    passing_yards INT NOT NULL DEFAULT 0,
    passing_tds INT NOT NULL DEFAULT 0,
    receiving_yds INT NOT NULL DEFAULT 0,
    interceptions INT NOT NULL DEFAULT 0,

    CONSTRAINT pk_player_game_stat
        PRIMARY KEY (player_id, season_year, week_number),

    CONSTRAINT fk_stat_player
        FOREIGN KEY (player_id) REFERENCES player(player_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT chk_stat_week
        CHECK (week_number BETWEEN 1 AND 18),

    CONSTRAINT chk_stat_season
        CHECK (season_year >= 2000),

    CONSTRAINT chk_stat_counts
        CHECK (
            fumbles_lost >= 0
            AND receptions >= 0
            AND rushing_tds >= 0
            AND receiving_tds >= 0
            AND passing_tds >= 0
        )
);

COMMIT;