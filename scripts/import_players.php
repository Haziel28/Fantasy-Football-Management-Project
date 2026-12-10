<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';

try {
    $pdo = db();

    // Request NFL player data
    $url = 'https://api.sleeper.app/v1/players/nfl?active=true';

    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException('Could not initialize cURL.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    // retrieve the data
    $response = curl_exec($ch); // execute the API request
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE); // contains the returned data
    $curlError = curl_error($ch); // allows us to check for errors

    if ($response === false || $httpCode !== 200) {
        throw new RuntimeException(
            "Sleeper API request failed: HTTP $httpCode $curlError"
        );
    }
    // convert the JSON response into PHP data
    $players = json_decode(
        $response,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($players)) {
        throw new RuntimeException('Invalid player data.');
    }

    // Insert or update imported players
    $sql = "
        INSERT INTO player (
            sleeper_player_id,
            gsis_id,
            player_name,
            position,
            nfl_team,
            jersey_number
        )
        VALUES (
            :sleeper_id,
            :gsis_id,
            :player_name,
            :position,
            :nfl_team,
            :jersey_number
        )
        ON CONFLICT (sleeper_player_id)
        DO UPDATE SET
            gsis_id = EXCLUDED.gsis_id,
            player_name = EXCLUDED.player_name,
            position = EXCLUDED.position,
            nfl_team = EXCLUDED.nfl_team,
            jersey_number = EXCLUDED.jersey_number
    ";

    $stmt = $pdo->prepare($sql);

    $allowedPositions = ['QB', 'RB', 'WR', 'TE'];
    $count = 0;
    $gsisCount = 0;

    $pdo->beginTransaction();
    // insert or update each player in the database
    foreach ($players as $sleeperId => $player) {
        if (!is_array($player)) {
            continue;
        }

        $position = $player['position'] ?? null;

        if (!in_array($position, $allowedPositions, true)) {
            continue;
        }

        $name = $player['full_name'] ?? null;
        $name = is_string($name) ? trim($name) : '';

        if ($name === '') {
            continue;
        }

        $number = $player['number'] ?? null;

        if (
            !is_numeric($number)
            || (int)$number < 0
            || (int)$number > 99
        ) {
            $number = null;
        } else {
            $number = (int)$number;
        }

        $team = $player['team'] ?? null;

        $team = is_string($team) && $team !== ''
            ? $team
            : 'FA';

        $gsisId = $player['gsis_id'] ?? null;

        if (!is_string($gsisId) || trim($gsisId) === '') {
            $gsisId = null;
        } else {
            $gsisId = trim($gsisId);
        }

        $stmt->execute([
            ':sleeper_id' => (string)$sleeperId,
            ':gsis_id' => $gsisId,
            ':player_name' => $name,
            ':position' => $position,
            ':nfl_team' => $team,
            ':jersey_number' => $number
        ]);

        $count++;

        if ($gsisId !== null) {
            $gsisCount++;
        }
    }

    $pdo->commit();

    echo "Successfully processed $count NFL players!" . PHP_EOL;
    echo "Players with GSIS IDs: $gsisCount" . PHP_EOL;

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "Error: " . $e->getMessage() . PHP_EOL;
    exit(1);
}