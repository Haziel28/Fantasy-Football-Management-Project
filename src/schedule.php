<?php
declare(strict_types=1);

require_once __DIR__ . '/roster.php';

// Matchup schedule and weekly scoring.
// Uses the Matchup, Team, Roster_Slot and Player_Game_Stat tables.

// Fantasy weeks in the regular season schedule.
const SCHEDULE_WEEKS = 14;

// Matchups for one league and week, each with both teams' scores.
// A team's score is the fantasy points of its starters (every slot except BENCH and IR).
function league_matchups(PDO $pdo, int $leagueId, int $week, int $seasonYear): array
{
    $stmt = $pdo->prepare("
        WITH scores AS (
            SELECT
                r.team_id,
                SUM(s.fantasy_points) AS points
            FROM roster_slot r
            JOIN player_game_stat s
                ON s.player_id = r.player_id
                AND s.season_year = :season_year
                AND s.week_number = r.week_number
            WHERE r.week_number = :score_week
                AND r.player_id IS NOT NULL
                AND r.slot_label NOT LIKE 'BENCH%'
                AND r.slot_label <> 'IR'
            GROUP BY r.team_id
        )
        SELECT
            m.matchup_number,
            m.result,
            m.team_a_id,
            ta.team_name AS team_a_name,
            COALESCE(sa.points, 0) AS team_a_score,
            m.team_b_id,
            tb.team_name AS team_b_name,
            COALESCE(sb.points, 0) AS team_b_score
        FROM matchup m
        JOIN team ta ON ta.team_id = m.team_a_id AND ta.league_id = m.league_id
        JOIN team tb ON tb.team_id = m.team_b_id AND tb.league_id = m.league_id
        LEFT JOIN scores sa ON sa.team_id = m.team_a_id
        LEFT JOIN scores sb ON sb.team_id = m.team_b_id
        WHERE m.league_id = :league_id
            AND m.week_number = :matchup_week
        ORDER BY m.matchup_number
    ");

    $stmt->execute([
        'season_year' => $seasonYear,
        'score_week' => $week,
        'league_id' => $leagueId,
        'matchup_week' => $week
    ]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// True if the league already has a schedule.
function league_has_schedule(PDO $pdo, int $leagueId): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM matchup
        WHERE league_id = :league_id
    ");

    $stmt->execute(['league_id' => $leagueId]);

    return (int) $stmt->fetchColumn() > 0;
}

// True if this user created the league.
function is_league_creator(PDO $pdo, int $leagueId, int $userId): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM league
        WHERE league_id = :league_id
            AND user_id = :user_id
    ");

    $stmt->execute([
        'league_id' => $leagueId,
        'user_id' => $userId
    ]);

    return (int) $stmt->fetchColumn() > 0;
}

// Round-robin pairings for one round (circle method).
// $teamIds may contain null as a "bye" placeholder when the team count is odd.
// Returns a list of [teamA, teamB] pairs that do not include the bye.
function round_robin_pairs(array $teamIds, int $round): array
{
    $count = count($teamIds);
    $first = $teamIds[0];
    $rest = array_slice($teamIds, 1);

    // Rotate everyone except the first team by $round places.
    $shift = $round % ($count - 1);
    $split = count($rest) - $shift;
    $rest = array_merge(array_slice($rest, $split), array_slice($rest, 0, $split));
    $order = array_merge([$first], $rest);

    $pairs = [];

    for ($i = 0; $i < intdiv($count, 2); $i++) {
        $a = $order[$i];
        $b = $order[$count - 1 - $i];

        if ($a === null || $b === null) {
            continue;
        }

        // Alternate who is listed first so teams are not always team A.
        $pairs[] = ($round % 2 === 0) ? [$a, $b] : [$b, $a];
    }

    return $pairs;
}

// Create a round-robin schedule for the league. Only the league's creator can do this,
// and only while the league has no matchups yet.
function generate_schedule(PDO $pdo, int $leagueId, int $userId, int $weeks = SCHEDULE_WEEKS): void
{

    if ($weeks < 1 || $weeks > SCHEDULE_WEEKS) {
    throw new RuntimeException("Invalid schedule length.");
}
    try {
        $pdo->beginTransaction();

        // Lock the league so two requests cannot both create a schedule.
        $stmt = $pdo->prepare("
            SELECT user_id
            FROM league
            WHERE league_id = :league_id
            FOR UPDATE
        ");

        $stmt->execute(['league_id' => $leagueId]);
        $creatorId = $stmt->fetchColumn();

        if ($creatorId === false) {
            throw new RuntimeException("League not found.");
        }

        if ((int) $creatorId !== $userId) {
            throw new RuntimeException("Only the league creator can create the schedule.");
        }

        if (league_has_schedule($pdo, $leagueId)) {
            throw new RuntimeException("This league already has a schedule.");
        }

        $stmt = $pdo->prepare("
            SELECT team_id
            FROM team
            WHERE league_id = :league_id
            ORDER BY team_id
        ");

        $stmt->execute(['league_id' => $leagueId]);
        $teamIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        if (count($teamIds) < 2) {
            throw new RuntimeException("A league needs at least 2 teams to make a schedule.");
        }

        // With an odd number of teams, one team sits out each week (a bye).
        if (count($teamIds) % 2 === 1) {
            $teamIds[] = null;
        }

        $insert = $pdo->prepare("
            INSERT INTO matchup (league_id, week_number, team_a_id, team_b_id)
            VALUES (:league_id, :week_number, :team_a_id, :team_b_id)
        ");

        for ($week = 1; $week <= $weeks; $week++) {
            foreach (round_robin_pairs($teamIds, $week - 1) as [$a, $b]) {
                $insert->execute([
                    'league_id' => $leagueId,
                    'week_number' => $week,
                    'team_a_id' => $a,
                    'team_b_id' => $b
                ]);
            }
        }

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// Finalize a week: record each matchup's winner and lock the week's rosters.
// League creator only, and only the next unfinished week, in order.
function finalize_week(
    PDO $pdo,
    int $leagueId,
    int $userId,
    int $seasonYear,
    int $week
): void {
    try {
        $pdo->beginTransaction();

        // Lock the league row so two finalizations cannot overlap
        $stmt = $pdo->prepare("
            SELECT user_id, season_year FROM league
            WHERE league_id = :league_id
            FOR UPDATE
        ");
        $stmt->execute(['league_id' => $leagueId]);

        $league = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$league || (int) $league['user_id'] !== $userId) {
            throw new RuntimeException(
                "Only the league creator can finalize a week."
            );
        }

        if ((int) $league['season_year'] !== $seasonYear) {
        throw new RuntimeException("Invalid league season.");
        }

        if ($week < 1 || $week > SCHEDULE_WEEKS) {
        throw new RuntimeException("Invalid matchup week.");
    }

        $next = last_completed_week($pdo, $leagueId) + 1;

        if ($week !== $next) {
            throw new RuntimeException(
                "Finalize weeks in order. The next week to finalize is Week $next."
            );
        }

        $matchups = league_matchups($pdo, $leagueId, $week, $seasonYear);

        if ($matchups === []) {
            throw new RuntimeException("Week $week has no matchups.");
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM player_game_stat
            WHERE season_year = :season_year
                AND week_number = :week_number
        ");
        $stmt->execute([
            'season_year' => $seasonYear,
            'week_number' => $week
        ]);

        if ((int) $stmt->fetchColumn() === 0) {
            throw new RuntimeException(
                "No player stats have been imported for Week $week yet."
            );
        }

        $update = $pdo->prepare("
            UPDATE matchup
            SET result = :result
            WHERE matchup_number = :matchup_number
                AND league_id = :league_id
        ");

        foreach ($matchups as $m) {
            $a = (float) $m['team_a_score'];
            $b = (float) $m['team_b_score'];

            $update->execute([
                'result' => $a > $b ? 'TEAM_A' : ($b > $a ? 'TEAM_B' : 'TIE'),
                'matchup_number' => $m['matchup_number'],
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