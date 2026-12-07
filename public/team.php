<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/league_context.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/roster.php';
require_once __DIR__ . '/../src/lineup_rules.php';

$league = current_league();
$leagueId = (int) $league['id'];
$teamId = (int) $league['team_id'];
$seasonYear = (int) $league['season'];

$week = max(1, min(18, (int) ($_GET['week'] ?? 1)));

$starters = [];
$bench = [];
$lineup = [];
$slotNames = [];
$weekTotal = 0;
$errors = [];
$csrf = csrf_token();

// Handle player drops
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['drop_player'])) {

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

    } elseif ($leagueId === 0 || $teamId === 0) {
        $errors[] = "You must join a league first.";

    } elseif ($submittedLeague !== $leagueId) {
        $errors[] = "Your selected league has changed. Please try again.";

    } elseif ($week !== 1) {
        $errors[] = "Player drops are currently limited to Week 1.";

    } elseif ($playerId === false || $playerId <= 0) {
        $errors[] = "Invalid player.";

    } else {
        try {
            drop_player(
                db(),
                $leagueId,
                (int) $_SESSION['user_id'],
                $playerId,
                $week
            );

            header('Location: team.php?week=1&dropped=1');
            exit;

        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = "Unable to drop player.";

        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

// Handle lineup changes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['swap_players'])) {
    $submittedLeague = filter_var($_POST['league_id'] ?? '', FILTER_VALIDATE_INT);
    $fromSlot = $_POST['from_slot'] ?? '';
    $toSlot = $_POST['to_slot'] ?? '';

    if (!csrf_valid()) {
        $errors[] = "Invalid form submission.";
    } elseif ($leagueId === 0 || $teamId === 0) {
        $errors[] = "You must join a league first.";
    } elseif ($submittedLeague !== $leagueId) {
        $errors[] = "Your selected league has changed. Please try again.";
    } elseif ($week !== 1) {
        $errors[] = "Lineup changes are currently limited to Week 1.";
    } elseif (!is_string($fromSlot) || !is_string($toSlot)) {
        $errors[] = "Invalid roster slots.";
    } else {
        try {
            swap_players(db(), $leagueId, (int) $_SESSION['user_id'], $week, $fromSlot, $toSlot);
            header('Location: team.php?week=1&swapped=1');
            exit;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = "Unable to change lineup.";
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

// Retrieve the selected team's weekly roster
if ($teamId !== 0) {
    $stmt = db()->prepare("
        SELECT
            r.slot_label,
            p.player_id,
            p.player_name,
            p.position,
            p.nfl_team,
            COALESCE(s.fantasy_points, 0) AS fantasy_points
        FROM roster_slot r
        LEFT JOIN player p
            ON r.player_id = p.player_id
        LEFT JOIN player_game_stat s
            ON p.player_id = s.player_id
            AND s.season_year = :season_year
            AND s.week_number = r.week_number
        WHERE r.team_id = :team_id
            AND r.week_number = :week_number
        ORDER BY
            CASE r.slot_label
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
            END
    ");

    $stmt->execute([
        'season_year' => $seasonYear,
        'team_id' => $teamId,
        'week_number' => $week
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Separate starters and bench players
    foreach ($rows as $row) {
        if (!in_array($row['slot_label'], all_slot_labels(), true)) {
            continue;
        }

        $lineup[$row['slot_label']] = $row['position'];
        $slotNames[$row['slot_label']] = $row['player_name'] ?? 'Empty';

        $slot = [
            $row['slot_label'],
            $row['player_name'],
            $row['position'],
            $row['nfl_team'] ?? 'FA',
            (float) $row['fantasy_points'],
            $row['player_id']
        ];

        if (str_starts_with($row['slot_label'], 'BENCH')) {
            $bench[] = $slot;
        } else {
            $starters[] = $slot;
            $weekTotal += $slot[4];
        }
    }
}

// Display a roster slot
function slot_row(
    array $slot,
    int $week,
    int $leagueId,
    string $csrf,
    array $lineup,
    array $slotNames
): void {
    [$label, $name, $pos, $nfl, $points, $playerId] = $slot;
    ?>
    <tr>
        <td class="slot-label">
            <?= htmlspecialchars($label) ?>
        </td>

        <?php if ($playerId === null): ?>

            <td class="empty-slot" colspan="2">
                Empty
            </td>

            <td class="num">-</td>

            <td class="action">
                <?php if ($week === 1): ?>
                    <a href="players.php?status=available"
                       class="btn-small primary">
                        Add player
                    </a>
                <?php endif; ?>
            </td>

        <?php else: ?>

            <td>
                <div class="player-name">
                    <?= htmlspecialchars($name) ?>
                </div>

                <small>
                    <?= htmlspecialchars($nfl) ?>
                </small>
            </td>

            <td>
                <span class="pos-badge pos-<?= htmlspecialchars(strtolower($pos ?? '')) ?>">
                    <?= htmlspecialchars($pos ?? '') ?>
                </span>
            </td>

            <td class="num">
                <?= number_format($points, 1) ?>
            </td>

            <td class="action">

                <?php if ($week === 1): ?>

                    <?php $targets = swap_targets($label, $lineup); ?>

                    <?php if ($targets !== []): ?>
                        <details>
                            <summary class="btn-small">Change</summary>
                            <form method="POST" action="team.php?week=<?= $week ?>">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                                <input type="hidden" name="league_id" value="<?= $leagueId ?>">
                                <input type="hidden" name="from_slot" value="<?= htmlspecialchars($label) ?>">
                                <select name="to_slot" aria-label="Destination slot" required>
                                    <option value="">Select slot</option>
                                    <?php foreach ($targets as $target): ?>
                                        <option value="<?= htmlspecialchars($target) ?>">
                                            <?= htmlspecialchars($target . ' - ' . $slotNames[$target]) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" name="swap_players" class="btn-small primary">Save</button>
                            </form>
                        </details>
                    <?php else: ?>
                        <button type="button" class="btn-small" disabled>Change</button>
                    <?php endif; ?>

                    <form method="POST"
                          action="team.php?week=<?= $week ?>"
                          onsubmit="return confirm('Are you sure you want to drop this player?');">

                        <input type="hidden"
                               name="csrf"
                               value="<?= htmlspecialchars($csrf) ?>">

                        <input type="hidden"
                               name="player_id"
                               value="<?= (int) $playerId ?>">

                        <input type="hidden"
                               name="league_id"
                               value="<?= $leagueId ?>">

                        <button type="submit"
                                name="drop_player"
                                class="btn-small">
                            Drop
                        </button>

                    </form>

                <?php endif; ?>

            </td>

        <?php endif; ?>
    </tr>
    <?php
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | My Team</title>

    <link rel="stylesheet" href="/assets/css/styles.css">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page">

    <?php
    $activePage = 'team';
    include __DIR__ . '/../src/sidebar.php';
    ?>

    <div class="main-content">

        <main class="dashboard">

            <section class="welcome-section">

                <h1>My Team</h1>

                <div class="team-controls">

                    <?php league_select(['week' => $week]); ?>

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

                </div>

            </section>

            <?php if (isset($_GET['dropped'])): ?>

                <div class="panel" role="status">
                    <p>Player dropped successfully.</p>
                </div>

            <?php endif; ?>

            <?php if (isset($_GET['swapped'])): ?>
                <div class="panel" role="status">
                    <p>Lineup updated successfully.</p>
                </div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>

                <div class="panel" role="alert">

                    <?php foreach ($errors as $error): ?>
                        <p><?= htmlspecialchars($error) ?></p>
                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <?php if ($teamId === 0): ?>

                <div class="panel">

                    <div class="panel-header">
                        <h2>No Team Selected</h2>
                    </div>

                    <p>Create or join a league to manage your fantasy team.</p>

                    <a href="leagues.php" class="btn-small primary">
                        View Leagues
                    </a>

                </div>

            <?php else: ?>

                <section class="lineup-stack">

                    <div class="panel">

                        <div class="panel-header">

                            <div>
                                <h2><?= htmlspecialchars($league['team']) ?></h2>

                                <p>
                                    <?= htmlspecialchars($league['name']) ?>
                                    &middot;
                                    Season <?= $seasonYear ?>
                                </p>
                            </div>

                            <p class="panel-total">
                                Week <?= $week ?> total:
                                <strong>
                                    <?= number_format($weekTotal, 1) ?>
                                </strong>
                            </p>

                        </div>

                    </div>

                    <div class="panel">

                        <div class="panel-header">

                            <h2>Starters</h2>

                            <p class="panel-total">
                                <?= count(array_filter(
                                    $starters,
                                    fn($slot) => $slot[5] !== null
                                )) ?>/7 players
                            </p>

                        </div>

                        <div class="table-wrapper">

                            <table>

                                <thead>
                                    <tr>
                                        <th>Slot</th>
                                        <th>Player</th>
                                        <th>Pos</th>
                                        <th class="num">Points</th>
                                        <th></th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($starters as $slot): ?>
                                        <?php slot_row($slot, $week, $leagueId, $csrf, $lineup, $slotNames); ?>
                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    </div>

                    <div class="panel">

                        <div class="panel-header">

                            <h2>Bench</h2>

                            <p class="panel-total">
                                <?= count(array_filter(
                                    $bench,
                                    fn($slot) => $slot[5] !== null
                                )) ?>/7 players
                            </p>

                        </div>

                        <div class="table-wrapper">

                            <table>

                                <thead>
                                    <tr>
                                        <th>Slot</th>
                                        <th>Player</th>
                                        <th>Pos</th>
                                        <th class="num">Points</th>
                                        <th></th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($bench as $slot): ?>
                                        <?php slot_row($slot, $week, $leagueId, $csrf, $lineup, $slotNames); ?>
                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    </div>

                </section>

            <?php endif; ?>

        </main>

    </div>

</body>

</html>
