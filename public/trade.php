<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/league_context.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/roster.php';

$league = current_league();
$leagueId = (int) $league['id'];
$myTeamId = (int) $league['team_id'];

$week = $leagueId !== 0 ? current_week(db(), $leagueId) : 1;
$errors = [];
$csrf = csrf_token();

// Retrieve a team's roster
function trade_roster(
    PDO $pdo,
    int $teamId,
    int $week
): array {
    $stmt = $pdo->prepare("
        SELECT
            r.slot_label,
            p.player_id,
            p.player_name,
            p.position,
            p.nfl_team
        FROM roster_slot r
        JOIN player p ON p.player_id = r.player_id
        WHERE r.team_id = :team_id
            AND r.week_number = :week_number
        ORDER BY CASE r.slot_label
            WHEN 'QB' THEN 1
            WHEN 'RB1' THEN 2
            WHEN 'RB2' THEN 3
            WHEN 'WR1' THEN 4
            WHEN 'WR2' THEN 5
            WHEN 'TE' THEN 6
            WHEN 'FLEX' THEN 7
            WHEN 'BENCH1' THEN 8
            WHEN 'BENCH2' THEN 9
            WHEN 'BENCH3' THEN 10
            WHEN 'BENCH4' THEN 11
            WHEN 'BENCH5' THEN 12
            WHEN 'BENCH6' THEN 13
            WHEN 'BENCH7' THEN 14
            ELSE 15
        END
    ");

    $stmt->execute([
        'team_id' => $teamId,
        'week_number' => $week
    ]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Retrieve potential trade partners
$otherTeams = [];

if ($leagueId !== 0 && $myTeamId !== 0) {
    $stmt = db()->prepare("
        SELECT team_id, team_name
        FROM team
        WHERE league_id = :league_id
            AND team_id <> :my_team_id
        ORDER BY team_name
    ");

    $stmt->execute([
        'league_id' => $leagueId,
        'my_team_id' => $myTeamId
    ]);

    $otherTeams = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$otherTeamId = filter_var(
    $_POST['other_team_id'] ?? $_GET['team'] ?? '',
    FILTER_VALIDATE_INT
);

$validTeamIds = array_map(
    'intval',
    array_column($otherTeams, 'team_id')
);

if (
    $otherTeamId === false
    || !in_array($otherTeamId, $validTeamIds, true)
) {
    $otherTeamId = $validTeamIds[0] ?? 0;
}

// Handle trades
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['make_trade'])
) {
    $submittedLeague = filter_var(
        $_POST['league_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    $postedTeamId = filter_var(
        $_POST['other_team_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    $give = $_POST['give'] ?? [];
    $get = $_POST['get'] ?? [];

    if (!csrf_valid()) {
        $errors[] = "Invalid form submission.";

    } elseif ($leagueId === 0 || $myTeamId === 0) {
        $errors[] = "You must join a league first.";

    } elseif ($submittedLeague !== $leagueId) {
        $errors[] = "Your selected league has changed.";

    } elseif (
        $postedTeamId === false
        || !in_array($postedTeamId, $validTeamIds, true)
    ) {
        $errors[] = "Choose a valid trade partner.";

    } elseif (!is_array($give) || !is_array($get)) {
        $errors[] = "Invalid trade.";

    } else {
        $give = array_filter(array_map(
            fn($v) => filter_var($v, FILTER_VALIDATE_INT),
            $give
        ), fn($v) => $v !== false && $v > 0);

        $get = array_filter(array_map(
            fn($v) => filter_var($v, FILTER_VALIDATE_INT),
            $get
        ), fn($v) => $v !== false && $v > 0);

        try {
            trade_players(
                db(),
                $leagueId,
                (int) $_SESSION['user_id'],
                $postedTeamId,
                $give,
                $get,
                $week
            );

            header(
                'Location: trade.php?traded=1&team='
                . $postedTeamId
            );

            exit;

        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = "Unable to complete the trade.";

        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$myRoster = [];
$theirRoster = [];
$otherTeamName = '';

if ($otherTeamId !== 0) {
    $myRoster = trade_roster(db(), $myTeamId, $week);
    $theirRoster = trade_roster(db(), $otherTeamId, $week);

    foreach ($otherTeams as $t) {
        if ((int) $t['team_id'] === $otherTeamId) {
            $otherTeamName = $t['team_name'];
        }
    }
}

// Display selectable players
function trade_player_list(
    array $roster,
    string $field
): void {
    if (!$roster) {
        echo '<p class="empty-slot">No players on this roster.</p>';
        return;
    }
    ?>

    <div class="trade-player-list">

        <?php foreach ($roster as $row): ?>

            <label class="trade-player-row">

                <input type="checkbox"
                       name="<?= e($field) ?>[]"
                       value="<?= (int) $row['player_id'] ?>">

                <span class="trade-slot">
                    <?= e($row['slot_label']) ?>
                </span>

                <span class="trade-player-info">

                    <span class="player-name">
                        <?= e($row['player_name']) ?>
                    </span>

                    <small>
                        <?= e($row['nfl_team'] ?? 'FA') ?>
                    </small>

                </span>

                <span class="pos-badge pos-<?= e(strtolower($row['position'])) ?>">
                    <?= e($row['position']) ?>
                </span>

            </label>

        <?php endforeach; ?>

    </div>

    <?php
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | Trade</title>

    <link rel="stylesheet" href="/assets/css/styles.css">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page">

    <?php
    $activePage = 'trades';
    include __DIR__ . '/../src/sidebar.php';
    ?>

    <div class="main-content">

        <main class="dashboard">

            <section class="welcome-section">

                <h1>Make a Trade</h1>

                <div class="team-controls">

                    <?php league_select(); ?>

                    <a href="/reports/trades.php" class="btn-small">
                        Trade History
                    </a>

                </div>

            </section>

            <?php if (isset($_GET['traded'])): ?>

                <div class="panel" role="status">
                    <p>Trade completed.</p>
                </div>

            <?php endif; ?>

            <?php if ($errors): ?>

                <div class="panel" role="alert">

                    <?php foreach ($errors as $error): ?>
                        <p><?= e($error) ?></p>
                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <?php if ($leagueId === 0 || $myTeamId === 0): ?>

                <div class="panel">

                    <div class="panel-header">
                        <h2>No Team Selected</h2>
                    </div>

                    <p>Create or join a league to trade players.</p>

                    <a href="leagues.php" class="btn-small primary">
                        View Leagues
                    </a>

                </div>

            <?php elseif (!$otherTeams): ?>

                <div class="panel">

                    <div class="panel-header">
                        <h2>No One to Trade With</h2>
                    </div>

                    <p>
                        There are no other teams in this league.
                        Share the invite code so other managers can join.
                    </p>

                </div>

            <?php else: ?>

                <section class="panel">

                    <div class="panel-header">

                        <h2>Trade Partner</h2>

                        <p class="panel-total">
                            Week <?= $week ?> rosters
                        </p>

                    </div>

                    <form method="get">

                        <select class="team-select"
                                name="team"
                                aria-label="Trade partner"
                                onchange="this.form.submit()">

                            <?php foreach ($otherTeams as $t): ?>

                                <option value="<?= (int) $t['team_id'] ?>"
                                    <?= (int) $t['team_id'] === $otherTeamId ? 'selected' : '' ?>>

                                    <?= e($t['team_name']) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <noscript>
                            <button type="submit" class="btn-small">
                                Go
                            </button>
                        </noscript>

                    </form>

                </section>

                <form method="post"
                      onsubmit="return confirm('Complete this trade?');">

                    <input type="hidden"
                           name="csrf"
                           value="<?= e($csrf) ?>">

                    <input type="hidden"
                           name="league_id"
                           value="<?= $leagueId ?>">

                    <input type="hidden"
                           name="other_team_id"
                           value="<?= $otherTeamId ?>">

                    <div class="trade-columns">

                        <div class="panel">

                            <div class="panel-header">
                                <h2>Players You Give</h2>
                            </div>

                            <p><?= e($league['team']) ?></p>

                            <?php trade_player_list($myRoster, 'give'); ?>

                        </div>

                        <div class="panel">

                            <div class="panel-header">
                                <h2>Players You Receive</h2>
                            </div>

                            <p><?= e($otherTeamName) ?></p>

                            <?php trade_player_list($theirRoster, 'get'); ?>

                        </div>

                    </div>

                    <section class="panel">

                        <p>
                            Select the same number of players from
                            each team, up to five players per team.
                        </p>

                        <p>
                            Trades take effect immediately.
                        </p>

                        <button type="submit"
                                name="make_trade"
                                class="btn-small primary"
                                <?= !$myRoster || !$theirRoster ? 'disabled' : '' ?>>

                            Complete Trade

                        </button>

                    </section>

                </form>

            <?php endif; ?>

        </main>

    </div>

</body>

</html>