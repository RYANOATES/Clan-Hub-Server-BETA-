ALTER TABLE clan_events
    ADD COLUMN access_mode ENUM('clan', 'invite') NOT NULL DEFAULT 'clan';

CREATE TABLE clan_event_invites (
    event_id BIGINT UNSIGNED NOT NULL,
    member_id BIGINT UNSIGNED NOT NULL,
    invited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id, member_id),
    FOREIGN KEY (event_id) REFERENCES clan_events(id) ON DELETE CASCADE,
    FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
);
