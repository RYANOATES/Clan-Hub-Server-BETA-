# Clan Hub Beta API

PHP 8+ and MySQL service for the Clan Hub Beta RuneLite plugin. Deploy only to `springgreen-dolphin-463860.hostingersite.com`.

## Setup

1. Create a MySQL database assigned to this site and import `schema.sql`.
2. Put `public_html/index.php` and `public_html/.htaccess` in the site's document root.
3. Put `config.php` in `public_html/private/`, based on `config.example.php`. Both the root and private `.htaccess` rules deny web access to that directory. Use a long random invite code and store only its SHA-256 hash.
4. Require HTTPS. Do not enable caching for API responses.

`POST /v1/register` accepts `{ "name": "Player", "inviteCode": "..." }` and returns a bearer token for that name. Registering again with the clan code replaces the previous token, which allows recovery after a lost client token. Send `Authorization: Bearer <token>` for all other `/v1` routes. The shared code does not verify ownership of a RuneScape account; anyone holding it can claim or reclaim a name. Keep the code, config file, and token private.

`PUT /v1/presence` accepts `{ "shareLocation": false }` or `{ "shareLocation": true, "world": 301, "x": 3200, "y": 3200, "plane": 0 }`. Presence expires from the visible roster after 90 seconds. `DELETE /v1/presence` immediately clears it. `GET /v1/members` returns active members and only locations that were explicitly shared. `GET` and `POST /v1/parties` list/create parties; `POST` and `DELETE /v1/parties/{id}/members` join/leave.

Migration `migration-003.sql` adds per-member hidden parties. `DELETE /v1/parties/{id}` hides a party from that member's list; `POST /v1/parties/{id}/members` makes it visible again when joining.

Migration `migration-004.sql` adds upcoming clan events and signups. `GET` and `POST /v1/events` list and create events; creation accepts `{ "title": "Vorkath", "startsAt": "2026-10-31T19:30:00+00:00", "capacity": 5 }`. Members use `POST` and `DELETE /v1/events/{id}/members` to join or leave, and `PUT /v1/events/{id}/ready` with `{ "ready": true }` to mark readiness. Events accept starts within 30 days and remain listed until two hours after their start.

Migration `migration-006.sql` limits each member to one active party and adds a six-character join code and ready state. `GET /v1/parties` includes `activeParty` with the code, roster, and ready statuses. `POST /v1/parties/join` accepts `{ "code": "A1B2C3" }`. The party creator starts or restarts a ready check with `POST /v1/parties/{id}/ready-check`; joined members set readiness with `PUT /v1/parties/{id}/ready` and `{ "ready": true }`.

Migration `migration-002.sql` adds manual clan feed posts and boss invites. `GET` and `POST /v1/activity` list/create posts. `GET` and `POST /v1/invites` list/create boss invites; the list includes accepted and declined member names for each invite. `PUT /v1/invites/{id}/response` accepts `{ "response": "accepted" }` or `declined`. Invites expire after two hours, and the feed reads posts from the last 30 days.

Migration `migration-007.sql` links each new boss invite to a new party. The invite creator joins that party immediately. Accepting an invite joins its party if the member is not already in another party. Party ready checks end automatically when every current member marks ready. Active party members include recently shared locations for the plugin's map buttons; locations that are not shared or are stale are omitted. The event overlay appears from 30 minutes before the scheduled start until two hours afterward.

Migration `migration-008.sql` records party join time. When a party creator leaves, ownership passes to the earliest joined admin, or to the earliest joined member if no admin remains. Existing members whose join time was not previously recorded use their member ID as a tie breaker. An empty party remains in history; its next joiner becomes creator. Party creators and admins can remove members, while only creators can remove admins. The creator cannot be removed by another member.

Migration `migration-009.sql` adds clan event permissions and party rally coordinates. Only the clan creator can grant or revoke event creation through `PUT /v1/event-permissions/{memberId}` with `{ "canCreateEvents": true }`; `GET /v1/event-permissions` returns the caller's permission and the full roster to the creator. Party creators and admins can set or clear `PUT`/`DELETE /v1/parties/{partyId}/rally`. Party members see the rally point in their active party response. The plugin adds a world map marker and a right click action for leaders to select a rally point.

The API is deployed to the stated Hostinger site. The RuneLite plugin connects to it for presence, member listing, and parties.
