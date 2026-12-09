<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/league_context.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/roster.php';

$league = current_league();
$leagueId = (int) $league['id'];
$seasonYear = $league['season'];
$week = current_week(db(), $leagueId);
$errors = [];

// Player status filters
$validFilters = [
    'available' => 'Available (not on a team)',
    'rostered' => 'On a team',
    'all' => 'All players'
];

$filter = $_GET['status'] ?? 'all';

if (!is_string($filter) || !array_key_exists($filter, $validFilters)) {
    $filter = 'all';
}

// Position filter
$validPositions = ['QB', 'RB', 'WR', 'TE'];

$posFilter = $_GET['position'] ?? 'all';

if (!is_string($posFilter) || !in_array($posFilter, $validPositions, true)) {
    $posFilter = 'all';
}

// NFL team filter (the choices come from the players in the database)
$nflTeams = db()->query("
    SELECT DISTINCT nfl_team
    FROM player
    WHERE nfl_team IS NOT NULL
        AND sleeper_player_id IS NOT NULL
    ORDER BY nfl_team
")->fetchAll(PDO::FETCH_COLUMN);

$teamFilter = $_GET['team'] ?? 'all';

if (!is_string($teamFilter) || !in_array($teamFilter, $nflTeams, true)) {
    $teamFilter = 'all';
}

// Query string that keeps every filter (used by links and forms)
$filterQuery = http_build_query([
    'status' => $filter,
    'position' => $posFilter,
    'team' => $teamFilter
]);

// Handle player additions
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['add_player'])) {

    $playerId = filter_var(
        $_POST['player_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    $submittedLeague = filter_var(
        $_POST['league_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    if (!csrf_valid()) {
        $errors[] = "Invalid form submission.";
    } elseif ($leagueId === 0) {
        $errors[] = "You must join a league first.";
    } elseif ($submittedLeague !== $leagueId) {
        $errors[] = "Your selected league has changed. Please try again.";
    } elseif ($playerId === false || $playerId <= 0) {
        $errors[] = "Invalid player.";
    } else {
        try {
            add_player(
                db(),
                $leagueId,
                (int) $_SESSION['user_id'],
                $playerId,
                $week
            );

            header('Location: players.php?added=1&' . $filterQuery);
            exit;

        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = "Unable to add player.";
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

// Retrieve players, fantasy points and ownership
$stmt = db()->prepare("
    SELECT
        p.player_id,
        p.player_name,
        p.position,
        p.nfl_team,
        COALESCE(s.season_points, 0) AS season_points,
        o.team_name AS owner
    FROM player p
    LEFT JOIN (
        SELECT
            player_id,
            SUM(fantasy_points) AS season_points
        FROM player_game_stat
        WHERE season_year = :season_year
        GROUP BY player_id
    ) s ON p.player_id = s.player_id
    LEFT JOIN (
        SELECT
            r.player_id,
            t.team_name
        FROM roster_slot r
        JOIN team t ON r.team_id = t.team_id
        WHERE t.league_id = :league_id
            AND r.week_number = :week_number
            AND r.player_id IS NOT NULL
    ) o ON p.player_id = o.player_id
    WHERE p.sleeper_player_id IS NOT NULL
        AND (:position_all = 1 OR p.position = :position)
        AND (:team_all = 1 OR p.nfl_team = :nfl_team)
    ORDER BY season_points DESC, p.player_name
");

$stmt->execute([
    'season_year' => $seasonYear,
    'league_id' => $leagueId,
    'week_number' => $week,
    'position_all' => $posFilter === 'all' ? 1 : 0,
    'position' => $posFilter === 'all' ? '' : $posFilter,
    'team_all' => $teamFilter === 'all' ? 1 : 0,
    'nfl_team' => $teamFilter === 'all' ? '' : $teamFilter
]);

$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$players = [];

foreach ($rows as $row) {
    $players[] = [
        $row['player_name'],
        $row['position'],
        $row['nfl_team'] ?? 'FA',
        (float) $row['season_points'],
        $row['owner'],
        (int) $row['player_id']
    ];
}

// Filter players by ownership
$shown = array_values(array_filter($players, function ($p) use ($filter) {
    return match ($filter) {
        'available' => $p[4] === null,
        'rostered' => $p[4] !== null,
        default => true,
    };
}));

$csrf = csrf_token();
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | Players</title>

    <link rel="stylesheet" href="/assets/css/styles.css">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page">

    <?php
    $activePage = 'players';
    include __DIR__ . '/../src/sidebar.php';
    ?>

    <div class="main-content">

        <main class="dashboard">

            <section class="welcome-section">

                <h1>Players</h1>

                <div class="team-controls">

                    <?php league_select([
                        'status' => $filter,
                        'position' => $posFilter,
                        'team' => $teamFilter
                    ]); ?>

                    <form method="get"
                          style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">

                        <select
                            class="team-select"
                            name="status"
                            aria-label="Filter by availability"
                            onchange="this.form.submit()">

                            <?php foreach ($validFilters as $value => $label): ?>

                                <option
                                    value="<?= htmlspecialchars($value) ?>"
                                    <?= $value === $filter ? 'selected' : '' ?>>

                                    <?= htmlspecialchars($label) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <select
                            class="team-select"
                            name="position"
                            aria-label="Filter by position"
                            onchange="this.form.submit()">

                            <option value="all"
                                <?= $posFilter === 'all' ? 'selected' : '' ?>>
                                All positions
                            </option>

                            <?php foreach ($validPositions as $position): ?>

                                <option
                                    value="<?= htmlspecialchars($position) ?>"
                                    <?= $position === $posFilter ? 'selected' : '' ?>>

                                    <?= htmlspecialchars($position) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <select
                            class="team-select"
                            name="team"
                            aria-label="Filter by NFL team"
                            onchange="this.form.submit()">

                            <option value="all"
                                <?= $teamFilter === 'all' ? 'selected' : '' ?>>
                                All NFL teams
                            </option>

                            <?php foreach ($nflTeams as $nflTeam): ?>

                                <option
                                    value="<?= htmlspecialchars($nflTeam) ?>"
                                    <?= $nflTeam === $teamFilter ? 'selected' : '' ?>>

                                    <?= htmlspecialchars($nflTeam === 'FA' ? 'FA (free agents)' : $nflTeam) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <?php if ($filter !== 'all' || $posFilter !== 'all' || $teamFilter !== 'all'): ?>
                            <a href="players.php" class="btn-small">Clear filters</a>
                        <?php endif; ?>

                        <noscript>
                            <button type="submit" class="btn-small">
                                Apply
                            </button>
                        </noscript>

                    </form>

                </div>

            </section>

            <?php if (isset($_GET['added'])): ?>

                <p style="color: green; margin-bottom: 15px;">
                    Player added successfully!
                </p>

            <?php endif; ?>

            <?php foreach ($errors as $error): ?>

                <p style="color: red; margin-bottom: 15px;">
                    <?= htmlspecialchars($error) ?>
                </p>

            <?php endforeach; ?>

            <?php if ($leagueId === 0): ?>

                <p style="margin-bottom: 15px;">
                    Create or join a league to add players to your team.
                </p>

            <?php endif; ?>

            <section class="lineup-stack">

                <div class="panel">

                    <div class="panel-header">

                        <h2>
                            <?= htmlspecialchars($validFilters[$filter]) ?>
                            <?= $posFilter !== 'all' ? ' &middot; ' . htmlspecialchars($posFilter) : '' ?>
                            <?= $teamFilter !== 'all' ? ' &middot; ' . htmlspecialchars($teamFilter) : '' ?>
                        </h2>

                        <p class="panel-total">
                            <?= htmlspecialchars($league['name']) ?> &middot;
                            <strong><?= count($shown) ?></strong> players
                        </p>

                    </div>

                    <div class="table-wrapper">

                        <table>

                            <thead>
                                <tr>
                                    <th>Player</th>
                                    <th>Pos</th>
                                    <th>Status</th>
                                    <th class="num">Season pts</th>
                                    <th></th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (!$shown): ?>

                                    <tr>
                                        <td class="empty-slot" colspan="5">
                                            No players match this filter.
                                        </td>
                                    </tr>

                                <?php endif; ?>

                                <?php foreach ($shown as [$name, $pos, $nfl, $points, $owner, $playerId]): ?>

                                    <tr>

                                        <td>
                                            <div class="player-name">
                                                <?= htmlspecialchars($name) ?>
                                            </div>

                                            <small>
                                                <?= htmlspecialchars($nfl) ?>
                                            </small>
                                        </td>

                                        <td>
                                            <span class="pos-badge pos-<?= htmlspecialchars(strtolower($pos)) ?>">
                                                <?= htmlspecialchars($pos) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= $owner === null
                                                ? 'Available'
                                                : htmlspecialchars($owner) ?>
                                        </td>

                                        <td class="num">
                                            <?= number_format($points, 1) ?>
                                        </td>

                                        <td class="action">

                                            <?php if ($owner === null && $leagueId !== 0): ?>

                                                <form method="POST"
                                                      action="players.php?<?= htmlspecialchars($filterQuery) ?>">

                                                    <input
                                                        type="hidden"
                                                        name="csrf"
                                                        value="<?= htmlspecialchars($csrf) ?>">

                                                    <input
                                                        type="hidden"
                                                        name="player_id"
                                                        value="<?= (int) $playerId ?>">

                                                    <input
                                                        type="hidden"
                                                        name="league_id"
                                                        value="<?= $leagueId ?>">

                                                    <button
                                                        type="submit"
                                                        name="add_player"
                                                        class="btn-small primary">

                                                        Add player

                                                    </button>

                                                </form>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                </div>

            </section>

        </main>

    </div>

</body>

</html>