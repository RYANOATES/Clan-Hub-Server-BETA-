ALTER TABLE parties ADD COLUMN join_code CHAR(6) NULL;
ALTER TABLE parties ADD COLUMN ready_check_started BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE party_members ADD COLUMN is_ready BOOLEAN NOT NULL DEFAULT FALSE;
DELETE pm_remove FROM party_members pm_remove JOIN party_members pm_keep ON pm_remove.member_id = pm_keep.member_id AND pm_remove.party_id > pm_keep.party_id;
ALTER TABLE party_members ADD UNIQUE KEY one_active_party_per_member (member_id);
UPDATE parties SET join_code = LPAD(HEX(id), 6, '0') WHERE join_code IS NULL;
