<?php
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/league_context.php';
require_once __DIR__ . '/../../src/db.php';

$league = current_league();
$leagueId = (int) $league['id'];
$seasonYear = (int) $league['season'];

$trades = [];

$counts = [
    'ADD' => 0,
    'DROP' => 0,
    'TRADE' => 0
];

if ($leagueId !== 0) {

    // Count league transactions
    $stmt = db()->prepare("
        SELECT
            tr.transaction_type,
            COUNT(*) AS total
        FROM transaction tr
        JOIN league l ON l.league_id = tr.league_id
        WHERE tr.league_id = :league_id
            AND l.season_year = :season_year
        GROUP BY tr.transaction_type
    ");

    $stmt->execute([
        'league_id' => $leagueId,
        'season_year' => $seasonYear
    ]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[$row['transaction_type']] = (int) $row['total'];
    }

    // Retrieve completed trades
    $stmt = db()->prepare("
        SELECT
            tr.transaction_id,
            tr.transaction_date,
            tr.team_id AS initiating_team_id,
            l.league_name,
            l.season_year,
            tl.line_number,
            tl.from_team_id,
            tl.to_team_id,
            p.player_name,
            ft.team_name AS from_team_name,
            tt.team_name AS to_team_name,
            fu.username AS from_username,
            tu.username AS to_username
        FROM transaction tr
        JOIN league l
            ON tr.league_id = l.league_id
        JOIN transaction_line tl
            ON tr.transaction_id = tl.transaction_id
            AND tr.league_id = tl.league_id
        JOIN player p
            ON tl.player_id = p.player_id
        JOIN team ft
            ON tl.from_team_id = ft.team_id
        JOIN team tt
            ON tl.to_team_id = tt.team_id
        JOIN account_user fu
            ON ft.user_id = fu.user_id
        JOIN account_user tu
            ON tt.user_id = tu.user_id
        WHERE tr.transaction_type = 'TRADE'
            AND tr.league_id = :league_id
            AND l.season_year = :season_year
        ORDER BY
            tr.transaction_date DESC,
            tr.transaction_id DESC,
            tl.line_number
    ");

    $stmt->execute([
        'league_id' => $leagueId,
        'season_year' => $seasonYear
    ]);

    // Group player movements by transaction
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int) $row['transaction_id'];

        $outgoing =
            (int) $row['from_team_id']
            === (int) $row['initiating_team_id'];

        if (!isset($trades[$id])) {
            $trades[$id] = [
                'transaction_date' => $row['transaction_date'],
                'league_name' => $row['league_name'],
                'season_year' => $row['season_year'],
                'sender_name' => $outgoing
                    ? $row['from_team_name']
                    : $row['to_team_name'],
                'receiver_name' => $outgoing
                    ? $row['to_team_name']
                    : $row['from_team_name'],
                'sender_username' => $outgoing
                    ? $row['from_username']
                    : $row['to_username'],
                'receiver_username' => $outgoing
                    ? $row['to_username']
                    : $row['from_username'],
                'sent' => [],
                'received' => []
            ];
        }

        if ($outgoing) {
            $trades[$id]['sent'][] = $row['player_name'];
        } else {
            $trades[$id]['received'][] = $row['player_name'];
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | Trade History</title>

    <link rel="stylesheet" href="/assets/css/styles.css">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page">

    <?php
    $activePage = 'trades';
    include __DIR__ . '/../../src/sidebar.php';
    ?>

    <div class="main-content">

        <main class="dashboard">

            <section class="welcome-section">

                <h1>Trade History</h1>

                <div class="team-controls">

                    <?php league_select(); ?>

                    <a href="/trade.php" class="btn-small primary">
                        Make a Trade
                    </a>

                </div>

            </section>

            <?php if ($leagueId === 0): ?>

                <section class="panel">

                    <div class="panel-header">
                        <h2>No League Selected</h2>
                    </div>

                    <p>
                        Create or join a league to view trade history.
                    </p>

                    <a href="/leagues.php" class="btn-small primary">
                        View Leagues
                    </a>

                </section>

            <?php else: ?>

                <section class="panel">

                    <div class="panel-header">

                        <h2><?= e($league['name']) ?></h2>

                        <p>Season <?= $seasonYear ?></p>

                    </div>

                    <div class="trade-columns">

                        <div class="panel">

                            <h3>Total Trades</h3>

                            <p><?= $counts['TRADE'] ?></p>

                        </div>

                        <div class="panel">

                            <h3>Players Added</h3>

                            <p><?= $counts['ADD'] ?></p>

                        </div>

                        <div class="panel">

                            <h3>Players Dropped</h3>

                            <p><?= $counts['DROP'] ?></p>

                        </div>

                    </div>

                </section>

                <section class="panel trade-history-panel">

                    <div class="panel-header">

                        <h2>Recent Trades</h2>

                        <span class="trade-count">
                            <?= $counts['TRADE'] ?> Total Trades
                        </span>

                    </div>

                    <div class="trade-table-wrapper">

                        <table class="trade-table">

                            <thead>

                                <tr>
                                    <th>Date</th>
                                    <th>League</th>
                                    <th>Team Sending</th>
                                    <th>Team Receiving</th>
                                    <th>Players Exchanged</th>
                                </tr>

                            </thead>

                            <tbody>

                                <?php if (!$trades): ?>

                                    <tr>
                                        <td colspan="5">
                                            No trades yet.
                                        </td>
                                    </tr>

                                <?php endif; ?>

                                <?php foreach ($trades as $trade): ?>

                                    <tr>

                                        <td>
                                            <?= e(date(
                                                'M j, Y',
                                                strtotime($trade['transaction_date'])
                                            )) ?>
                                        </td>

                                        <td>
                                            <?= e($trade['league_name']) ?>
                                            <small>
                                                <?= (int) $trade['season_year'] ?>
                                            </small>
                                        </td>

                                        <td>

                                            <strong>
                                                <?= e($trade['sender_name']) ?>
                                            </strong>

                                            <div>
                                                <small>
                                                    <?= e($trade['sender_username']) ?>
                                                </small>
                                            </div>

                                        </td>

                                        <td>

                                            <strong>
                                                <?= e($trade['receiver_name']) ?>
                                            </strong>

                                            <div>
                                                <small>
                                                    <?= e($trade['receiver_username']) ?>
                                                </small>
                                            </div>

                                        </td>

                                        <td>

                                            <div class="trade-players">

                                                <span>
                                                    <?= e(implode(', ', $trade['sent'])) ?>
                                                </span>

                                                <i class="fa-solid fa-right-left"></i>

                                                <span>
                                                    <?= e(implode(', ', $trade['received'])) ?>
                                                </span>

                                            </div>

                                        </td>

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