<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = require __DIR__ . '/private/config.php';
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer ([A-Za-z0-9_-]{40,128})$/', $authorization, $match)) {
    http_response_code(401);
    echo json_encode(['error' => 'Authentication required']);
    exit;
}
try {
    $db = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
    $auth = $db->prepare("SELECT clan_role FROM members WHERE token_hash = ?");
    $auth->execute([hash('sha256', $match[1])]);
    if ($auth->fetchColumn() !== 'developer') {
        http_response_code(403);
        echo json_encode(['error' => 'Developer access required']);
        exit;
    }
    $eventColumns = [];
    foreach ($db->query('SHOW COLUMNS FROM clan_events')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $eventColumns[$column['Field']] = true;
    }
    if (!isset($eventColumns['boss_target'])) $db->exec('ALTER TABLE clan_events ADD COLUMN boss_target VARCHAR(80) NULL');
    if (!isset($eventColumns['competition_ends_at'])) $db->exec('ALTER TABLE clan_events ADD COLUMN competition_ends_at DATETIME NULL');
    $memberColumns = [];
    foreach ($db->query('SHOW COLUMNS FROM clan_event_members')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $memberColumns[$column['Field']] = true;
    }
    if (!isset($memberColumns['kill_count'])) $db->exec('ALTER TABLE clan_event_members ADD COLUMN kill_count INT UNSIGNED NOT NULL DEFAULT 0');
    @unlink(__FILE__);
    echo json_encode(['ok' => true, 'migration' => 11]);
} catch (Throwable $error) {
    http_response_code(503);
    echo json_encode(['error' => 'Migration failed']);
}
