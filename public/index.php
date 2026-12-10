<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/league_context.php';

$user = require_login();
$pdo = db();

$league = current_league();
$leagueId = (int) $league['id'];
$teamId = (int) $league['team_id'];
$seasonYear = (int) $league['season'];

$week = max(1, min(18, (int) ($_GET['week'] ?? 1)));

$myTeams = array_values($LEAGUES);
$teamCount = count($myTeams);
$leagueCount = count($LEAGUES);

$totalPoints = 0;
$rosterCount = 0;
$standings = [];
$activity = [];
$matchup = null;
$myStanding = null;
$error = null;

// Retrieve dashboard information
if ($leagueId !== 0 && $teamId !== 0) {
    try {

        // Calculate league standings
        $stmt = $pdo->prepare("
            WITH weekly_points AS (
                SELECT
                    r.team_id,
                    r.week_number,
                    COALESCE(SUM(s.fantasy_points), 0) AS points
                FROM roster_slot r
                JOIN team t ON t.team_id = r.team_id
                JOIN league l ON l.league_id = t.league_id
                LEFT JOIN player_game_stat s
                    ON s.player_id = r.player_id
                    AND s.season_year = l.season_year
                    AND s.week_number = r.week_number
                WHERE t.league_id = :league_id
                    AND r.slot_label NOT LIKE 'BENCH%'
                GROUP BY r.team_id, r.week_number
            ),
            team_records AS (
                SELECT
                    team_a_id AS team_id,
                    week_number,
                    CASE WHEN result = 'TEAM_A' THEN 1 ELSE 0 END AS wins,
                    CASE WHEN result = 'TEAM_B' THEN 1 ELSE 0 END AS losses,
                    CASE WHEN result = 'TIE' THEN 1 ELSE 0 END AS ties
                FROM matchup
                WHERE result IS NOT NULL

                UNION ALL

                SELECT
                    team_b_id AS team_id,
                    week_number,
                    CASE WHEN result = 'TEAM_B' THEN 1 ELSE 0 END AS wins,
                    CASE WHEN result = 'TEAM_A' THEN 1 ELSE 0 END AS losses,
                    CASE WHEN result = 'TIE' THEN 1 ELSE 0 END AS ties
                FROM matchup
                WHERE result IS NOT NULL
            )
            SELECT
                t.team_id,
                t.team_name,
                COALESCE(SUM(tr.wins), 0) AS wins,
                COALESCE(SUM(tr.losses), 0) AS losses,
                COALESCE(SUM(tr.ties), 0) AS ties,
                COALESCE(SUM(wp.points), 0) AS points
            FROM team t
            LEFT JOIN team_records tr
                ON tr.team_id = t.team_id
            LEFT JOIN weekly_points wp
                ON wp.team_id = t.team_id
                AND wp.week_number = tr.week_number
            WHERE t.league_id = :selected_league
            GROUP BY t.team_id, t.team_name
            ORDER BY wins DESC, ties DESC, points DESC, t.team_id
        ");

        $stmt->execute([
            'league_id' => $leagueId,
            'selected_league' => $leagueId
        ]);

        $standings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($standings as $index => $standing) {
            if ((int) $standing['team_id'] === $teamId) {
                $myStanding = $standing;
                $myStanding['rank'] = $index + 1;
                $totalPoints = (float) $standing['points'];
                break;
            }
        }

        // Count rostered players
        $stmt = $pdo->prepare("
            SELECT COUNT(player_id)
            FROM roster_slot
            WHERE team_id = :team_id
                AND week_number = :week_number
        ");

        $stmt->execute([
            'team_id' => $teamId,
            'week_number' => $week
        ]);

        $rosterCount = (int) $stmt->fetchColumn();

        // Retrieve the selected week's matchup
        $stmt = $pdo->prepare("
            SELECT
                m.matchup_number,
                m.week_number,
                m.team_a_id,
                m.team_b_id,
                m.result,
                a.team_name AS team_a_name,
                b.team_name AS team_b_name
            FROM matchup m
            JOIN team a ON a.team_id = m.team_a_id
            JOIN team b ON b.team_id = m.team_b_id
            WHERE m.league_id = :league_id
                AND m.week_number = :week_number
                AND (
                    m.team_a_id = :team_a
                    OR m.team_b_id = :team_b
                )
            ORDER BY m.matchup_number
            LIMIT 1
        ");

        $stmt->execute([
            'league_id' => $leagueId,
            'week_number' => $week,
            'team_a' => $teamId,
            'team_b' => $teamId
        ]);

        $matchup = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Calculate matchup scores
        if ($matchup !== null) {
            $stmt = $pdo->prepare("
                SELECT
                    r.team_id,
                    COALESCE(SUM(s.fantasy_points), 0) AS points
                FROM roster_slot r
                LEFT JOIN player_game_stat s
                    ON s.player_id = r.player_id
                    AND s.season_year = :season_year
                    AND s.week_number = r.week_number
                WHERE r.week_number = :week_number
                    AND r.team_id IN (:team_a, :team_b)
                    AND r.slot_label NOT LIKE 'BENCH%'
                GROUP BY r.team_id
            ");

            $stmt->execute([
                'season_year' => $seasonYear,
                'week_number' => $week,
                'team_a' => $matchup['team_a_id'],
                'team_b' => $matchup['team_b_id']
            ]);

            $scores = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            $matchup['score_a'] = (float) (
                $scores[$matchup['team_a_id']] ?? 0
            );

            $matchup['score_b'] = (float) (
                $scores[$matchup['team_b_id']] ?? 0
            );
        }

        // Retrieve recent roster activity
        $stmt = $pdo->prepare("
            SELECT
                tr.transaction_type,
                tr.transaction_date,
                p.player_name,
                tl.from_team_id,
                tl.to_team_id
            FROM transaction tr
            JOIN transaction_line tl
                ON tl.transaction_id = tr.transaction_id
            JOIN player p
                ON p.player_id = tl.player_id
            WHERE tr.league_id = :league_id
                AND (
                    tl.from_team_id = :from_team
                    OR tl.to_team_id = :to_team
                )
            ORDER BY
                tr.transaction_date DESC,
                tr.transaction_id DESC,
                tl.line_number
            LIMIT 5
        ");

        $stmt->execute([
            'league_id' => $leagueId,
            'from_team' => $teamId,
            'to_team' => $teamId
        ]);

        $activity = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (PDOException $e) {
        error_log($e->getMessage());
        $error = "Some dashboard information could not be loaded.";
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | Dashboard</title>

    <link rel="stylesheet" href="/assets/css/styles.css">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page home-page">

    <?php
    $activePage = 'dashboard';
    include __DIR__ . '/../src/sidebar.php';
    ?>

    <div class="main-content">

        <main class="dashboard">

            <section class="welcome-section">

                <div>
                    <h1>Welcome, <?= e($user['username']) ?></h1>

                    
                </div>

                <div class="team-controls">

                    <?php league_select(['week' => $week]); ?>

                    <?php if ($leagueId !== 0): ?>

                        <div class="week-nav">

                            <a href="?week=<?= max(1, $week - 1) ?>"
                               aria-label="Previous week">
                                <i class="fa-solid fa-chevron-left"></i>
                            </a>

                            <span>Week <?= $week ?></span>

                            <a href="?week=<?= min(18, $week + 1) ?>"
                               aria-label="Next week">
                                <i class="fa-solid fa-chevron-right"></i>
                            </a>

                        </div>

                    <?php endif; ?>

                </div>

            </section>

            <?php if ($error !== null): ?>

                <div class="dashboard-error" role="alert">
                    <?= e($error) ?>
                </div>

            <?php endif; ?>

            <!-- Summary cards -->
            <section class="stats-grid">

                <div class="stat-card">

                    <div class="stat-icon blue">
                        <i class="fa-solid fa-users"></i>
                    </div>

                    <div>
                        <p>My Teams</p>
                        <h2><?= $teamCount ?></h2>
                        <small>Across all leagues</small>
                    </div>

                </div>

                <div class="stat-card">

                    <div class="stat-icon yellow">
                        <i class="fa-solid fa-trophy"></i>
                    </div>

                    <div>
                        <p>League Rank</p>

                        <h2>
                            <?= $myStanding !== null
                                ? '#' . $myStanding['rank']
                                : '—' ?>
                        </h2>

                        <small>
                            <?= $league['teams'] ?> teams
                        </small>
                    </div>

                </div>

                <div class="stat-card">

                    <div class="stat-icon green">
                        <i class="fa-solid fa-chart-column"></i>
                    </div>

                    <div>
                        <p>Total Points</p>
                        <h2><?= number_format($totalPoints, 1) ?></h2>
                        <small>Completed matchups</small>
                    </div>

                </div>

                <div class="stat-card">

                    <div class="stat-icon blue">
                        <i class="fa-solid fa-football"></i>
                    </div>

                    <div>
                        <p>Roster</p>
                        <h2><?= $rosterCount ?>/14</h2>
                        <small>Week <?= $week ?></small>
                    </div>

                </div>

            </section>

            <?php if ($leagueId === 0): ?>

                <section class="panel dashboard-empty">

                    <i class="fa-solid fa-trophy"></i>

                    <h2>Start your fantasy football journey</h2>

                    <p>
                        Create a league or join your friends using an
                        invitation code.
                    </p>

                    <a href="/leagues.php" class="btn-small primary">
                        Create or Join a League
                    </a>

                </section>

            <?php else: ?>

                <!-- Quick actions -->
                <section class="dashboard-quick-actions">

                    <a href="/team.php?week=<?= $week ?>">
                        <i class="fa-solid fa-users"></i>
                        <span>Manage Lineup</span>
                        <i class="fa-solid fa-chevron-right"></i>
                    </a>

                    <a href="/players.php?status=available&week=<?= $week ?>">
                        <i class="fa-solid fa-user-plus"></i>
                        <span>Find Players</span>
                        <i class="fa-solid fa-chevron-right"></i>
                    </a>

                    <a href="/trade.php">
                        <i class="fa-solid fa-right-left"></i>
                        <span>Make a Trade</span>
                        <i class="fa-solid fa-chevron-right"></i>
                    </a>

                    <a href="/leagues.php">
                        <i class="fa-solid fa-trophy"></i>
                        <span>Manage Leagues</span>
                        <i class="fa-solid fa-chevron-right"></i>
                    </a>

                </section>

                <section class="dashboard-grid">

                    <!-- My teams -->
                    <div class="panel">

                        <div class="panel-header">
                            <h2>My Teams</h2>
                            <a href="/leagues.php">View All →</a>
                        </div>

                        <?php foreach ($myTeams as $myTeam): ?>

                            <a class="dashboard-team-link"
                               href="/index.php?league=<?= (int) $myTeam['id'] ?>&week=<?= $week ?>">

                                <div class="team-row">

                                    <div class="team-info">

                                        <div class="team-logo blue-bg">
                                            <i class="fa-solid fa-football"></i>
                                        </div>

                                        <div>
                                            <h3><?= e($myTeam['team']) ?></h3>

                                            <p>
                                                <?= e($myTeam['name']) ?>
                                                · <?= (int) $myTeam['season'] ?>
                                            </p>
                                        </div>

                                    </div>

                                    <div class="team-record">

                                        <?php if ((int) $myTeam['id'] === $leagueId): ?>

                                            <span class="dashboard-selected">
                                                Selected
                                            </span>

                                        <?php else: ?>

                                            <i class="fa-solid fa-chevron-right"></i>

                                        <?php endif; ?>

                                    </div>

                                </div>

                            </a>

                        <?php endforeach; ?>

                    </div>

                    <!-- Current matchup -->
                    <div class="panel">

                        <div class="panel-header">

                            <h2>Week <?= $week ?> Matchup</h2>

                            <a href="/matchups.php?week=<?= $week ?>">
                                View Matchups →
                            </a>

                        </div>

                        <?php if ($matchup === null): ?>

                            <div class="dashboard-empty">

                                <i class="fa-regular fa-calendar"></i>

                                <h3>No matchup scheduled</h3>

                                <p>
                                    Your team does not have a matchup
                                    for this week.
                                </p>

                                <a href="/matchups.php?week=<?= $week ?>"
                                   class="btn-small primary">
                                    View Schedule
                                </a>

                            </div>

                        <?php else: ?>

                            <?php
                            $isTeamA = (int) $matchup['team_a_id'] === $teamId;

                            $myScore = $isTeamA
                                ? $matchup['score_a']
                                : $matchup['score_b'];

                            $opponentScore = $isTeamA
                                ? $matchup['score_b']
                                : $matchup['score_a'];

                            $opponentName = $isTeamA
                                ? $matchup['team_b_name']
                                : $matchup['team_a_name'];

                            // Opponent points stay hidden until the week is final
                            $isFinal = $matchup['result'] !== null;

                            $positiveMyScore = max(0, $myScore);
                            $positiveOpponentScore = max(0, $opponentScore);

                            $combined = $positiveMyScore
                                + $positiveOpponentScore;

                            $percentage = $combined > 0
                                ? ($positiveMyScore / $combined) * 100
                                : 50;
                            ?>

                            <div class="matchup">

                                <div class="matchup-team">

                                    <div class="team-logo blue-bg">
                                        <i class="fa-solid fa-football"></i>
                                    </div>

                                    <h3><?= e($league['team']) ?></h3>

                                    <h2><?= number_format($myScore, 1) ?></h2>

                                    <p>Your Team</p>

                                </div>

                                <div class="versus">VS</div>

                                <div class="matchup-team">

                                    <div class="team-logo purple">
                                        <i class="fa-solid fa-football"></i>
                                    </div>

                                    <h3><?= e($opponentName) ?></h3>

                                    <h2>
                                        <?= $isFinal
                                            ? number_format($opponentScore, 1)
                                            : '&mdash;' ?>
                                    </h2>

                                    <p>
                                        Opponent<?= $isFinal ? '' : ' (score hidden until finalized)' ?>
                                    </p>

                                </div>

                            </div>

                            <?php if ($isFinal): ?>
                                <div class="score-bar">
                                    <div class="score-progress"
                                         style="width: <?= number_format($percentage, 2, '.', '') ?>%">
                                    </div>
                                </div>
                            <?php endif; ?>

                            <p class="matchup-status">

                                <?php if ($matchup['result'] === null): ?>

                                    Opponent's score and the winner are shown once the week is finalized

                                <?php elseif ($matchup['result'] === 'TIE'): ?>

                                    Matchup completed · Tie

                                <?php elseif (
                                    ($isTeamA && $matchup['result'] === 'TEAM_A')
                                    || (!$isTeamA && $matchup['result'] === 'TEAM_B')
                                ): ?>

                                    Matchup completed · You won

                                <?php else: ?>

                                    Matchup completed · You lost

                                <?php endif; ?>

                            </p>

                        <?php endif; ?>

                    </div>

                    <!-- League standings -->
                    <div class="panel">

                        <div class="panel-header">

                            <h2>League Standings</h2>

                            <a href="/standings.php">
                                View Full Standings →
                            </a>

                        </div>

                        <p class="dashboard-subtitle dashboard-panel-note">
                            <?= e($league['name']) ?> · Completed matchups
                        </p>

                        <div class="table-wrapper">

                            <table>

                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Team</th>
                                        <th>W-L-T</th>
                                        <th class="num">Points</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach (
                                        array_slice($standings, 0, 5)
                                        as $index => $standing
                                    ): ?>

                                        <tr class="<?= (int) $standing['team_id'] === $teamId
                                            ? 'highlight'
                                            : '' ?>">

                                            <td><?= $index + 1 ?></td>

                                            <td>
                                                <?= e($standing['team_name']) ?>
                                            </td>

                                            <td>
                                                <?= (int) $standing['wins'] ?>-<?= (int) $standing['losses'] ?>-<?= (int) $standing['ties'] ?>
                                            </td>

                                            <td class="num">
                                                <?= number_format((float) $standing['points'], 1) ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                    <?php if ($standings === []): ?>

                                        <tr>
                                            <td colspan="4">
                                                No standings available.
                                            </td>
                                        </tr>

                                    <?php endif; ?>

                                </tbody>

                            </table>

                        </div>

                    </div>

                    <!-- Recent activity -->
                    <div class="panel">

                        <div class="panel-header">
                            <h2>Recent Activity</h2>
                        </div>

                        <?php if ($activity === []): ?>

                            <div class="dashboard-empty">

                                <i class="fa-solid fa-clock-rotate-left"></i>

                                <h3>No recent activity</h3>

                                <p>
                                    Your player additions, drops and trades
                                    will appear here.
                                </p>

                            </div>

                        <?php else: ?>

                            <?php foreach ($activity as $item): ?>

                                <?php
                                $type = $item['transaction_type'];

                                if ($type === 'ADD') {
                                    $icon = 'fa-user-plus';
                                    $color = 'green';
                                    $description = 'Added to roster';
                                } elseif ($type === 'DROP') {
                                    $icon = 'fa-user-minus';
                                    $color = 'red';
                                    $description = 'Dropped from roster';
                                } else {
                                    $icon = 'fa-right-left';
                                    $color = 'blue';

                                    $description =
                                        (int) $item['to_team_id'] === $teamId
                                        ? 'Received in trade'
                                        : 'Sent in trade';
                                }
                                ?>

                                <div class="dashboard-activity-row">

                                    <div class="activity-icon <?= $color ?>">
                                        <i class="fa-solid <?= $icon ?>"></i>
                                    </div>

                                    <div class="activity-info">

                                        <strong>
                                            <?= e($item['player_name']) ?>
                                        </strong>

                                        <small>
                                            <?= e($description) ?>
                                        </small>

                                    </div>

                                    <small class="activity-date">
                                        <?= date(
                                            'M j',
                                            strtotime($item['transaction_date'])
                                        ) ?>
                                    </small>

                                </div>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </div>

                </section>

            <?php endif; ?>

        </main>

    </div>

</body>
</html>