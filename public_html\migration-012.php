<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
$config = require __DIR__ . '/private/config.php';
if (!preg_match('/^Bearer ([A-Za-z0-9_-]{40,128})$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $match)) {
    http_response_code(401);
    echo json_encode(['error' => 'Authentication required']);
    exit;
}
try {
    $db = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
    $check = $db->prepare('SELECT clan_role FROM members WHERE token_hash = ?');
    $check->execute([hash('sha256', $match[1])]);
    if ($check->fetchColumn() !== 'developer') {
        http_response_code(403);
        echo json_encode(['error' => 'Developer access required']);
        exit;
    }
    $columns = [];
    foreach ($db->query('SHOW COLUMNS FROM clan_events')->fetchAll(PDO::FETCH_ASSOC) as $column) $columns[$column['Field']] = true;
    if (!isset($columns['access_mode'])) $db->exec("ALTER TABLE clan_events ADD COLUMN access_mode ENUM('clan','invite') NOT NULL DEFAULT 'clan'");
    $db->exec('CREATE TABLE IF NOT EXISTS clan_event_invites (event_id BIGINT UNSIGNED NOT NULL, member_id BIGINT UNSIGNED NOT NULL, invited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (event_id, member_id), FOREIGN KEY (event_id) REFERENCES clan_events(id) ON DELETE CASCADE, FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE)');
    @unlink(__FILE__);
    echo json_encode(['ok' => true, 'migration' => 12]);
} catch (Throwable $error) {
    http_response_code(503);
    echo json_encode(['error' => 'Migration failed']);
}
