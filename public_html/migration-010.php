<?php
declare(strict_types=1);
$config = require __DIR__ . '/private/config.php';
$db = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (PHP_SAPI !== 'cli') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !preg_match('/^Bearer ([A-Za-z0-9_-]{40,128})$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $match)) { http_response_code(403); exit; }
    $auth = $db->prepare("SELECT 1 FROM members WHERE token_hash = ? AND clan_role = 'developer'");
    $auth->execute([hash('sha256', $match[1])]);
    if (!$auth->fetchColumn()) { http_response_code(403); exit; }
}
if (!$db->query("SELECT GET_LOCK('lucipurr_schema', 10)")->fetchColumn()) { http_response_code(503); exit; }
$db->exec("CREATE TABLE IF NOT EXISTS clan_migrations (version INT PRIMARY KEY)");
if ($db->query("SELECT 1 FROM clan_migrations WHERE version = 10")->fetchColumn()) exit("Already applied");
    if (!$db->query("SHOW COLUMNS FROM members LIKE 'clan_role'")->fetch()) $db->exec("ALTER TABLE members ADD clan_role ENUM('member','admin','creator','developer') NOT NULL DEFAULT 'member'");
    elseif (!str_contains((string)$db->query("SHOW COLUMNS FROM members LIKE 'clan_role'")->fetch(PDO::FETCH_ASSOC)['Type'], "'admin'")) $db->exec("ALTER TABLE members MODIFY clan_role ENUM('member','admin','creator','developer') NOT NULL DEFAULT 'member'");
    if (!$db->query("SHOW COLUMNS FROM party_members LIKE 'party_role'")->fetch()) $db->exec("ALTER TABLE party_members ADD party_role ENUM('member','admin') NOT NULL DEFAULT 'member'");
    if (!$db->query("SHOW COLUMNS FROM members LIKE 'can_create_events'")->fetch()) $db->exec('ALTER TABLE members ADD can_create_events BOOLEAN NOT NULL DEFAULT FALSE');
    if (!$db->query("SHOW COLUMNS FROM members LIKE 'party_status'")->fetch()) $db->exec("ALTER TABLE members ADD party_status VARCHAR(24) NOT NULL DEFAULT 'Available'");
    if (!$db->query("SHOW COLUMNS FROM members LIKE 'preferred_activity'")->fetch()) $db->exec("ALTER TABLE members ADD preferred_activity VARCHAR(40) NOT NULL DEFAULT ''");
    if (!$db->query("SHOW COLUMNS FROM members LIKE 'profile_description'")->fetch()) $db->exec("ALTER TABLE members ADD profile_description VARCHAR(240) NOT NULL DEFAULT ''");
    if (!$db->query("SHOW COLUMNS FROM activity LIKE 'value_gp'")->fetch()) {
        $db->exec('ALTER TABLE activity ADD item_id INT NULL, ADD item_name VARCHAR(80) NULL, ADD source_name VARCHAR(80) NULL, ADD quantity INT NULL, ADD value_gp BIGINT UNSIGNED NULL');
        $db->exec('CREATE INDEX activity_weekly_drops ON activity (kind, created_at, value_gp)');
    }
    $db->exec('CREATE TABLE IF NOT EXISTS clan_settings (id TINYINT UNSIGNED PRIMARY KEY, drop_threshold BIGINT UNSIGNED NOT NULL DEFAULT 1000000, auto_drops BOOLEAN NOT NULL DEFAULT TRUE, auto_clues BOOLEAN NOT NULL DEFAULT TRUE, auto_deaths BOOLEAN NOT NULL DEFAULT TRUE, auto_levels BOOLEAN NOT NULL DEFAULT TRUE, auto_achievements BOOLEAN NOT NULL DEFAULT TRUE, invite_expiry_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 120, max_event_capacity SMALLINT UNSIGNED NOT NULL DEFAULT 10, event_horizon_days SMALLINT UNSIGNED NOT NULL DEFAULT 30, default_profile_public BOOLEAN NOT NULL DEFAULT TRUE, default_location_sharing BOOLEAN NOT NULL DEFAULT FALSE, feed_moderation BOOLEAN NOT NULL DEFAULT TRUE)');
    foreach ([
        "max_event_capacity SMALLINT UNSIGNED NOT NULL DEFAULT 10",
        "event_horizon_days SMALLINT UNSIGNED NOT NULL DEFAULT 30",
        "default_profile_public BOOLEAN NOT NULL DEFAULT TRUE",
        "default_location_sharing BOOLEAN NOT NULL DEFAULT FALSE",
        "feed_moderation BOOLEAN NOT NULL DEFAULT TRUE"
    ] as $definition) {
        $column = strtok($definition, ' ');
        if (!$db->query("SHOW COLUMNS FROM clan_settings LIKE " . $db->quote($column))->fetch()) $db->exec("ALTER TABLE clan_settings ADD COLUMN $definition");
    }
    $db->exec('CREATE TABLE IF NOT EXISTS clan_admin_audit (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, actor_id BIGINT UNSIGNED NULL, actor_name VARCHAR(32) NOT NULL, action VARCHAR(64) NOT NULL, details VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX (created_at), FOREIGN KEY (actor_id) REFERENCES members(id) ON DELETE SET NULL)');
    $db->exec('INSERT IGNORE INTO clan_settings (id) VALUES (1)');
    $db->exec("UPDATE members SET clan_role = 'developer' WHERE name = 'Razza98'");
        $db->exec('CREATE TABLE IF NOT EXISTS clan_polls (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, creator_id BIGINT UNSIGNED NOT NULL, question VARCHAR(160) NOT NULL, is_closed BOOLEAN NOT NULL DEFAULT FALSE, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (creator_id) REFERENCES members(id) ON DELETE CASCADE)');
        $db->exec('CREATE TABLE IF NOT EXISTS clan_poll_options (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, poll_id BIGINT UNSIGNED NOT NULL, option_text VARCHAR(80) NOT NULL, FOREIGN KEY (poll_id) REFERENCES clan_polls(id) ON DELETE CASCADE)');
        $db->exec('CREATE TABLE IF NOT EXISTS clan_poll_votes (poll_id BIGINT UNSIGNED NOT NULL, member_id BIGINT UNSIGNED NOT NULL, option_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY (poll_id, member_id), FOREIGN KEY (poll_id) REFERENCES clan_polls(id) ON DELETE CASCADE, FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE, FOREIGN KEY (option_id) REFERENCES clan_poll_options(id) ON DELETE CASCADE)');
        $db->exec('CREATE TABLE IF NOT EXISTS invite_parties (invite_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, party_id BIGINT UNSIGNED NOT NULL UNIQUE, FOREIGN KEY (invite_id) REFERENCES invites(id) ON DELETE CASCADE, FOREIGN KEY (party_id) REFERENCES parties(id) ON DELETE CASCADE)');
        $db->exec('CREATE TABLE IF NOT EXISTS clan_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, host_id BIGINT UNSIGNED NOT NULL, title VARCHAR(80) NOT NULL, starts_at DATETIME NOT NULL, capacity SMALLINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (host_id) REFERENCES members(id) ON DELETE CASCADE, INDEX (starts_at))');
        $db->exec('CREATE TABLE IF NOT EXISTS clan_event_members (event_id BIGINT UNSIGNED NOT NULL, member_id BIGINT UNSIGNED NOT NULL, is_ready BOOLEAN NOT NULL DEFAULT FALSE, joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (event_id, member_id), FOREIGN KEY (event_id) REFERENCES clan_events(id) ON DELETE CASCADE, FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE)');
        $columns = $db->query("SHOW COLUMNS FROM clan_events LIKE 'ready_check_started'")->fetchAll(PDO::FETCH_ASSOC);
        if (!$columns) $db->exec('ALTER TABLE clan_events ADD ready_check_started BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('CREATE TABLE IF NOT EXISTS party_pings (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, party_id BIGINT UNSIGNED NOT NULL, member_id BIGINT UNSIGNED NOT NULL, world INT NOT NULL, x INT NOT NULL, y INT NOT NULL, plane INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX (party_id, created_at), FOREIGN KEY (party_id) REFERENCES parties(id) ON DELETE CASCADE, FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE)');
        $db->exec('CREATE TABLE IF NOT EXISTS hidden_parties (member_id BIGINT UNSIGNED NOT NULL, party_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY (member_id, party_id), FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE, FOREIGN KEY (party_id) REFERENCES parties(id) ON DELETE CASCADE)');
        if (!$db->query("SHOW COLUMNS FROM parties LIKE 'join_code'")->fetch()) $db->exec('ALTER TABLE parties ADD join_code CHAR(6) NULL');
        if (!$db->query("SHOW COLUMNS FROM parties LIKE 'ready_check_started'")->fetch()) $db->exec('ALTER TABLE parties ADD ready_check_started BOOLEAN NOT NULL DEFAULT FALSE');
        if (!$db->query("SHOW COLUMNS FROM party_members LIKE 'live_state'")->fetch()) {
            $db->exec('ALTER TABLE party_members ADD COLUMN IF NOT EXISTS live_state TEXT NULL, ADD COLUMN IF NOT EXISTS live_updated DATETIME NULL');
        }
        if (!$db->query("SHOW COLUMNS FROM party_members LIKE 'is_ready'")->fetch()) $db->exec('ALTER TABLE party_members ADD is_ready BOOLEAN NOT NULL DEFAULT FALSE');
        if (!$db->query("SHOW COLUMNS FROM party_members LIKE 'joined_at'")->fetch()) $db->exec('ALTER TABLE party_members ADD joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
        if (!$db->query("SHOW COLUMNS FROM parties LIKE 'rally_world'")->fetch()) {
            $db->exec('ALTER TABLE parties ADD rally_world INT NULL, ADD rally_x INT NULL, ADD rally_y INT NULL, ADD rally_plane INT NULL');
        }
        if (!$db->query("SHOW INDEX FROM party_members WHERE Key_name = 'one_active_party_per_member'")->fetch()) {
            $db->exec('DELETE pm_remove FROM party_members pm_remove JOIN party_members pm_keep ON pm_remove.member_id = pm_keep.member_id AND pm_remove.party_id > pm_keep.party_id');
            $db->exec('ALTER TABLE party_members ADD UNIQUE KEY one_active_party_per_member (member_id)');
        }
        $db->exec("UPDATE parties SET join_code = LPAD(HEX(id), 6, '0') WHERE join_code IS NULL");
$db->exec("INSERT INTO clan_migrations (version) VALUES (10)");
echo "Applied migration 10";
