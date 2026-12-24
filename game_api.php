<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'db.php';
start_sakumon_session();
require_sakumon_login();

header('Content-Type: application/json; charset=utf-8');

function game_api_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $connection = db_connection();
    ensure_game_schema($connection);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stateRow = $connection->query(
            'SELECT state_json FROM game_state WHERE id = 1'
        )->fetch();
        $state = null;
        if ($stateRow) {
            $decodedState = json_decode((string) $stateRow['state_json'], true);
            if (is_array($decodedState)) {
                $state = $decodedState;
            }
        }

        $media = [];
        foreach ($connection->query(
            'SELECT character_id, avatar, background FROM game_character_media'
        )->fetchAll() as $row) {
            $media[$row['character_id']] = [
                'avatar' => $row['avatar'] !== null ? (string) $row['avatar'] : null,
                'background' => $row['background'] !== null ? (string) $row['background'] : null,
            ];
        }

        game_api_json(['state' => $state, 'media' => $media]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: GET, POST');
        game_api_json(['error' => 'Metode tidak didukung.'], 405);
    }

    $input = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($input)) {
        game_api_json(['error' => 'Data permintaan tidak valid.'], 400);
    }
    if (!hash_equals(sakumon_csrf_token(), (string) ($input['csrf_token'] ?? ''))) {
        game_api_json(['error' => 'Token keamanan tidak valid.'], 403);
    }

    $action = (string) ($input['action'] ?? '');
    if ($action === 'save_state') {
        $state = $input['state'] ?? null;
        if (!is_array($state)) {
            game_api_json(['error' => 'State turnamen tidak valid.'], 400);
        }
        $stateJson = json_encode($state, JSON_UNESCAPED_UNICODE);
        if ($stateJson === false || strlen($stateJson) > 16000000) {
            game_api_json(['error' => 'Data turnamen terlalu besar.'], 413);
        }
        $statement = $connection->prepare(
            'INSERT INTO game_state (id, state_json) VALUES (1, ?)
             ON DUPLICATE KEY UPDATE state_json = VALUES(state_json)'
        );
        $statement->execute([$stateJson]);
        game_api_json(['saved' => true]);
    }

    if ($action === 'save_media') {
        $characterId = (string) ($input['character_id'] ?? '');
        if ($characterId === '' || strlen($characterId) > 100) {
            game_api_json(['error' => 'ID karakter tidak valid.'], 400);
        }
        $avatar = $input['avatar'] ?? null;
        $background = $input['background'] ?? null;
        foreach ([$avatar, $background] as $image) {
            if ($image !== null && (!is_string($image) || strlen($image) > 16000000 || !str_starts_with($image, 'data:image/'))) {
                game_api_json(['error' => 'Gambar karakter tidak valid atau terlalu besar.'], 413);
            }
        }
        $statement = $connection->prepare(
            'INSERT INTO game_character_media (character_id, avatar, background)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE avatar = VALUES(avatar), background = VALUES(background)'
        );
        $statement->execute([$characterId, $avatar, $background]);
        game_api_json(['saved' => true]);
    }

    if ($action === 'delete_media') {
        $characterId = (string) ($input['character_id'] ?? '');
        if ($characterId === '' || strlen($characterId) > 100) {
            game_api_json(['error' => 'ID karakter tidak valid.'], 400);
        }
        $statement = $connection->prepare(
            'DELETE FROM game_character_media WHERE character_id = ?'
        );
        $statement->execute([$characterId]);
        game_api_json(['deleted' => true]);
    }

    game_api_json(['error' => 'Aksi tidak dikenal.'], 400);
} catch (Throwable $exception) {
    error_log('SakuMon game database error: ' . $exception->getMessage());
    game_api_json(['error' => 'Database game belum dapat digunakan.'], 500);
}
