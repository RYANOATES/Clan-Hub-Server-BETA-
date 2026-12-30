<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(int $code, array $data): void { http_response_code($code); echo json_encode($data); exit; }
function body(): array {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 8192) reply(413, ['error' => 'Request too large']);
    $data = json_decode($raw, true);
    if (!is_array($data)) reply(400, ['error' => 'Invalid JSON']);
    return $data;
}
function bearer(): string {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer ([A-Za-z0-9_-]{40,128})$/', $header, $match)) reply(401, ['error' => 'Authentication required']);
    return $match[1];
}
function member(PDO $db): array {
    $stmt = $db->prepare('SELECT id, name, clan_role AS clanRole FROM members WHERE token_hash = ?');
    $stmt->execute([hash('sha256', bearer())]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) reply(401, ['error' => 'Invalid token']);
    return $row;
}
function canManageClan(string $role): bool { return in_array($role, ['creator', 'developer', 'admin'], true); }

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
if ($path === '/health' && $method === 'GET') reply(200, ['status' => 'ok']);

$configPath = __DIR__ . '/private/config.php';
if (!is_file($configPath)) reply(503, ['error' => 'Service not configured']);
$config = require $configPath;
try {
    $db = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
} catch (Throwable $e) { reply(503, ['error' => 'Service unavailable']); }


try {
    if ($path === '/v1/register' && $method === 'POST') {
        $input = body();
        $name = trim((string)($input['name'] ?? ''));
        $code = (string)($input['inviteCode'] ?? '');
        if (!preg_match('/^[A-Za-z0-9 _-]{1,32}$/', $name)) reply(400, ['error' => 'Invalid player name']);
        if (!hash_equals($config['invite_code_hash'], hash('sha256', $code))) reply(403, ['error' => 'Invalid invite code']);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $stmt = $db->prepare('INSERT IGNORE INTO members (name, token_hash) VALUES (?, ?)');
        $stmt->execute([$name, hash('sha256', $token)]);
        if ($stmt->rowCount() !== 1) reply(409, ['error' => 'That player is already registered; use their existing member token']);
        reply(200, ['token' => $token, 'memberId' => (int)$db->lastInsertId()]);
    }
    $me = member($db);
    if ($path === '/v1/clan-settings' && $method === 'GET') {
        $settings = $db->query('SELECT drop_threshold AS dropThreshold, auto_drops AS autoDrops, auto_clues AS autoClues, auto_deaths AS autoDeaths, auto_levels AS autoLevels, auto_achievements AS autoAchievements, invite_expiry_minutes AS inviteExpiryMinutes, max_event_capacity AS maxEventCapacity, event_horizon_days AS eventHorizonDays, default_profile_public AS defaultProfilePublic, default_location_sharing AS defaultLocationSharing, feed_moderation AS feedModeration FROM clan_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        foreach (['autoDrops', 'autoClues', 'autoDeaths', 'autoLevels', 'autoAchievements', 'defaultProfilePublic', 'defaultLocationSharing', 'feedModeration'] as $key) $settings[$key] = (bool)$settings[$key];
        foreach (['dropThreshold', 'inviteExpiryMinutes', 'maxEventCapacity', 'eventHorizonDays'] as $key) $settings[$key] = (int)$settings[$key];
        $settings['canManage'] = canManageClan($me['clanRole']);
        $settings['members'] = [];
        if ($settings['canManage']) {
            $settings['members'] = $db->query('SELECT id, name, clan_role AS clanRole FROM members ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($settings['members'] as &$person) { $person['id'] = (int)$person['id']; } unset($person);
            $settings['audit'] = $db->query('SELECT actor_name AS actor, action, details, DATE_FORMAT(created_at, "%Y-%m-%d %H:%i UTC") AS createdAt FROM clan_admin_audit ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
        }
        reply(200, $settings);
    }
    if ($path === '/v1/clan-settings' && $method === 'PUT') {
        if (!canManageClan($me['clanRole'])) reply(403, ['error' => 'Clan admin permission required']);
        $input = body();
        $threshold = $input['dropThreshold'] ?? null; $expiry = $input['inviteExpiryMinutes'] ?? null;
        $capacity = $input['maxEventCapacity'] ?? null; $horizon = $input['eventHorizonDays'] ?? null;
        $publicProfile = $input['defaultProfilePublic'] ?? null; $locationSharing = $input['defaultLocationSharing'] ?? null; $feedModeration = $input['feedModeration'] ?? null;
        $keys = ['autoDrops', 'autoClues', 'autoDeaths', 'autoLevels', 'autoAchievements'];
        if (!is_int($threshold) || $threshold < 0 || $threshold > 2000000000 || !is_int($expiry) || $expiry < 30 || $expiry > 480 || !is_int($capacity) || $capacity < 2 || $capacity > 100 || !is_int($horizon) || $horizon < 1 || $horizon > 90 || !is_bool($publicProfile) || !is_bool($locationSharing) || !is_bool($feedModeration)) reply(400, ['error' => 'Invalid clan settings']);
        foreach ($keys as $key) if (!isset($input[$key]) || !is_bool($input[$key])) reply(400, ['error' => 'Invalid clan settings']);
        $stmt = $db->prepare('UPDATE clan_settings SET drop_threshold = ?, auto_drops = ?, auto_clues = ?, auto_deaths = ?, auto_levels = ?, auto_achievements = ?, invite_expiry_minutes = ?, max_event_capacity = ?, event_horizon_days = ?, default_profile_public = ?, default_location_sharing = ?, feed_moderation = ? WHERE id = 1');
        $stmt->execute([$threshold, (int)$input['autoDrops'], (int)$input['autoClues'], (int)$input['autoDeaths'], (int)$input['autoLevels'], (int)$input['autoAchievements'], $expiry, $capacity, $horizon, (int)$publicProfile, (int)$locationSharing, (int)$feedModeration]);
        $db->prepare('INSERT INTO clan_admin_audit (actor_id, actor_name, action, details) VALUES (?, ?, ?, ?)')->execute([$me['id'], $me['name'], 'settings_updated', "Settings saved; drop threshold {$threshold}; event cap {$capacity}; feed moderation " . ($feedModeration ? 'on' : 'off')]);
        reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/clan-settings/members/([1-9][0-9]*)/role$#', $path, $match) && $method === 'PUT') {
        if (!canManageClan($me['clanRole'])) reply(403, ['error' => 'Clan admin permission required']);
        $input = body(); $role = (string)($input['role'] ?? '');
        if (!in_array($role, ['member', 'admin'], true)) reply(400, ['error' => 'Invalid clan role']);
        $targetId = (int)$match[1];
        if ($targetId === (int)$me['id']) reply(403, ['error' => 'You cannot change your own clan role']);
        $stmt = $db->prepare("UPDATE members SET clan_role = ? WHERE id = ? AND clan_role IN ('member','admin')");
        $stmt->execute([$role, $targetId]);
        $db->prepare('INSERT INTO clan_admin_audit (actor_id, actor_name, action, details) VALUES (?, ?, ?, ?)')->execute([$me['id'], $me['name'] ?? 'Unknown', 'role_updated', "Member {$targetId} role set to {$role}"]);
        if ($stmt->rowCount() === 0) { $stmt = $db->prepare('SELECT clan_role FROM members WHERE id = ?'); $stmt->execute([$targetId]); $found = $stmt->fetchColumn(); if ($found === false) reply(404, ['error' => 'Member not found']); if (!in_array($found, ['member','admin'], true)) reply(403, ['error' => 'Developer and creator roles are protected']); }
        reply(200, ['ok' => true]);
    }
    if ($path === '/v1/me' && $method === 'GET') {
        $stmt = $db->prepare('SELECT m.id AS memberId, m.name, m.clan_role AS clanRole, m.party_status AS partyStatus, m.preferred_activity AS preferredActivity, m.profile_description AS profileDescription, p.name AS partyName FROM members m LEFT JOIN party_members pm ON pm.member_id = m.id LEFT JOIN parties p ON p.id = pm.party_id WHERE m.id = ?');
        $stmt->execute([$me['id']]); $profile = $stmt->fetch(PDO::FETCH_ASSOC);
        $profile['memberId'] = (int)$profile['memberId'];
        $stmt = $db->prepare('SELECT kind, message, created_at AS createdAt FROM activity WHERE member_id = ? ORDER BY id DESC LIMIT 8');
        $stmt->execute([$me['id']]); $profile['recentActivity'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        reply(200, $profile);
    }
    if ($path === '/v1/me' && $method === 'PUT') {
        $input = body(); $status = (string)($input['partyStatus'] ?? '');
        $activity = trim((string)($input['preferredActivity'] ?? ''));
        $description = trim((string)($input['profileDescription'] ?? ''));
        if (!in_array($status, ['Available', 'Looking for group', 'Busy', 'Away'], true) || strlen($activity) > 40 || strlen($description) > 240) reply(400, ['error' => 'Invalid profile details']);
        $stmt = $db->prepare('UPDATE members SET party_status = ?, preferred_activity = ?, profile_description = ? WHERE id = ?');
        $stmt->execute([$status, $activity, $description, $me['id']]); reply(200, ['ok' => true]);
    }
    if ($path === '/v1/event-permissions' && $method === 'GET') {
        $stmt = $db->prepare('SELECT can_create_events FROM members WHERE id = ?'); $stmt->execute([$me['id']]);
        $allowed = canManageClan($me['clanRole']) || (bool)$stmt->fetchColumn();
        $members = [];
        if (canManageClan($me['clanRole'])) {
            $members = $db->query('SELECT id, name, clan_role AS clanRole, can_create_events AS canCreateEvents FROM members ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($members as &$person) { $person['id'] = (int)$person['id']; $person['canCreateEvents'] = canManageClan($person['clanRole']) || (bool)$person['canCreateEvents']; } unset($person);
        }
        reply(200, ['canCreateEvents' => $allowed, 'isCreator' => canManageClan($me['clanRole']), 'members' => $members]);
    }
    if (preg_match('#^/v1/event-permissions/([1-9][0-9]*)$#', $path, $match) && $method === 'PUT') {
        if (!canManageClan($me['clanRole'])) reply(403, ['error' => 'Clan management permission required']);
        $input = body();
        if (!isset($input['canCreateEvents']) || !is_bool($input['canCreateEvents'])) reply(400, ['error' => 'Invalid event permission']);
        $stmt = $db->prepare("UPDATE members SET can_create_events = ? WHERE id = ? AND clan_role NOT IN ('creator','developer','admin')");
        $stmt->execute([(int)$input['canCreateEvents'], (int)$match[1]]);
        if ($stmt->rowCount() === 0) { $stmt = $db->prepare('SELECT clan_role FROM members WHERE id = ?'); $stmt->execute([(int)$match[1]]); $role = $stmt->fetchColumn(); if (!$role) reply(404, ['error' => 'Member not found']); if (canManageClan($role)) reply(403, ['error' => 'Clan managers always have event permission']); }
        reply(200, ['ok' => true]);
    }
    if ($path === '/v1/presence' && $method === 'PUT') {
        $input = body();
        $share = ($input['shareLocation'] ?? false) === true;
        $world = $share ? filter_var($input['world'] ?? null, FILTER_VALIDATE_INT) : null;
        $x = $share ? filter_var($input['x'] ?? null, FILTER_VALIDATE_INT) : null;
        $y = $share ? filter_var($input['y'] ?? null, FILTER_VALIDATE_INT) : null;
        $plane = $share ? filter_var($input['plane'] ?? null, FILTER_VALIDATE_INT) : null;
        if ($share && (!$world || !$x || !$y || $plane === false || $plane < 0 || $plane > 3)) reply(400, ['error' => 'Invalid location']);
        $stmt = $db->prepare('UPDATE members SET last_seen = UTC_TIMESTAMP(), share_location = ?, world = ?, x = ?, y = ?, plane = ? WHERE id = ?');
        $stmt->execute([(int)$share, $world, $x, $y, $plane, $me['id']]);
        reply(200, ['ok' => true]);
    }
    if ($path === '/v1/presence' && $method === 'DELETE') {
        $stmt = $db->prepare('UPDATE members SET last_seen = NULL, share_location = FALSE, world = NULL, x = NULL, y = NULL, plane = NULL WHERE id = ?');
        $stmt->execute([$me['id']]);
        reply(200, ['ok' => true]);
    }
    if ($path === '/v1/members' && $method === 'GET') {
        $privacy = $db->query('SELECT default_profile_public, default_location_sharing FROM clan_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $rows = $db->query('SELECT m.id, m.name, m.clan_role AS clanRole, m.party_status AS partyStatus, m.preferred_activity AS preferredActivity, m.profile_description AS profileDescription, p.name AS partyName, (m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND) AS pluginConnected, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND AND (SELECT default_location_sharing FROM clan_settings WHERE id = 1), m.world, NULL) AS world, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND AND (SELECT default_location_sharing FROM clan_settings WHERE id = 1), m.x, NULL) AS x, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND AND (SELECT default_location_sharing FROM clan_settings WHERE id = 1), m.y, NULL) AS y, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND AND (SELECT default_location_sharing FROM clan_settings WHERE id = 1), m.plane, NULL) AS plane FROM members m LEFT JOIN party_members pm ON pm.member_id = m.id LEFT JOIN parties p ON p.id = pm.party_id ORDER BY m.name')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) { $row['id'] = (int)$row['id']; $row['pluginConnected'] = (bool)$row['pluginConnected']; } unset($row);
        if (!(bool)$privacy['default_profile_public']) $rows = array_values(array_filter($rows, static fn(array $row): bool => (int)$row['id'] === (int)$me['id']));
        reply(200, ['members' => $rows]);
    }
    if (preg_match('#^/v1/profiles/([1-9][0-9]*)$#', $path, $match) && $method === 'GET') {
        $stmt = $db->prepare('SELECT m.id, m.name, m.clan_role AS clanRole, m.party_status AS partyStatus, m.preferred_activity AS preferredActivity, m.profile_description AS profileDescription, p.name AS partyName FROM members m LEFT JOIN party_members pm ON pm.member_id = m.id LEFT JOIN parties p ON p.id = pm.party_id WHERE m.id = ?');
        $stmt->execute([(int)$match[1]]); $profile = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$profile) reply(404, ['error' => 'Member not found']);
        $stmt = $db->prepare('SELECT kind, message, created_at AS createdAt FROM activity WHERE member_id = ? ORDER BY id DESC LIMIT 8');
        $stmt->execute([$profile['id']]); $profile['recentActivity'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $profilePublic = (bool)$db->query('SELECT default_profile_public FROM clan_settings WHERE id = 1')->fetchColumn();
        if (!$profilePublic && (int)$match[1] !== (int)$me['id']) reply(403, ['error' => 'Member profiles are private by clan settings']);
        unset($profile['id']); reply(200, $profile);
    }
    if ($path === '/v1/activity' && $method === 'GET') {
        $stmt = $db->query('SELECT a.id, m.name, a.kind, a.message, a.created_at AS createdAt FROM activity a JOIN members m ON m.id = a.member_id WHERE a.created_at > UTC_TIMESTAMP() - INTERVAL 30 DAY ORDER BY a.id DESC LIMIT 50');
        reply(200, ['activity' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }
    if ($path === '/v1/activity' && $method === 'POST') {
        $input = body(); $message = trim((string)($input['message'] ?? ''));
        $kind = (string)($input['kind'] ?? 'update');
        if ($kind === 'moderate_remove') {
            if (!canManageClan($me['clanRole'])) reply(403, ['error' => 'Clan admin permission required']);
            if (!(bool)$db->query('SELECT feed_moderation FROM clan_settings WHERE id = 1')->fetchColumn()) reply(403, ['error' => 'Feed moderation is disabled']);
            $targetId = filter_var($message, FILTER_VALIDATE_INT);
            if (!$targetId || $targetId < 1) reply(400, ['error' => 'Invalid activity id']);
            $stmt = $db->prepare('SELECT m.name, a.kind, a.message FROM activity a JOIN members m ON m.id = a.member_id WHERE a.id = ?'); $stmt->execute([$targetId]); $removed = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$removed) reply(404, ['error' => 'Feed post not found']);
            $db->prepare('DELETE FROM activity WHERE id = ?')->execute([$targetId]);
            $db->prepare('INSERT INTO clan_admin_audit (actor_id, actor_name, action, details) VALUES (?, ?, ?, ?)')->execute([$me['id'], $me['name'], 'feed_post_removed', 'Removed ' . $removed['kind'] . ' post by ' . $removed['name']]);
            reply(200, ['ok' => true]);
        }
        if (($input['automatic'] ?? false) !== true) reply(403, ['error' => 'Manual feed posts are disabled']);
        if ($message === '' || strlen($message) > 200 || !in_array($kind, ['update', 'drop', 'death', 'clue', 'level', 'achievement'], true)) reply(400, ['error' => 'Invalid activity']);
        $itemId = $input['itemId'] ?? null; $quantity = $input['quantity'] ?? null; $value = $input['valueGp'] ?? null;
        $itemName = trim((string)($input['itemName'] ?? '')); $source = trim((string)($input['source'] ?? ''));
        if ($value !== null && ($kind !== 'drop' || !is_int($itemId) || $itemId < 1 || !is_int($quantity) || $quantity < 1 || !is_int($value) || $value < 0 || strlen($itemName) > 80 || $itemName === '' || strlen($source) > 80 || $source === '')) reply(400, ['error' => 'Invalid drop details']);
        $settings = $db->query('SELECT drop_threshold, auto_drops, auto_clues, auto_deaths, auto_levels, auto_achievements FROM clan_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if ($value !== null && $value < (int)$settings['drop_threshold']) reply(400, ['error' => 'Drop is below the clan threshold']);
        if (($input['automatic'] ?? false) === true) {
            $settingForKind = ['drop' => 'auto_drops', 'clue' => 'auto_clues', 'death' => 'auto_deaths', 'level' => 'auto_levels', 'achievement' => 'auto_achievements'];
            if (!isset($settingForKind[$kind]) || !(bool)$settings[$settingForKind[$kind]]) reply(403, ['error' => 'This automatic feed category is disabled by clan settings']);
        }
        $stmt = $db->prepare('INSERT INTO activity (member_id, kind, message, item_id, item_name, source_name, quantity, value_gp) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$me['id'], $kind, $message, $value === null ? null : $itemId, $value === null ? null : $itemName, $value === null ? null : $source, $value === null ? null : $quantity, $value]);
        reply(201, ['id' => (int)$db->lastInsertId()]);
    }
    if ($path === '/v1/drop-of-week' && $method === 'GET') {
        $stmt = $db->query("SELECT m.name, a.item_id AS itemId, a.item_name AS itemName, a.source_name AS source, a.quantity, a.value_gp AS valueGp, a.created_at AS createdAt FROM activity a JOIN members m ON m.id = a.member_id JOIN clan_settings s ON s.id = 1 WHERE a.kind = 'drop' AND a.value_gp >= s.drop_threshold AND a.created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY ORDER BY a.value_gp DESC, a.id DESC LIMIT 50");
        reply(200, ['drops' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }
    if ($path === '/v1/polls' && $method === 'GET') {
        $polls = $db->prepare('SELECT p.id, p.question, p.is_closed AS closed, m.name AS creator, (SELECT option_id FROM clan_poll_votes WHERE poll_id = p.id AND member_id = ?) AS myVote FROM clan_polls p JOIN members m ON m.id = p.creator_id ORDER BY p.id DESC LIMIT 20');
        $polls->execute([$me['id']]); $items = $polls->fetchAll(PDO::FETCH_ASSOC); $opts = $db->prepare('SELECT o.id, o.option_text AS text, COUNT(v.member_id) AS votes FROM clan_poll_options o LEFT JOIN clan_poll_votes v ON v.option_id = o.id WHERE o.poll_id = ? GROUP BY o.id, o.option_text ORDER BY o.id');
        foreach ($items as &$poll) { $poll['id']=(int)$poll['id']; $poll['closed']=(bool)$poll['closed']; $poll['myVote']=$poll['myVote']===null?null:(int)$poll['myVote']; $opts->execute([$poll['id']]); $poll['options']=$opts->fetchAll(PDO::FETCH_ASSOC); foreach($poll['options'] as &$option){$option['id']=(int)$option['id'];$option['votes']=(int)$option['votes'];} unset($option); } unset($poll);
        reply(200, ['polls'=>$items, 'canManage'=>canManageClan($me['clanRole'])]);
    }
    if ($path === '/v1/polls' && $method === 'POST') {
        if (!canManageClan($me['clanRole'])) reply(403, ['error'=>'Clan admin permission required']);
        $input=body(); $question=trim((string)($input['question']??'')); $options=$input['options']??null;
        if($question===''||strlen($question)>160||!is_array($options)||count($options)<2||count($options)>6) reply(400,['error'=>'Poll needs a question and 2 to 6 options']);
        $options=array_map(static fn($v)=>trim((string)$v),$options); foreach($options as $option) if($option===''||strlen($option)>80) reply(400,['error'=>'Each option must be 1 to 80 characters']);
        $db->beginTransaction(); $db->prepare('INSERT INTO clan_polls (creator_id,question) VALUES (?,?)')->execute([$me['id'],$question]); $id=(int)$db->lastInsertId(); $insert=$db->prepare('INSERT INTO clan_poll_options (poll_id,option_text) VALUES (?,?)'); foreach($options as $option)$insert->execute([$id,$option]);
        $db->prepare('INSERT INTO clan_admin_audit (actor_id,actor_name,action,details) VALUES (?,?,?,?)')->execute([$me['id'],$me['name'],'poll_created',$question]); $db->commit(); reply(201,['id'=>$id]);
    }
    if (preg_match('#^/v1/polls/([1-9][0-9]*)/vote$#',$path,$match) && $method==='PUT') {
        $input=body(); $optionId=filter_var($input['optionId']??null,FILTER_VALIDATE_INT); if(!$optionId||$optionId<1) reply(400,['error'=>'Select a poll option']);
        $stmt=$db->prepare('SELECT is_closed FROM clan_polls WHERE id=?');$stmt->execute([(int)$match[1]]);$closed=$stmt->fetchColumn();if($closed===false)reply(404,['error'=>'Poll not found']);if((bool)$closed)reply(409,['error'=>'Poll is closed']);
        $stmt=$db->prepare('SELECT 1 FROM clan_poll_options WHERE id=? AND poll_id=?');$stmt->execute([$optionId,(int)$match[1]]);if(!$stmt->fetch())reply(400,['error'=>'Option does not belong to this poll']);
        $db->prepare('INSERT INTO clan_poll_votes (poll_id,member_id,option_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE option_id=VALUES(option_id)')->execute([(int)$match[1],$me['id'],$optionId]);reply(200,['ok'=>true]);
    }
    if (preg_match('#^/v1/polls/([1-9][0-9]*)/close$#',$path,$match) && $method==='POST') {
        if(!canManageClan($me['clanRole']))reply(403,['error'=>'Clan admin permission required']);$stmt=$db->prepare('UPDATE clan_polls SET is_closed=TRUE WHERE id=?');$stmt->execute([(int)$match[1]]);if(!$stmt->rowCount())reply(404,['error'=>'Poll not found']);$db->prepare('INSERT INTO clan_admin_audit (actor_id,actor_name,action,details) VALUES (?,?,?,?)')->execute([$me['id'],$me['name'],'poll_closed','Closed poll #'.$match[1]]);reply(200,['ok'=>true]);
    }
    if ($path === '/v1/invites' && $method === 'GET') {
        $stmt = $db->prepare('SELECT i.id, m.name AS host, i.boss, i.note, i.expires_at AS expiresAt, ip.party_id AS partyId, r.response FROM invites i JOIN members m ON m.id = i.member_id LEFT JOIN invite_parties ip ON ip.invite_id = i.id LEFT JOIN invite_responses r ON r.invite_id = i.id AND r.member_id = ? WHERE i.expires_at > UTC_TIMESTAMP() ORDER BY i.id DESC LIMIT 30');
        $stmt->execute([$me['id']]);
        $invites = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $responses = $db->prepare('SELECT m.name, r.response FROM invite_responses r JOIN members m ON m.id = r.member_id WHERE r.invite_id = ? ORDER BY m.name');
        foreach ($invites as &$invite) {
            $invite['accepted'] = []; $invite['declined'] = [];
            $responses->execute([$invite['id']]);
            foreach ($responses->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $invite[$row['response']][] = $row['name'];
            }
        }
        unset($invite);
        reply(200, ['invites' => $invites]);
    }
    if ($path === '/v1/invites' && $method === 'POST') {
        $input = body(); $boss = trim((string)($input['boss'] ?? '')); $note = trim((string)($input['note'] ?? ''));
        if ($boss === '' || strlen($boss) > 80 || strlen($note) > 160) reply(400, ['error' => 'Invalid invite']);
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM members WHERE id = ? FOR UPDATE'); $stmt->execute([$me['id']]);
        $stmt = $db->prepare('SELECT 1 FROM party_members WHERE member_id = ? LIMIT 1'); $stmt->execute([$me['id']]);
        if ($stmt->fetch()) { $db->rollBack(); reply(409, ['error' => 'Leave your current party before creating a boss invite']); }
        $code = strtoupper(bin2hex(random_bytes(3)));
        $stmt = $db->prepare('INSERT INTO parties (name, owner_id, join_code) VALUES (?, ?, ?)'); $stmt->execute([$boss, $me['id'], $code]);
        $partyId = (int)$db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO party_members (party_id, member_id) VALUES (?, ?)'); $stmt->execute([$partyId, $me['id']]);
        $expiry = (int)$db->query('SELECT invite_expiry_minutes FROM clan_settings WHERE id = 1')->fetchColumn();
        $stmt = $db->prepare("INSERT INTO invites (member_id, boss, note, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL $expiry MINUTE)");
        $stmt->execute([$me['id'], $boss, $note]); $inviteId = (int)$db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO invite_parties (invite_id, party_id) VALUES (?, ?)'); $stmt->execute([$inviteId, $partyId]);
        $stmt = $db->prepare('INSERT INTO invite_responses (invite_id, member_id, response) VALUES (?, ?, ?)'); $stmt->execute([$inviteId, $me['id'], 'accepted']);
        $db->commit(); reply(201, ['id' => $inviteId, 'partyId' => $partyId]);
    }
    if (preg_match('#^/v1/invites/([1-9][0-9]*)/response$#', $path, $match) && $method === 'PUT') {
        $input = body(); $response = (string)($input['response'] ?? '');
        if (!in_array($response, ['accepted', 'declined'], true)) reply(400, ['error' => 'Invalid response']);
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM members WHERE id = ? FOR UPDATE'); $stmt->execute([$me['id']]);
        $stmt = $db->prepare('SELECT i.id, ip.party_id AS party_id FROM invites i LEFT JOIN invite_parties ip ON ip.invite_id = i.id WHERE i.id = ? AND i.expires_at > UTC_TIMESTAMP() FOR UPDATE'); $stmt->execute([(int)$match[1]]);
        $invite = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invite) { $db->rollBack(); reply(404, ['error' => 'Invite expired']); }
        if ($response === 'accepted' && $invite['party_id'] !== null) {
            $stmt = $db->prepare('SELECT party_id FROM party_members WHERE member_id = ? LIMIT 1'); $stmt->execute([$me['id']]); $current = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($current && (int)$current['party_id'] !== (int)$invite['party_id']) { $db->rollBack(); reply(409, ['error' => 'Leave your current party before accepting this invite']); }
            $stmt = $db->prepare('INSERT IGNORE INTO party_members (party_id, member_id) VALUES (?, ?)'); $stmt->execute([(int)$invite['party_id'], $me['id']]);
        }
        $stmt = $db->prepare('INSERT INTO invite_responses (invite_id, member_id, response) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE response = VALUES(response)');
        $stmt->execute([(int)$match[1], $me['id'], $response]);
        $db->commit(); reply(200, ['ok' => true, 'partyId' => $invite['party_id'] === null ? null : (int)$invite['party_id']]);
    }
    if ($path === '/v1/events' && $method === 'GET') {
        $stmt = $db->prepare("SELECT e.id, e.title, DATE_FORMAT(e.starts_at, '%Y-%m-%dT%H:%i:%sZ') AS startsAt, e.capacity, e.ready_check_started AS readyCheckStarted, e.boss_target AS bossTarget, DATE_FORMAT(e.competition_ends_at, '%Y-%m-%dT%H:%i:%sZ') AS competitionEndsAt, e.access_mode AS accessMode, (e.access_mode = 'clan') AS clanWide, EXISTS (SELECT 1 FROM clan_event_invites ei WHERE ei.event_id = e.id AND ei.member_id = ?) AS invited, e.host_id = ? AS isHost, m.name AS host, COUNT(em.member_id) AS attendeeCount, MAX(CASE WHEN em.member_id = ? THEN 1 ELSE 0 END) AS joined, MAX(CASE WHEN em.member_id = ? THEN em.is_ready ELSE 0 END) AS ready, (MAX(CASE WHEN em.member_id = ? THEN 1 ELSE 0 END) = 1 OR (e.access_mode = 'clan' AND e.boss_target IS NOT NULL AND e.starts_at <= UTC_TIMESTAMP() AND e.competition_ends_at >= UTC_TIMESTAMP())) AS participating FROM clan_events e JOIN members m ON m.id = e.host_id LEFT JOIN clan_event_members em ON em.event_id = e.id WHERE (e.starts_at >= UTC_TIMESTAMP() - INTERVAL 2 HOUR OR (e.boss_target IS NOT NULL AND e.competition_ends_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY)) AND (e.access_mode = 'clan' OR e.host_id = ? OR EXISTS (SELECT 1 FROM clan_event_members cm WHERE cm.event_id = e.id AND cm.member_id = ?) OR EXISTS (SELECT 1 FROM clan_event_invites ci WHERE ci.event_id = e.id AND ci.member_id = ?)) GROUP BY e.id, e.title, e.starts_at, e.capacity, e.ready_check_started, e.boss_target, e.competition_ends_at, e.access_mode, e.host_id, m.name ORDER BY e.starts_at DESC LIMIT 50");
        $stmt->execute([$me['id'], $me['id'], $me['id'], $me['id'], $me['id'], $me['id'], $me['id'], $me['id']]);
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $attendees = $db->prepare('SELECT m.name, em.is_ready AS ready, em.kill_count AS killCount FROM clan_event_members em JOIN members m ON m.id = em.member_id WHERE em.event_id = ? ORDER BY em.kill_count DESC, em.joined_at, m.name');
        $allClanAttendees = $db->prepare('SELECT m.name, COALESCE(em.is_ready, 0) AS ready, COALESCE(em.kill_count, 0) AS killCount FROM members m LEFT JOIN clan_event_members em ON em.member_id = m.id AND em.event_id = ? ORDER BY COALESCE(em.kill_count, 0) DESC, m.name');
        foreach ($events as &$event) { $event['attendees'] = []; if ((bool)$event['clanWide'] && $event['bossTarget'] !== null) { $allClanAttendees->execute([$event['id']]); $rows = $allClanAttendees->fetchAll(PDO::FETCH_ASSOC); } else { $attendees->execute([$event['id']]); $rows = $attendees->fetchAll(PDO::FETCH_ASSOC); } foreach ($rows as $attendee) { $attendee['ready'] = (bool)$attendee['ready']; $attendee['killCount'] = (int)$attendee['killCount']; $event['attendees'][] = $attendee; } $event['joined'] = (bool)$event['joined']; $event['participating'] = (bool)$event['participating']; $event['ready'] = (bool)$event['ready']; $event['readyCheckStarted'] = (bool)$event['readyCheckStarted']; $event['isHost'] = (bool)$event['isHost']; $event['clanWide'] = (bool)$event['clanWide']; $event['invited'] = (bool)$event['invited']; $event['bossEvent'] = $event['bossTarget'] !== null; $event['completed'] = $event['competitionEndsAt'] !== null && strtotime($event['competitionEndsAt']) < time(); $event['id'] = (int)$event['id']; $event['capacity'] = (int)$event['capacity']; $event['attendeeCount'] = (int)$event['attendeeCount']; }
        unset($event);
        reply(200, ['events' => $events]);
    }
    if ($path === '/v1/events' && $method === 'POST') {
        $stmt = $db->prepare('SELECT can_create_events FROM members WHERE id = ?'); $stmt->execute([$me['id']]);
        if (!canManageClan($me['clanRole']) && !(bool)$stmt->fetchColumn()) reply(403, ['error' => 'You need clan event permission to create events']);
        $input = body(); $title = trim((string)($input['title'] ?? '')); $bossTarget = trim((string)($input['bossTarget'] ?? '')); $accessMode = ($input['accessMode'] ?? 'clan') === 'invite' ? 'invite' : 'clan'; $competitionDays = filter_var($input['competitionDays'] ?? 7, FILTER_VALIDATE_INT); $capacity = filter_var($input['capacity'] ?? null, FILTER_VALIDATE_INT);
        try { $startsAt = new DateTimeImmutable((string)($input['startsAt'] ?? ''), new DateTimeZone('UTC')); }
        catch (Throwable $e) { reply(400, ['error' => 'Invalid event start time']); }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $limits = $db->query('SELECT max_event_capacity, event_horizon_days FROM clan_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if ($title === '' || strlen($title) > 80 || strlen($bossTarget) > 80 || $competitionDays === false || $competitionDays < 1 || $competitionDays > 31 || $capacity === false || $capacity < 2 || $capacity > (int)$limits['max_event_capacity'] || $startsAt <= $now || $startsAt > $now->modify('+' . (int)$limits['event_horizon_days'] . ' days')) reply(400, ['error' => 'Event exceeds clan scheduling limits']);
        $db->beginTransaction();
        $stmt = $db->prepare("INSERT INTO clan_events (host_id, title, starts_at, capacity, boss_target, competition_ends_at, access_mode) VALUES (?, ?, ?, ?, NULLIF(?, ''), CASE WHEN ? = '' THEN NULL ELSE DATE_ADD(?, INTERVAL ? DAY) END, ?)");
        $startUtc = $startsAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $stmt->execute([$me['id'], $title, $startUtc, $capacity, $bossTarget, $bossTarget, $startUtc, $competitionDays, $accessMode]);
        $eventId = (int)$db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO clan_event_members (event_id, member_id) VALUES (?, ?)'); $stmt->execute([$eventId, $me['id']]);
        if ($accessMode === 'invite') { $stmt = $db->prepare('INSERT INTO clan_event_invites (event_id, member_id) SELECT ?, id FROM members WHERE id <> ?'); $stmt->execute([$eventId, $me['id']]); }
        $db->commit(); reply(201, ['id' => $eventId]);
    }
    if (preg_match('#^/v1/events/([1-9][0-9]*)$#', $path, $match) && $method === 'DELETE') {
        $eventId = (int)$match[1];
        $stmt = $db->prepare('SELECT title, host_id FROM clan_events WHERE id = ?'); $stmt->execute([$eventId]); $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) reply(404, ['error' => 'Event not found']);
        if (!canManageClan($me['clanRole']) && (int)$event['host_id'] !== (int)$me['id']) reply(403, ['error' => 'Only the host or a clan admin can cancel this event']);
        $db->beginTransaction();
        $db->prepare('DELETE FROM clan_events WHERE id = ?')->execute([$eventId]);
        $db->prepare('INSERT INTO clan_admin_audit (actor_id, actor_name, action, details) VALUES (?, ?, ?, ?)')->execute([$me['id'], $me['name'], 'event_cancelled', 'Cancelled event: ' . $event['title']]);
        $db->commit(); reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/events/([1-9][0-9]*)/members$#', $path, $match) && $method === 'POST') {
        $eventId = (int)$match[1]; $db->beginTransaction();
        $stmt = $db->prepare('SELECT id, capacity, access_mode FROM clan_events WHERE id = ? AND starts_at >= UTC_TIMESTAMP() - INTERVAL 2 HOUR FOR UPDATE'); $stmt->execute([$eventId]); $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) reply(404, ['error' => 'Event not found']);
        if ($event['access_mode'] === 'invite') { $stmt = $db->prepare('SELECT 1 FROM clan_event_invites WHERE event_id = ? AND member_id = ?'); $stmt->execute([$eventId, $me['id']]); if (!$stmt->fetch()) { $db->rollBack(); reply(403, ['error' => 'This event is invite-only']); } }
        $stmt = $db->prepare('SELECT COUNT(*) FROM clan_event_members WHERE event_id = ?'); $stmt->execute([$eventId]);
        $stmt = $db->prepare('INSERT IGNORE INTO clan_event_members (event_id, member_id) SELECT ?, ? WHERE (SELECT COUNT(*) FROM clan_event_members WHERE event_id = ?) < ?'); $stmt->execute([$eventId, $me['id'], $eventId, $event['capacity']]);
        if ($stmt->rowCount() === 0) { $stmt = $db->prepare('SELECT 1 FROM clan_event_members WHERE event_id = ? AND member_id = ?'); $stmt->execute([$eventId, $me['id']]); if (!$stmt->fetch()) { $db->rollBack(); reply(409, ['error' => 'Event is full']); } }
        $db->commit(); reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/events/([1-9][0-9]*)/members$#', $path, $match) && $method === 'DELETE') {
        $stmt = $db->prepare('DELETE FROM clan_event_members WHERE event_id = ? AND member_id = ?'); $stmt->execute([(int)$match[1], $me['id']]); reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/events/([1-9][0-9]*)/kills$#', $path, $match) && $method === 'POST') {
        $input = body(); $boss = trim((string)($input['boss'] ?? ''));
        $stmt = $db->prepare('SELECT id, access_mode FROM clan_events WHERE id = ? AND boss_target IS NOT NULL AND LOWER(boss_target) = LOWER(?) AND starts_at <= UTC_TIMESTAMP() AND competition_ends_at >= UTC_TIMESTAMP()');
        $stmt->execute([(int)$match[1], $boss]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) reply(404, ['error' => 'No active competition matches this boss']);
        if ($event['access_mode'] === 'clan') {
            $stmt = $db->prepare('INSERT INTO clan_event_members (event_id, member_id, kill_count) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE kill_count = kill_count + 1');
            $stmt->execute([(int)$match[1], $me['id']]);
        } else {
            $stmt = $db->prepare('UPDATE clan_event_members SET kill_count = kill_count + 1 WHERE event_id = ? AND member_id = ?');
            $stmt->execute([(int)$match[1], $me['id']]);
            if ($stmt->rowCount() === 0) reply(403, ['error' => 'Accept the invite to count your kills']);
        }
        reply(200, ['ok' => true]);
    }    if (preg_match('#^/v1/events/([1-9][0-9]*)/ready$#', $path, $match) && $method === 'PUT') {
        $input = body(); $ready = ($input['ready'] ?? false) === true;
        $stmt = $db->prepare('UPDATE clan_event_members SET is_ready = ? WHERE event_id = ? AND member_id = ?'); $stmt->execute([(int)$ready, (int)$match[1], $me['id']]);
        if ($stmt->rowCount() === 0) { $stmt = $db->prepare('SELECT 1 FROM clan_event_members WHERE event_id = ? AND member_id = ?'); $stmt->execute([(int)$match[1], $me['id']]); if (!$stmt->fetch()) reply(409, ['error' => 'Join the event before marking ready']); }
        reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/events/([1-9][0-9]*)/ready-check$#', $path, $match) && $method === 'POST') {
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM clan_events WHERE id = ? AND host_id = ? FOR UPDATE');
        $stmt->execute([(int)$match[1], $me['id']]);
        if (!$stmt->fetch()) { $db->rollBack(); reply(403, ['error' => 'Only the event host can start a ready check']); }
        $stmt = $db->prepare('UPDATE clan_events SET ready_check_started = TRUE WHERE id = ?'); $stmt->execute([(int)$match[1]]);
        $stmt = $db->prepare('UPDATE clan_event_members SET is_ready = FALSE WHERE event_id = ?'); $stmt->execute([(int)$match[1]]);
        $db->commit(); reply(200, ['ok' => true]);
    }
    $statePoll = $path === '/v1/parties/state' && $method === 'PUT';
    if ($statePoll) {
        $input = body();
        $live = [];
        if (isset($input['stats'])) {
            $stats = $input['stats'];
            if (!is_array($stats) || array_keys($stats) !== [0,1,2,3,4]) reply(400, ['error' => 'Invalid combat stats']);
            foreach ($stats as $index => $value) {
                if (!is_int($value) || $value < 0 || $value > ($index === 4 ? 100 : 255)) reply(400, ['error' => 'Invalid combat level']);
            }
            $live['stats'] = $stats;
        }
        if (isset($input['equipment'])) {
            $gear = $input['equipment'];
            $slots = ['HEAD','CAPE','AMULET','WEAPON','BODY','SHIELD','LEGS','GLOVES','BOOTS','RING','AMMO'];
            if (!is_array($gear) || array_diff(array_keys($gear), $slots)) reply(400, ['error' => 'Invalid equipment slots']);
            foreach ($gear as $name) {
                if (!is_string($name) || strlen($name) > 150 || preg_match('/[<>[:cntrl:]]/', $name)) reply(400, ['error' => 'Invalid equipment name']);
            }
            $live['equipment'] = (object)$gear;
            if (isset($input['equipmentIds'])) {
                $ids = $input['equipmentIds'];
                if (!is_array($ids) || array_diff_key($ids, $gear) || array_diff_key($gear, $ids)) reply(400, ['error' => 'Mismatched equipment slots']);
                foreach ($ids as $id) {
                    if (!is_int($id) || $id < 1 || $id > 65535) reply(400, ['error' => 'Invalid equipment item']);
                }
                $live['equipmentIds'] = (object)$ids;
            }
        }
        $stmt = $db->prepare('UPDATE party_members SET live_state = ?, live_updated = UTC_TIMESTAMP() WHERE member_id = ? AND party_id = ?');
        $stmt->execute([$live ? json_encode($live) : null, $me['id'], (int)($input['partyId'] ?? 0)]);
    }
    if ($statePoll || ($path === '/v1/parties' && $method === 'GET')) {
        $active = null;
        $stmt = $db->prepare("SELECT p.id, p.name, p.owner_id AS ownerId, pm.member_id AS myMemberId, p.join_code AS joinCode, p.rally_world AS rallyWorld, p.rally_x AS rallyX, p.rally_y AS rallyY, p.rally_plane AS rallyPlane, p.ready_check_started AS readyCheckStarted, p.owner_id = ? AS isOwner, CASE WHEN p.owner_id = ? THEN 'creator' ELSE pm.party_role END AS myRole, pm.is_ready AS myReady FROM party_members pm JOIN parties p ON p.id = pm.party_id WHERE pm.member_id = ? ORDER BY pm.party_id LIMIT 1");
        $stmt->execute([$me['id'], $me['id'], $me['id']]); $active = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($active) {
            $stmt = $db->prepare('SELECT pp.id, m.name AS sender, pp.world, pp.x, pp.y, pp.plane, TIMESTAMPDIFF(SECOND, pp.created_at, UTC_TIMESTAMP()) AS age FROM party_pings pp JOIN members m ON m.id = pp.member_id WHERE pp.party_id = ? AND pp.created_at >= UTC_TIMESTAMP() - INTERVAL 30 SECOND ORDER BY pp.id');
            $stmt->execute([$active['id']]); $active['pings'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = $db->prepare("SELECT m.id, m.name, CASE WHEN p.owner_id = m.id THEN 'creator' ELSE pm.party_role END AS role, pm.is_ready AS ready, IF(m.last_seen IS NOT NULL AND pm.live_updated > UTC_TIMESTAMP() - INTERVAL 15 SECOND, pm.live_state, NULL) AS live, TIMESTAMPDIFF(SECOND, pm.live_updated, UTC_TIMESTAMP()) AS liveAge, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND, m.world, NULL) AS world, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND, m.x, NULL) AS x, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND, m.y, NULL) AS y, IF(m.share_location AND m.last_seen > UTC_TIMESTAMP() - INTERVAL 90 SECOND, m.plane, NULL) AS plane FROM party_members pm JOIN parties p ON p.id = pm.party_id JOIN members m ON m.id = pm.member_id WHERE pm.party_id = ? AND EXISTS (SELECT 1 FROM party_members viewer WHERE viewer.member_id = ? AND viewer.party_id = pm.party_id) ORDER BY pm.party_id, m.name");
            $stmt->execute([$active['id'], $me['id']]); $active['members'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($active['members'] as &$person) { $person['live'] = $person['live'] ? json_decode($person['live']) : null;
                if ($person['live']) $person['live']->age = (int)$person['liveAge'];
                unset($person['liveAge']);
                $person['id'] = (int)$person['id']; $person['ready'] = (bool)$person['ready']; } unset($person);
            $active['id'] = (int)$active['id']; $active['ownerId'] = (int)$active['ownerId']; $active['myMemberId'] = (int)$active['myMemberId']; $active['isOwner'] = (bool)$active['isOwner']; $active['myReady'] = (bool)$active['myReady']; $active['readyCheckStarted'] = (bool)$active['readyCheckStarted'];
        }
        if ($active && ($statePoll || ($_GET['activeOnly'] ?? '') === '1')) reply(200, ['parties' => [], 'activeParty' => $active]);
        $stmt = $db->prepare('SELECT p.id, p.name, m.name AS owner, COUNT(pm.member_id) AS memberCount FROM parties p JOIN members m ON m.id = p.owner_id LEFT JOIN party_members pm ON pm.party_id = p.id WHERE NOT EXISTS (SELECT 1 FROM hidden_parties hp WHERE hp.member_id = ? AND hp.party_id = p.id) GROUP BY p.id, p.name, m.name ORDER BY p.created_at DESC LIMIT 100');
        $stmt->execute([$me['id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        reply(200, ['parties' => $rows, 'activeParty' => $active]);
    }
    if ($path === '/v1/parties' && $method === 'POST') {
        $input = body(); $name = trim((string)($input['name'] ?? ''));
        if ($name === '' || strlen($name) > 60) reply(400, ['error' => 'Invalid party name']);
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM members WHERE id = ? FOR UPDATE'); $stmt->execute([$me['id']]);
        $stmt = $db->prepare('SELECT 1 FROM party_members WHERE member_id = ? LIMIT 1'); $stmt->execute([$me['id']]);
        if ($stmt->fetch()) { $db->rollBack(); reply(409, ['error' => 'Leave your current party first']); }
        $code = strtoupper(bin2hex(random_bytes(3)));
        $stmt = $db->prepare('INSERT INTO parties (name, owner_id, join_code) VALUES (?, ?, ?)'); $stmt->execute([$name, $me['id'], $code]);
        $id = (int)$db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO party_members (party_id, member_id) VALUES (?, ?)'); $stmt->execute([$id, $me['id']]);
        $db->commit(); reply(201, ['id' => $id]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/members$#', $path, $match) && $method === 'POST') {
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM members WHERE id = ? FOR UPDATE'); $stmt->execute([$me['id']]);
        $stmt = $db->prepare('SELECT party_id FROM party_members WHERE member_id = ? LIMIT 1'); $stmt->execute([$me['id']]); $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($current && (int)$current['party_id'] !== (int)$match[1]) { $db->rollBack(); reply(409, ['error' => 'Leave your current party first']); }
        $stmt = $db->prepare('DELETE FROM hidden_parties WHERE member_id = ? AND party_id = ?'); $stmt->execute([$me['id'], (int)$match[1]]);
        $stmt = $db->prepare('INSERT IGNORE INTO party_members (party_id, member_id) VALUES (?, ?)');
        $stmt->execute([(int)$match[1], $me['id']]);
        $stmt = $db->prepare('UPDATE parties p SET p.owner_id = ? WHERE p.id = ? AND NOT EXISTS (SELECT 1 FROM party_members pm WHERE pm.party_id = p.id AND pm.member_id = p.owner_id)');
        $stmt->execute([$me['id'], (int)$match[1]]);
        $db->commit(); reply(200, ['ok' => true]);
    }
    if ($path === '/v1/parties/join' && $method === 'POST') {
        $input = body(); $code = strtoupper(trim((string)($input['code'] ?? '')));
        if (!preg_match('/^[A-F0-9]{6}$/', $code)) reply(400, ['error' => 'Enter a six-character party code']);
        $stmt = $db->prepare('SELECT id FROM parties WHERE join_code = ? LIMIT 1'); $stmt->execute([$code]); $party = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$party) reply(404, ['error' => 'Party code not found']);
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM members WHERE id = ? FOR UPDATE'); $stmt->execute([$me['id']]);
        $stmt = $db->prepare('SELECT party_id FROM party_members WHERE member_id = ? LIMIT 1'); $stmt->execute([$me['id']]); $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($current && (int)$current['party_id'] !== (int)$party['id']) { $db->rollBack(); reply(409, ['error' => 'Leave your current party first']); }
        $stmt = $db->prepare('INSERT IGNORE INTO party_members (party_id, member_id) VALUES (?, ?)'); $stmt->execute([(int)$party['id'], $me['id']]);
        $stmt = $db->prepare('UPDATE parties p SET p.owner_id = ? WHERE p.id = ? AND NOT EXISTS (SELECT 1 FROM party_members pm WHERE pm.party_id = p.id AND pm.member_id = p.owner_id)');
        $stmt->execute([$me['id'], (int)$party['id']]);
        $db->commit(); reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/pings$#', $path, $match) && $method === 'POST') {
        $partyId = (int)$match[1];
        $stmt = $db->prepare('SELECT 1 FROM party_members WHERE party_id = ? AND member_id = ?');
        $stmt->execute([$partyId, $me['id']]);
        if (!$stmt->fetch()) reply(403, ['error' => 'You must be in the party to send a ping']);
        $input = body();
        foreach (['world', 'x', 'y', 'plane'] as $key) if (!isset($input[$key]) || !is_int($input[$key])) reply(400, ['error' => 'Invalid ping']);
        if ($input['world'] < 1 || $input['world'] > 3000 || $input['x'] < 0 || $input['x'] > 16383 || $input['y'] < 0 || $input['y'] > 16383 || $input['plane'] < 0 || $input['plane'] > 3) reply(400, ['error' => 'Invalid ping']);
        $stmt = $db->prepare('INSERT INTO party_pings (party_id, member_id, world, x, y, plane) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$partyId, $me['id'], $input['world'], $input['x'], $input['y'], $input['plane']]);
        reply(201, ['id' => (int)$db->lastInsertId()]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/rally$#', $path, $match) && in_array($method, ['PUT', 'DELETE'], true)) {
        $partyId = (int)$match[1];
        $stmt = $db->prepare("SELECT p.id FROM parties p JOIN party_members pm ON pm.party_id = p.id WHERE p.id = ? AND pm.member_id = ? AND (p.owner_id = ? OR pm.party_role = 'admin')");
        $stmt->execute([$partyId, $me['id'], $me['id']]);
        if (!$stmt->fetch()) reply(403, ['error' => 'Only the party creator or a party admin can set the rally point']);
        if ($method === 'DELETE') {
            $stmt = $db->prepare('UPDATE parties SET rally_world = NULL, rally_x = NULL, rally_y = NULL, rally_plane = NULL WHERE id = ?');
            $stmt->execute([$partyId]); reply(200, ['ok' => true]);
        }
        $input = body();
        foreach (['world', 'x', 'y', 'plane'] as $key) if (!isset($input[$key]) || !is_int($input[$key])) reply(400, ['error' => 'Invalid rally point']);
        if ($input['world'] < 1 || $input['world'] > 3000 || $input['x'] < 0 || $input['x'] > 16383 || $input['y'] < 0 || $input['y'] > 16383 || $input['plane'] < 0 || $input['plane'] > 3) reply(400, ['error' => 'Invalid rally point']);
        $stmt = $db->prepare('UPDATE parties SET rally_world = ?, rally_x = ?, rally_y = ?, rally_plane = ? WHERE id = ?');
        $stmt->execute([$input['world'], $input['x'], $input['y'], $input['plane'], $partyId]);
        reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/ready-check$#', $path, $match) && $method === 'POST') {
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT p.id FROM parties p JOIN party_members pm ON pm.party_id = p.id WHERE p.id = ? AND pm.member_id = ? AND (p.owner_id = ? OR pm.party_role = \'admin\') FOR UPDATE'); $stmt->execute([(int)$match[1], $me['id'], $me['id']]);
        if (!$stmt->fetch()) { $db->rollBack(); reply(403, ['error' => 'Only the party creator or a party admin can start a ready check']); }
        $stmt = $db->prepare('UPDATE parties SET ready_check_started = TRUE WHERE id = ?'); $stmt->execute([(int)$match[1]]);
        $stmt = $db->prepare('UPDATE party_members SET is_ready = FALSE WHERE party_id = ?'); $stmt->execute([(int)$match[1]]);
        $db->commit();
        reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/members/([1-9][0-9]*)/role$#', $path, $match) && $method === 'PUT') {
        $input = body(); $role = (string)($input['role'] ?? '');
        if (!in_array($role, ['member', 'admin'], true)) reply(400, ['error' => 'Role must be member or admin']);
        $stmt = $db->prepare('SELECT owner_id FROM parties WHERE id = ?'); $stmt->execute([(int)$match[1]]); $party = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$party || (int)$party['owner_id'] !== (int)$me['id']) reply(403, ['error' => 'Only the party creator can change party roles']);
        if ((int)$match[2] === (int)$me['id']) reply(400, ['error' => 'The party creator role cannot be changed']);
        $stmt = $db->prepare('UPDATE party_members SET party_role = ? WHERE party_id = ? AND member_id = ?'); $stmt->execute([$role, (int)$match[1], (int)$match[2]]);
        if ($stmt->rowCount() === 0) { $stmt = $db->prepare('SELECT 1 FROM party_members WHERE party_id = ? AND member_id = ?'); $stmt->execute([(int)$match[1], (int)$match[2]]); if (!$stmt->fetch()) reply(404, ['error' => 'Party member not found']); }
        reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/members/([1-9][0-9]*)$#', $path, $match) && $method === 'DELETE') {
        $partyId = (int)$match[1]; $targetId = (int)$match[2];
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT owner_id FROM parties WHERE id = ? FOR UPDATE'); $stmt->execute([$partyId]); $party = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$party) { $db->rollBack(); reply(404, ['error' => 'Party not found']); }
        $stmt = $db->prepare('SELECT party_role FROM party_members WHERE party_id = ? AND member_id = ?');
        $stmt->execute([$partyId, $me['id']]); $actor = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->execute([$partyId, $targetId]); $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) { $db->rollBack(); reply(404, ['error' => 'Party member not found']); }
        $isOwner = (int)$party['owner_id'] === (int)$me['id'];
        if ($targetId === (int)$party['owner_id'] || (!$isOwner && (!$actor || $actor['party_role'] !== 'admin' || $target['party_role'] === 'admin'))) {
            $db->rollBack(); reply(403, ['error' => 'You cannot remove this party member']);
        }
        $stmt = $db->prepare('DELETE FROM party_members WHERE party_id = ? AND member_id = ?'); $stmt->execute([$partyId, $targetId]);
        $stmt = $db->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(is_ready), 0) AS ready FROM party_members WHERE party_id = ?'); $stmt->execute([$partyId]); $counts = $stmt->fetch(PDO::FETCH_ASSOC);
        if ((int)$counts['total'] > 0 && (int)$counts['total'] === (int)$counts['ready']) {
            $stmt = $db->prepare('UPDATE parties SET ready_check_started = FALSE WHERE id = ?'); $stmt->execute([$partyId]);
        }
        $db->commit(); reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/ready$#', $path, $match) && $method === 'PUT') {
        $input = body(); $ready = ($input['ready'] ?? false) === true;
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT ready_check_started FROM parties WHERE id = ? FOR UPDATE'); $stmt->execute([(int)$match[1]]); $party = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$party || !(bool)$party['ready_check_started']) { $db->rollBack(); reply(409, ['error' => 'No active ready check']); }
        $stmt = $db->prepare('SELECT 1 FROM party_members WHERE party_id = ? AND member_id = ?'); $stmt->execute([(int)$match[1], $me['id']]);
        if (!$stmt->fetch()) { $db->rollBack(); reply(409, ['error' => 'Join the party before marking ready']); }
        $stmt = $db->prepare('UPDATE party_members SET is_ready = ? WHERE party_id = ? AND member_id = ?'); $stmt->execute([(int)$ready, (int)$match[1], $me['id']]);
        $stmt = $db->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(is_ready), 0) AS ready FROM party_members WHERE party_id = ?'); $stmt->execute([(int)$match[1]]); $counts = $stmt->fetch(PDO::FETCH_ASSOC);
        if ((int)$counts['total'] > 0 && (int)$counts['total'] === (int)$counts['ready']) {
            $stmt = $db->prepare('UPDATE parties SET ready_check_started = FALSE WHERE id = ?'); $stmt->execute([(int)$match[1]]);
        }
        $db->commit();
        reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)$#', $path, $match) && $method === 'DELETE') {
        $stmt = $db->prepare('INSERT IGNORE INTO hidden_parties (member_id, party_id) SELECT ?, id FROM parties WHERE id = ?');
        $stmt->execute([$me['id'], (int)$match[1]]);
        if ($stmt->rowCount() === 0) { $stmt = $db->prepare('SELECT id FROM parties WHERE id = ?'); $stmt->execute([(int)$match[1]]); if (!$stmt->fetch()) reply(404, ['error' => 'Party not found']); }
        reply(200, ['ok' => true]);
    }
    if (preg_match('#^/v1/parties/([1-9][0-9]*)/members$#', $path, $match) && $method === 'DELETE') {
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT owner_id FROM parties WHERE id = ? FOR UPDATE'); $stmt->execute([(int)$match[1]]); $party = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$party) { $db->rollBack(); reply(404, ['error' => 'Party not found']); }
        $stmt = $db->prepare('DELETE FROM party_members WHERE party_id = ? AND member_id = ?'); $stmt->execute([(int)$match[1], $me['id']]);
        if ((int)$party['owner_id'] === (int)$me['id'] && $stmt->rowCount() > 0) {
            $stmt = $db->prepare("SELECT member_id FROM party_members WHERE party_id = ? ORDER BY (party_role = 'admin') DESC, joined_at ASC, member_id ASC LIMIT 1");
            $stmt->execute([(int)$match[1]]); $successor = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($successor) {
                $stmt = $db->prepare('UPDATE parties SET owner_id = ?, ready_check_started = FALSE WHERE id = ?'); $stmt->execute([(int)$successor['member_id'], (int)$match[1]]);
                $stmt = $db->prepare("UPDATE party_members SET party_role = 'member', is_ready = FALSE WHERE party_id = ? AND member_id = ?"); $stmt->execute([(int)$match[1], (int)$successor['member_id']]);
            } else {
                $stmt = $db->prepare('UPDATE parties SET ready_check_started = FALSE WHERE id = ?'); $stmt->execute([(int)$match[1]]);
            }
        }
        $stmt = $db->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(is_ready), 0) AS ready FROM party_members WHERE party_id = ?'); $stmt->execute([(int)$match[1]]); $counts = $stmt->fetch(PDO::FETCH_ASSOC);
        if ((int)$counts['total'] > 0 && (int)$counts['total'] === (int)$counts['ready']) {
            $stmt = $db->prepare('UPDATE parties SET ready_check_started = FALSE WHERE id = ?'); $stmt->execute([(int)$match[1]]);
        }
        $db->commit(); reply(200, ['ok' => true]);
    }
    reply(404, ['error' => 'Not found']);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log($e->getMessage());
    reply(500, ['error' => 'Server error']);
}
