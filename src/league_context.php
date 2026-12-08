
<?php
// Shared logic for retrieving and selecting a user's leagues.

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db.php';

$pdo = db();
$userId = (int) $_SESSION['user_id'];

// Retrieve leagues that the logged-in user belongs to.
$stmt = $pdo->prepare("
    SELECT
        l.league_id,
        l.league_name,
        l.season_year,
        l.invite_code,
        t.team_id,
        t.team_name,
        (
            SELECT COUNT(*)
            FROM team t2
            WHERE t2.league_id = l.league_id
        ) AS team_count
    FROM league l
    JOIN team t ON l.league_id = t.league_id
    WHERE t.user_id = :user_id
    ORDER BY l.league_id
");

$stmt->execute(['user_id' => $userId]);

$LEAGUES = [];

// Convert database results into the existing league format.
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $id = (int) $row['league_id'];

    $LEAGUES[$id] = [
        'id' => $id,
        'name' => $row['league_name'],
        'team' => $row['team_name'],
        'team_id' => (int) $row['team_id'],
        'season' => (int) $row['season_year'],
        'invite_code' => $row['invite_code'],
        'teams' => (int) $row['team_count'],
        'record' => '0-0',
        'rank' => 0
    ];
}

// Switch leagues only if the user belongs to that league.
if (isset($_GET['league'])
    && isset($LEAGUES[(int) $_GET['league']])) {

    $_SESSION['league_id'] = (int) $_GET['league'];
}

// Remove an invalid or outdated league selection.
if (isset($_SESSION['league_id'])
    && !isset($LEAGUES[$_SESSION['league_id']])) {

    unset($_SESSION['league_id']);
}

// Automatically select the first league.
if (!isset($_SESSION['league_id']) && !empty($LEAGUES)) {
    $_SESSION['league_id'] = array_key_first($LEAGUES);
}

// Return the currently selected league.
function current_league(): array
{
    global $LEAGUES;

//    $id = $_SESSION['league_id'] ?? null;
      $id = $_SESSION['league_id'] ?? 0;

    return $LEAGUES[$id] ?? [
        'id' => 0,
        'name' => 'No League Selected',
        'team' => 'No Team',
        'team_id' => 0,
        'season' => 2026,
        'invite_code' => '',
        'teams' => 0,
        'record' => '0-0',
        'rank' => 0
    ];
}

// Print the league selection dropdown.
function league_select(array $keep = []): void
{
    global $LEAGUES;

    $current = current_league()['id'];

    if (empty($LEAGUES)) {
        echo '<a href="/leagues.php" class="btn-small primary">
                Create or Join a League
              </a>';
        return;
    }
?>
    <form method="get">
        <?php foreach ($keep as $k => $v): ?>
            <input type="hidden"
                name="<?= htmlspecialchars($k) ?>"
                value="<?= htmlspecialchars((string) $v) ?>">
        <?php endforeach; ?>

        <select class="team-select"
            name="league"
            aria-label="Choose league"
            onchange="this.form.submit()">

            <?php foreach ($LEAGUES as $l): ?>
                <option value="<?= $l['id'] ?>"
                    <?= $l['id'] === $current ? 'selected' : '' ?>>

                    <?= htmlspecialchars($l['name']) ?>

                </option>
            <?php endforeach; ?>

        </select>

        <noscript>
            <button type="submit" class="btn-small">Go</button>
        </noscript>
    </form>
<?php
}
