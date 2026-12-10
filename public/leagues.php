<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/league_context.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/roster.php';

// ensuring the user is logged in
require_login();
$userId = (int) $_SESSION['user_id'];
$errors = [];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}


 // Create a new fantasy league
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['create_league'])) {

    $leagueName = trim($_POST['league_name'] ?? '');
    $teamName = trim($_POST['team_name'] ?? '');
    $seasonYear = 2026;
    // invite code variable
    $inviteCode = strtoupper(bin2hex(random_bytes(6)));

    if (!hash_equals($_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? '')) {
        $errors[] = "Invalid form submission.";
    }

    if ($leagueName === '' || strlen($leagueName) > 100) {
        $errors[] = "Enter a valid league name.";
    }

    if ($teamName === '' || strlen($teamName) > 100) {
        $errors[] = "Enter a valid team name.";
    }

    if (!$errors) {
        $pdo = db();

        try {
            $pdo->beginTransaction();

            // Create the league
            $stmt = $pdo->prepare("
                INSERT INTO league
                    (league_name, season_year, user_id, invite_code)
                VALUES
                    (:league_name, :season_year, :user_id, :invite_code)
                RETURNING league_id
            ");

            $stmt->execute([
                'league_name' => $leagueName,
                'season_year' => $seasonYear,
                'user_id' => $userId,
                'invite_code' => $inviteCode
            ]);

            $leagueId = (int) $stmt->fetchColumn();

            // Create the owner's fantasy team
            $stmt = $pdo->prepare("
                INSERT INTO team
                    (team_name, league_id, user_id)
                VALUES
                    (:team_name, :league_id, :user_id)
                RETURNING team_id
            ");

            $stmt->execute([
                'team_name' => $teamName,
                'league_id' => $leagueId,
                'user_id' => $userId
            ]);

            $teamId = (int) $stmt->fetchColumn();

            // Initialize weekly roster slots
            initialize_roster($pdo, $teamId);

            $pdo->commit();

            $_SESSION['league_id'] = $leagueId;

            header('Location: leagues.php?created=1');
            exit;

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log($e->getMessage());
            $errors[] = "Unable to create league.";
        }
    }
}


 
// Join an existing league
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['join_league'])) {
    // normalize the invite code 
    $inviteCode = strtoupper(trim($_POST['invite_code'] ?? ''));
    $teamName = trim($_POST['team_name'] ?? '');

    if (!hash_equals($_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? '')) {
        $errors[] = "Invalid form submission.";
    }
    // validate the invite code and team
    if (!preg_match('/^[A-F0-9]{12}$/', $inviteCode)) {
        $errors[] = "Enter a valid invitation code.";
    }

    if ($teamName === '' || strlen($teamName) > 100) {
        $errors[] = "Enter a valid team name.";
    }

    if (!$errors) {
        $pdo = db();

        // search postgres for the league with the invite code 
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT league_id
                FROM league
                WHERE invite_code = :invite_code
            ");

            $stmt->execute([
                'invite_code' => $inviteCode
            ]);

            $leagueId = $stmt->fetchColumn();

            if ($leagueId === false) {
                $errors[] = "Invitation code not found.";
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO team
                        (team_name, league_id, user_id)
                    VALUES
                        (:team_name, :league_id, :user_id)
                    ON CONFLICT (league_id, user_id)
                    DO NOTHING
                    RETURNING team_id
                ");

                $stmt->execute([
                    'team_name' => $teamName,
                    'league_id' => $leagueId,
                    'user_id' => $userId
                ]);

                $teamId = $stmt->fetchColumn();

                if ($teamId === false) {
                    $errors[] = "You already belong to this league.";
                    $pdo->rollBack();
                } else {
                    initialize_roster($pdo, (int) $teamId);

                    $pdo->commit();

                    $_SESSION['league_id'] = (int) $leagueId;

                    header('Location: leagues.php?joined=1');
                    exit;
                }
            }

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log($e->getMessage());
            $errors[] = "Unable to join league.";
        }
    }
}


// Delete a league owned by the current user
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_league'])) {
    $leagueId = filter_var($_POST['league_id'] ?? '', FILTER_VALIDATE_INT);
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $errors[] = 'Invalid form submission.';
    } elseif (!$leagueId || $leagueId < 1) {
        $errors[] = 'Invalid league.';
    } else {
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT league_id FROM league WHERE league_id = :id AND user_id = :owner FOR UPDATE');
            $stmt->execute(['id' => $leagueId, 'owner' => $userId]);
            if ($stmt->fetchColumn() === false) {
                throw new RuntimeException('Only the league creator can delete this league.');
            }
            $stmt = $pdo->prepare('DELETE FROM transaction_line WHERE league_id = :id');
            $stmt->execute(['id' => $leagueId]);
            $stmt = $pdo->prepare('DELETE FROM transaction WHERE league_id = :id');
            $stmt->execute(['id' => $leagueId]);
            $stmt = $pdo->prepare('DELETE FROM league WHERE league_id = :id AND user_id = :owner');
            $stmt->execute(['id' => $leagueId, 'owner' => $userId]);
            $pdo->commit();
            if ((int) ($_SESSION['league_id'] ?? 0) === $leagueId) {
                unset($_SESSION['league_id']);
            }
            header('Location: leagues.php?deleted=1');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log($e->getMessage());
            $errors[] = $e instanceof PDOException ? 'Unable to delete league.' : 'Unable to delete league or you are not its creator.';
        }
    }
}

// Existing league selection
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !isset($_POST['create_league'])
    && !isset($_POST['join_league'])
    && !isset($_POST['delete_league'])
    && isset($LEAGUES[(int) ($_POST['league_id'] ?? 0)])) {

    $_SESSION['league_id'] = (int) $_POST['league_id'];

    header('Location: leagues.php');
    exit;
}

$current = current_league();
$canDelete = false;
if ((int) $current['id'] > 0) {
    $stmt = db()->prepare('SELECT 1 FROM league WHERE league_id = :id AND user_id = :owner');
    $stmt->execute(['id' => $current['id'], 'owner' => $userId]);
    $canDelete = $stmt->fetchColumn() !== false;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | Leagues</title>

    <link rel="stylesheet" href="/assets/css/styles.css">

    <!-- Icons -->
    <link rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">

</head>

<body class="dashboard-page">

    <?php
    $activePage = 'leagues';
    include __DIR__ . '/../src/sidebar.php';
    ?>

    <!-- Main body -->
    <div class="main-content">

        <main class="dashboard">

            <section class="welcome-section">
                <h1>Leagues</h1>
            </section>


<div class="panel" style="margin-bottom: 20px;">

    <div class="panel-header">
        <h2>Create a League</h2>
    </div>

    <?php if (isset($_GET['deleted'])): ?>
        <p role="status" style="color: green;">League deleted successfully!</p>
    <?php endif; ?>

    <?php if (isset($_GET['created'])): ?>
        <p style="color: green;">
            League created successfully!
        </p>
    <?php endif; ?>

    <?php foreach ($errors as $error): ?>
        <p style="color: red;">
            <?= htmlspecialchars($error) ?>
        </p>
    <?php endforeach; ?>

    <form method="POST" class="create-league-form">

        <input type="hidden" name="csrf_token"
            value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

        <div class="input-box">
            <input type="text"
                name="league_name"
                class="input-field"
                placeholder="League Name"
                maxlength="100"
                required>
        </div>

        <div class="input-box">
            <input type="text"
                name="team_name"
                class="input-field"
                placeholder="Your Team Name"
                maxlength="100"
                required>
        </div>

        <p>Season: 2026</p>
        <p>Scoring: Full PPR</p>

        <button type="submit"
            name="create_league"
            class="btn-small primary">
            Create League
        </button>

    </form>

</div>


<div class="panel create-league-panel">

    <div class="panel-header">
        <h2>Join a League</h2>
    </div>

    <?php if (isset($_GET['joined'])): ?>
        <p style="color: green;">
            League joined successfully!
        </p>
    <?php endif; ?>

    <form method="POST" class="create-league-form">

        <input type="hidden" name="csrf_token"
            value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

        <div class="input-box">
            <input type="text"
                name="invite_code"
                class="input-field"
                placeholder="Invitation Code"
                maxlength="12"
                required>
        </div>

        <div class="input-box">
            <input type="text"
                name="team_name"
                class="input-field"
                placeholder="Your Team Name"
                maxlength="100"
                required>
        </div>

        <button type="submit"
            name="join_league"
            class="btn-small primary">
            Join League
        </button>

    </form>

</div>


            <section class="leagues-layout">

                <!-- Left: the selected league -->
                <div class="panel">
                    <div class="panel-header">
                        <h2><?= htmlspecialchars($current['name']) ?></h2>
                        <p class="panel-total">My team: <strong><?= htmlspecialchars($current['team']) ?></strong></p>
                    </div>

                    <div class="league-facts">
                        <div><small>Record</small><strong><?= htmlspecialchars($current['record']) ?></strong></div>
                        <div><small>Rank</small><strong>#<?= (int) $current['rank'] ?></strong></div>
                        <div><small>Teams</small><strong><?= (int) $current['teams'] ?></strong></div>
                    </div>


            <?php if ($current['id'] !== 0): ?>
            <div class="league-invite">
            <small>Invitation Code</small>
            <strong><?= htmlspecialchars($current['invite_code'] ?? '') ?></strong>
                <p>Share this code with friends to join your league.</p>
                </div>
            <?php endif;    ?>


                    <div class="league-actions">
                        <a href="team.php" class="btn-small primary">My Team</a>
                        <a href="players.php" class="btn-small">Players</a>
                        <?php if ($canDelete): ?>
                            <form method="post" onsubmit="return confirm('Permanently delete the selected league, all its teams, rosters, matchups and transaction history? This cannot be undone.');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="league_id" value="<?= (int) $current['id'] ?>">
                                <button type="submit" name="delete_league" class="btn-small" style="color: #b91c1c; border-color: #fecaca;">
                                    <i class="fa-solid fa-trash"></i> Delete League
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Right: every league the user is in -->
                <div class="panel">
                    <div class="panel-header">
                        <h2>My Leagues</h2>
                        <p class="panel-total"><strong><?= count($LEAGUES) ?></strong> total</p>
                    </div>

                    <ul class="league-list">
                        <?php foreach ($LEAGUES as $l): ?>
                            <?php $isCurrent = $l['id'] === $current['id']; ?>
                            <li>
                                <form method="post">
                                    <input type="hidden" name="league_id" value="<?= $l['id'] ?>">
                                    <button type="submit"
                                        class="league-item<?= $isCurrent ? ' selected' : '' ?>"
                                        <?= $isCurrent ? 'aria-current="true"' : '' ?>>
                                        <span>
                                            <div class="player-name"><?= htmlspecialchars($l['name']) ?></div>
                                            <small><?= htmlspecialchars($l['team']) ?> &middot; <?= htmlspecialchars($l['record']) ?></small>
                                        </span>
                                        <?php if ($isCurrent): ?>
                                            <span class="pos-badge pos-te">Selected</span>
                                        <?php else: ?>
                                            <i class="fa-solid fa-chevron-right"></i>
                                        <?php endif; ?>
                                    </button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>

            </section>

        </main>
    </div>

</body>

</html>