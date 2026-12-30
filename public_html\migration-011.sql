ALTER TABLE clan_events
    ADD COLUMN boss_target VARCHAR(80) NULL,
    ADD COLUMN competition_ends_at DATETIME NULL;

ALTER TABLE clan_event_members
    ADD COLUMN kill_count INT UNSIGNED NOT NULL DEFAULT 0;
