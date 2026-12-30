ALTER TABLE members ADD can_create_events BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE parties ADD rally_world INT NULL, ADD rally_x INT NULL, ADD rally_y INT NULL, ADD rally_plane INT NULL;
