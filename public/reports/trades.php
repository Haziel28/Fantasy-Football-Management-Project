<?php
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/league_context.php';
require_once __DIR__ . '/../../src/db.php';

// Which league to show: one of the user's leagues, or 0 for all of them
$leagueIds = array_map('intval', array_keys($LEAGUES));

$filter = filter_var($_GET['league_id'] ?? 0, FILTER_VALIDATE_INT);

if ($filter === false || ($filter !== 0 && !in_array($filter, $leagueIds, true))) {
    $filter = 0;
}

$shownLeagueIds = $filter === 0 ? $leagueIds : [$filter];

$trades = [];
$counts = ['TRADE' => 0, 'ADD' => 0, 'DROP' => 0];
$playersTraded = 0;

if ($shownLeagueIds) {
    $marks = implode(',', array_fill(0, count($shownLeagueIds), '?'));

    // Counts for the summary cards
    $stmt = db()->prepare("
        SELECT transaction_type, COUNT(*) AS total
        FROM league_transaction
        WHERE league_id IN ($marks)
        GROUP BY transaction_type
    ");

    $stmt->execute($shownLeagueIds);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[$row['transaction_type']] = (int) $row['total'];
    }

    $stmt = db()->prepare("
        SELECT COUNT(*)
        FROM transaction_line tl
        JOIN league_transaction lt ON lt.transaction_id = tl.transaction_id
        WHERE lt.transaction_type = 'TRADE'
            AND lt.league_id IN ($marks)
    ");

    $stmt->execute($shownLeagueIds);
    $playersTraded = (int) $stmt->fetchColumn();

    // The 100 most recent trades
    $stmt = db()->prepare("
        SELECT
            lt.transaction_id,
            lt.date_acquired,
            lt.team_id AS sender_id,
            l.league_name,
            t.team_name AS sender_name
        FROM league_transaction lt
        JOIN league l ON l.league_id = lt.league_id
        JOIN team t ON t.team_id = lt.team_id AND t.league_id = lt.league_id
        WHERE lt.transaction_type = 'TRADE'
            AND lt.league_id IN ($marks)
        ORDER BY lt.date_acquired DESC, lt.transaction_id DESC
        LIMIT 100
    ");

    $stmt->execute($shownLeagueIds);
    $trades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // The players in those trades
    if ($trades) {
        $ids = array_map('intval', array_column($trades, 'transaction_id'));
        $lineMarks = implode(',', array_fill(0, count($ids), '?'));

        $stmt = db()->prepare("
            SELECT
                tl.transaction_id,
                tl.from_team_id,
                tl.to_team_id,
                p.player_name,
                ft.team_name AS from_team_name,
                tt.team_name AS to_team_name
            FROM transaction_line tl
            JOIN player p ON p.player_id = tl.player_id
            LEFT JOIN team ft ON ft.team_id = tl.from_team_id
            LEFT JOIN team tt ON tt.team_id = tl.to_team_id
            WHERE tl.transaction_id IN ($lineMarks)
            ORDER BY tl.transaction_id, tl.line_number
        ");

        $stmt->execute($ids);

        $lines = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lines[(int) $row['transaction_id']][] = $row;
        }

        // Work out who sent what, from the point of view of the team that made the trade
        foreach ($trades as &$trade) {
            $sender = (int) $trade['sender_id'];
            $trade['sent'] = [];
            $trade['received'] = [];
            $trade['receiver_name'] = '';

            foreach ($lines[(int) $trade['transaction_id']] ?? [] as $line) {
                if ((int) $line['from_team_id'] === $sender) {
                    $trade['sent'][] = $line['player_name'];
                    $trade['receiver_name'] = $line['to_team_name'] ?? '';
                } else {
                    $trade['received'][] = $line['player_name'];
                }
            }
        }
        unset($trade);
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fantasy Football Manager | Trade History</title>

    <link rel="stylesheet" href="../assets/css/styles.css">

    <!-- Icons -->
    <link rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>

<body class="dashboard-page trade-history-page">

    <?php
    // Reuse the existing sidebar
    $activePage = 'trades';
    include __DIR__ . '/../../src/sidebar.php';
    ?>

    <div class="main-content">
        <main class="dashboard">

            <!-- Page Heading -->
            <section class="welcome-section">
                <div>
                    <h1>Trade History</h1>
                    <p class="trade-subtitle">
                        View previous trades and track player transactions.
                    </p>
                </div>

                <a href="/trade.php" class="btn-small primary">
                    Make a Trade
                </a>
            </section>

            <!-- Summary Cards -->
            <section class="stats-grid">

                <div class="stat-card">
                    <div class="stat-icon blue">
                        <i class="fa-solid fa-right-left"></i>
                    </div>
                    <div>
                        <p>Total Trades</p>
                        <h2><?= $counts['TRADE'] ?></h2>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon green">
                        <i class="fa-solid fa-people-arrows"></i>
                    </div>
                    <div>
                        <p>Players Traded</p>
                        <h2><?= $playersTraded ?></h2>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon yellow">
                        <i class="fa-solid fa-user-plus"></i>
                    </div>
                    <div>
                        <p>Players Added</p>
                        <h2><?= $counts['ADD'] ?></h2>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon blue">
                        <i class="fa-solid fa-user-minus"></i>
                    </div>
                    <div>
                        <p>Players Dropped</p>
                        <h2><?= $counts['DROP'] ?></h2>
                    </div>
                </div>

            </section>

            <!-- Filters -->
            <section class="panel trade-filter-panel">

                <div>
                    <h2>Trade Transactions</h2>
                    <p>Browse trades across your fantasy leagues.</p>
                </div>

                <form method="get" class="trade-filters">
                    <select class="trade-select"
                            name="league_id"
                            aria-label="Select league"
                            onchange="this.form.submit()">

                        <option value="0">All Leagues</option>

                        <?php foreach ($LEAGUES as $l): ?>
                            <option value="<?= (int) $l['id'] ?>"
                                <?= (int) $l['id'] === $filter ? 'selected' : '' ?>>
                                <?= e($l['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <noscript>
                        <button type="submit" class="btn-small">Go</button>
                    </noscript>
                </form>

            </section>

            <!-- Trade History Table -->
            <section class="panel trade-history-panel">

                <div class="panel-header">
                    <h2>Recent Trades</h2>
                    <span class="trade-count"><?= $counts['TRADE'] ?> Total Trades</span>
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
                                    <td colspan="5">No trades yet.</td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($trades as $trade): ?>
                                <tr>
                                    <td>
                                        <?= e(date('M j, Y', strtotime($trade['date_acquired']))) ?>
                                    </td>
                                    <td><?= e($trade['league_name']) ?></td>
                                    <td><strong><?= e($trade['sender_name']) ?></strong></td>
                                    <td><strong><?= e($trade['receiver_name']) ?></strong></td>
                                    <td>
                                        <div class="trade-players">
                                            <span><?= e(implode(', ', $trade['sent'])) ?></span>
                                            <i class="fa-solid fa-right-left"></i>
                                            <span><?= e(implode(', ', $trade['received'])) ?></span>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>

                    </table>
                </div>

            </section>

        </main>
    </div>

</body>
</html>