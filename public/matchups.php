<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/league_context.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/schedule.php';

$league = current_league();
$leagueId = (int) $league['id'];
$teamId = (int) $league['team_id'];
$seasonYear = (int) $league['season'];
$userId = (int) $_SESSION['user_id'];

$week = max(1, min(SCHEDULE_WEEKS, (int) ($_GET['week'] ?? 1)));
$errors = [];
$csrf = csrf_token();

// Create the league schedule (league creator only)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['create_schedule'])) {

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
    } else {
        try {
            generate_schedule(db(), $leagueId, $userId);

            header('Location: matchups.php?scheduled=1');
            exit;

        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = "Unable to create the schedule.";
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

// Finalize a week (league creator only)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['finalize_week'])) {

    $submittedLeague = filter_var(
        $_POST['league_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    $finalWeek = filter_var(
        $_POST['week'] ?? '',
        FILTER_VALIDATE_INT
    );

    if (!csrf_valid()) {
        $errors[] = "Invalid form submission.";
    } elseif ($leagueId === 0) {
        $errors[] = "You must join a league first.";
    } elseif ($submittedLeague !== $leagueId) {
        $errors[] = "Your selected league has changed. Please try again.";
    }  elseif ($finalWeek === false || $finalWeek < 1 || $finalWeek > SCHEDULE_WEEKS) {
        $errors[] = "Invalid week.";
    } else {
        try {
            finalize_week(db(), $leagueId, $userId, $seasonYear, $finalWeek);

            header('Location: matchups.php?week=' . $finalWeek . '&finalized=1');
            exit;

        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = "Unable to finalize the week.";
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$matchups = [];
$hasSchedule = false;
$isCreator = false;

if ($leagueId !== 0) {
    $matchups = league_matchups(db(), $leagueId, $week, $seasonYear);
    $hasSchedule = league_has_schedule(db(), $leagueId);
    $isCreator = is_league_creator(db(), $leagueId, $userId);
    $nextToFinalize = last_completed_week(db(), $leagueId) + 1;
}
$nextToFinalize = $nextToFinalize ?? 1;
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | Matchups</title>

    <link rel="stylesheet" href="/assets/css/styles.css">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page">

    <?php
    $activePage = 'matchups';
    include __DIR__ . '/../src/sidebar.php';
    ?>

    <div class="main-content">

        <main class="dashboard">

            <!-- Page Heading -->
            <section class="welcome-section matchups-heading">

                <h1>Matchups</h1>

                <div class="team-controls">

                    <?php league_select(['week' => $week]); ?>

                    <!-- Week Navigation -->
                    <div class="week-nav">

                        <a href="?<?= http_build_query(['week' => max(1, $week - 1)]) ?>">
                            <i class="fa-solid fa-chevron-left"></i>
                        </a>

                        <span>Week <?= $week ?></span>

                        <a href="?<?= http_build_query(['week' => min(SCHEDULE_WEEKS, $week + 1)]) ?>">
                            <i class="fa-solid fa-chevron-right"></i>
                        </a>

                    </div>

                </div>

            </section>

            <?php if (isset($_GET['scheduled'])): ?>

                <div class="panel" role="status">
                    <p>Schedule created.</p>
                </div>

            <?php endif; ?>

            <?php if (isset($_GET['finalized'])): ?>

                <div class="panel" role="status">
                    <p>Week finalized. Its rosters are now locked.</p>
                </div>

            <?php endif; ?>

            <?php if (!empty($errors)): ?>

                <div class="panel" role="alert">

                    <?php foreach ($errors as $error): ?>
                        <p><?= e($error) ?></p>
                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <?php if ($leagueId === 0): ?>

                <div class="panel">

                    <div class="panel-header">
                        <h2>No League Selected</h2>
                    </div>

                    <p>Create or join a league to see its matchups.</p>

                    <a href="leagues.php" class="btn-small primary">
                        View Leagues
                    </a>

                </div>

            <?php elseif (!$hasSchedule): ?>

                <div class="panel">

                    <div class="panel-header">
                        <h2>No Schedule Yet</h2>
                    </div>

                    <?php if ($isCreator): ?>

                        <p>
                            Create the schedule once every team has joined.
                            Each team plays every other team, and the order
                            repeats through week <?= SCHEDULE_WEEKS ?>.
                        </p>

                        <form method="post">

                            <input type="hidden"
                                   name="csrf"
                                   value="<?= e($csrf) ?>">

                            <input type="hidden"
                                   name="league_id"
                                   value="<?= $leagueId ?>">

                            <button type="submit"
                                    name="create_schedule"
                                    class="btn-small primary">
                                Create Schedule
                            </button>

                        </form>

                    <?php else: ?>

                        <p>The league creator has not made the schedule yet.</p>

                    <?php endif; ?>

                </div>

            <?php else: ?>

            <!-- Matchups Panel -->
            <section class="panel matchups-panel">

                <div class="panel-header">

                    <h2>Week <?= $week ?> Matchups</h2>

                    <p class="panel-total">
                        <?= count($matchups) ?> matchups
                    </p>

                </div>

                <p class="matchups-note">
                    Scores are the fantasy points of each team's starters. Until a week is finalized you only see your own score; everyone's scores and the winner appear once it is.
                    <?php if ($week < $nextToFinalize): ?>
                        This week is final.
                    <?php endif; ?>
                </p>

                <?php if ($isCreator && $matchups && $week === $nextToFinalize): ?>

                    <form method="post">

                        <input type="hidden"
                               name="csrf"
                               value="<?= e($csrf) ?>">

                        <input type="hidden"
                               name="league_id"
                               value="<?= $leagueId ?>">

                        <input type="hidden"
                               name="week"
                               value="<?= $week ?>">

                        <button type="submit"
                                name="finalize_week"
                                class="btn-small primary"
                                onclick="return confirm('Finalize Week <?= $week ?>? Rosters for this week will be locked.');">
                            Finalize Week <?= $week ?>
                        </button>

                    </form>

                <?php endif; ?>

                <!-- Matchup Cards -->
                <div class="matchups-grid">

                    <?php if (!$matchups): ?>
                        <p>No matchups this week.</p>
                    <?php endif; ?>

                    <?php foreach ($matchups as $matchup): ?>

                        <?php
                        $isMine = (int) $matchup['team_a_id'] === $teamId
                            || (int) $matchup['team_b_id'] === $teamId;

                        // Until the week is final, only your own score shows
                        $isFinal = $matchup['result'] !== null;
                        $showA = $isFinal || (int) $matchup['team_a_id'] === $teamId;
                        $showB = $isFinal || (int) $matchup['team_b_id'] === $teamId;
                        ?>

                        <article class="matchup-card<?= $isMine ? ' my-matchup' : '' ?>">

                            <div class="matchup-card-header">

                                <span>
                                    <i class="fa-solid fa-football"></i>
                                    Week <?= $week ?>
                                </span>

                                <?php if ($isMine): ?>
                                    <span class="matchup-my-label">
                                        My Matchup
                                    </span>
                                <?php endif; ?>

                            </div>

                            <!-- Team A -->
                            <div class="matchup-team-row">

                                <span class="matchup-team-name">
                                    <?= e($matchup['team_a_name']) ?>
                                </span>

                                <strong>
                                    <?= $showA ? number_format((float) $matchup['team_a_score'], 1) : '&mdash;' ?>
                                </strong>

                            </div>

                            <!-- Team B -->
                            <div class="matchup-team-row">

                                <span class="matchup-team-name">
                                    <?= e($matchup['team_b_name']) ?>
                                </span>

                                <strong>
                                    <?= $showB ? number_format((float) $matchup['team_b_score'], 1) : '&mdash;' ?>
                                </strong>

                            </div>
                                    <p class="matchup-status">

                            <?php if ($matchup['result'] === 'TEAM_A'): ?>

                            <i class="fa-solid fa-trophy"></i>
                            <?= e($matchup['team_a_name']) ?> wins

                            <?php elseif ($matchup['result'] === 'TEAM_B'): ?>

                            <i class="fa-solid fa-trophy"></i>
                            <?= e($matchup['team_b_name']) ?> wins

                            <?php elseif ($matchup['result'] === 'TIE'): ?>

                            Final Result: Tie

                            <?php else: ?>

                            Scores and winner shown once the week is finalized

                            <?php endif; ?>

</p>
                        </article>

                    <?php endforeach; ?>

                </div>

            </section>

            <?php endif; ?>

        </main>

    </div>

</body>
</html>