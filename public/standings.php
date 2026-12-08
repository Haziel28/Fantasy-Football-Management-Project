<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/league_context.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/schedule.php';

$league = current_league();
$leagueId = (int) $league['id'];
$seasonYear = (int) $league['season'];
$myTeamId = (int) $league['team_id'];

$standings = [];
$totalTeams = 0;
$hasSchedule = false;
$completedWeeks = 0;
$currentWeek = 1;

if ($leagueId !== 0) {
    $pdo = db();

    // Wins, losses, ties and points for every team in the league.
    // Only finalized matchups count (matchup.result is set by Finalize Week).
    // A team's weekly score is the fantasy points of its starters.
    $stmt = $pdo->prepare("
        WITH scores AS (
            SELECT
                r.team_id,
                r.week_number,
                SUM(s.fantasy_points) AS points
            FROM roster_slot r
            JOIN team t
                ON t.team_id = r.team_id
                AND t.league_id = :score_league_id
            JOIN player_game_stat s
                ON s.player_id = r.player_id
                AND s.season_year = :season_year
                AND s.week_number = r.week_number
            WHERE r.player_id IS NOT NULL
                AND r.slot_label NOT LIKE 'BENCH%'
                AND r.slot_label <> 'IR'
            GROUP BY r.team_id, r.week_number
        ),
        games AS (
            SELECT
                m.team_a_id AS team_id,
                m.team_b_id AS opponent_id,
                m.week_number,
                CASE m.result
                    WHEN 'TEAM_A' THEN 'W'
                    WHEN 'TEAM_B' THEN 'L'
                    ELSE 'T'
                END AS outcome
            FROM matchup m
            WHERE m.league_id = :games_a_league_id
                AND m.result IS NOT NULL
            UNION ALL
            SELECT
                m.team_b_id,
                m.team_a_id,
                m.week_number,
                CASE m.result
                    WHEN 'TEAM_B' THEN 'W'
                    WHEN 'TEAM_A' THEN 'L'
                    ELSE 'T'
                END
            FROM matchup m
            WHERE m.league_id = :games_b_league_id
                AND m.result IS NOT NULL
        )
        SELECT
            t.team_id,
            t.team_name,
            u.username,
            COUNT(*) FILTER (WHERE g.outcome = 'W') AS wins,
            COUNT(*) FILTER (WHERE g.outcome = 'L') AS losses,
            COUNT(*) FILTER (WHERE g.outcome = 'T') AS ties,
            COALESCE(SUM(sf.points), 0) AS points_for,
            COALESCE(SUM(sa.points), 0) AS points_against
        FROM team t
        JOIN account_user u ON u.user_id = t.user_id
        LEFT JOIN games g ON g.team_id = t.team_id
        LEFT JOIN scores sf
            ON sf.team_id = g.team_id
            AND sf.week_number = g.week_number
        LEFT JOIN scores sa
            ON sa.team_id = g.opponent_id
            AND sa.week_number = g.week_number
        WHERE t.league_id = :team_league_id
        GROUP BY t.team_id, t.team_name, u.username
    ");

    $stmt->execute([
        'score_league_id' => $leagueId,
        'season_year' => $seasonYear,
        'games_a_league_id' => $leagueId,
        'games_b_league_id' => $leagueId,
        'team_league_id' => $leagueId
    ]);

    $standings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Best record first, then most points scored
    foreach ($standings as &$row) {
        $games = (int) $row['wins'] + (int) $row['losses'] + (int) $row['ties'];
        $row['win_pct'] = $games > 0
            ? ((int) $row['wins'] + 0.5 * (int) $row['ties']) / $games
            : 0.0;
    }
    unset($row);

    usort($standings, function (array $a, array $b): int {
        return [$b['win_pct'], (float) $b['points_for'], $a['team_name']]
            <=> [$a['win_pct'], (float) $a['points_for'], $b['team_name']];
    });

    $totalTeams = count($standings);
    $hasSchedule = league_has_schedule($pdo, $leagueId);
    $completedWeeks = last_completed_week($pdo, $leagueId);
    $currentWeek = current_week($pdo, $leagueId);
}

// Season status shown on the summary card
if (!$hasSchedule) {
    $seasonStatus = 'Not Started';
} elseif ($completedWeeks >= SCHEDULE_WEEKS) {
    $seasonStatus = 'Complete';
} else {
    $seasonStatus = 'In Progress';
}

$leader = ($completedWeeks > 0 && $standings !== [])
    ? $standings[0]['team_name']
    : 'No games yet';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fantasy Football Manager | Standings</title>

    <link rel="stylesheet" href="assets/css/styles.css">

    <!-- Icons -->
    <link rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page standings-page">

    <?php
    // Reuse the sidebar from the other pages
    $activePage = 'standings';
    include __DIR__ . '/../src/sidebar.php';
    ?>

    <div class="main-content">
        <main class="dashboard">

            <!-- Page Heading -->
            <section class="welcome-section">
                <div>
                    <h1>League Standings</h1>
                    <p class="standings-subtitle">
                        View team rankings and season performance.
                    </p>
                </div>
            </section>

            <!-- League Selection -->
            <section class="panel standings-filter">
                <div>
                    <h2>Select League</h2>
                    <p>Choose a league to view its standings.</p>
                </div>

                <?php league_select(); ?>
            </section>

            <?php if ($leagueId === 0): ?>

                <div class="panel">

                    <div class="panel-header">
                        <h2>No League Selected</h2>
                    </div>

                    <p>Create or join a league to see its standings.</p>

                    <a href="leagues.php" class="btn-small primary">
                        View Leagues
                    </a>

                </div>

            <?php else: ?>

            <!-- Summary Cards -->
            <section class="stats-grid">

                <div class="stat-card">
                    <div class="stat-icon blue">
                        <i class="fa-solid fa-users"></i>
                    </div>
                    <div>
                        <p>Total Teams</p>
                        <h2><?= $totalTeams ?></h2>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon yellow">
                        <i class="fa-solid fa-trophy"></i>
                    </div>
                    <div>
                        <p>League Leader</p>
                        <h3><?= e($leader) ?></h3>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon green">
                        <i class="fa-solid fa-calendar-week"></i>
                    </div>
                    <div>
                        <p>Current Week</p>
                        <h2><?= $currentWeek ?></h2>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon blue">
                        <i class="fa-solid fa-football"></i>
                    </div>
                    <div>
                        <p>Season Status</p>
                        <h3><?= e($seasonStatus) ?></h3>
                    </div>
                </div>

            </section>

            <!-- Standings Table -->
            <section class="panel standings-panel">

                <div class="panel-header">
                    <h2>Team Rankings</h2>
                    <span class="standings-week">
                        <?= $completedWeeks > 0
                            ? 'Through Week ' . $completedWeeks
                            : 'No weeks finalized yet' ?>
                    </span>
                </div>

                <div class="table-wrapper">
                    <table class="standings-table">
                        <thead>
                            <tr>
                                <th>Rank</th>
                                <th>Team</th>
                                <th>Wins</th>
                                <th>Losses</th>
                                <th>Ties</th>
                                <th>Win %</th>
                                <th>Points For</th>
                                <th>Points Against</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if ($standings === []): ?>
                                <tr>
                                    <td colspan="8">No teams in this league yet.</td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($standings as $i => $row): ?>

                                <?php
                                $rank = $i + 1;
                                $rankClass = match ($rank) {
                                    1 => ' first',
                                    2 => ' second',
                                    3 => ' third',
                                    default => ''
                                };
                                ?>

                                <tr<?= $rank === 1 && $completedWeeks > 0 ? ' class="first-place"' : '' ?>>
                                    <td>
                                        <span class="rank<?= $rankClass ?>">
                                            <?= $rank ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong><?= e($row['team_name']) ?></strong>
                                        <small>
                                            <?= e($row['username']) ?>
                                            <?= (int) $row['team_id'] === $myTeamId ? ' (You)' : '' ?>
                                        </small>
                                    </td>
                                    <td><?= (int) $row['wins'] ?></td>
                                    <td><?= (int) $row['losses'] ?></td>
                                    <td><?= (int) $row['ties'] ?></td>
                                    <td><?= number_format($row['win_pct'] * 100, 1) ?>%</td>
                                    <td><?= number_format((float) $row['points_for'], 1) ?></td>
                                    <td><?= number_format((float) $row['points_against'], 1) ?></td>
                                </tr>

                            <?php endforeach; ?>

                        </tbody>
                    </table>
                </div>

            </section>

            <?php endif; ?>

        </main>
    </div>
</body>

</html>