-- Copyright (C) 2026 DPG Supply

ALTER TABLE llx_convomail_scheduled ADD INDEX idx_convomail_scheduled_due (status, date_send);
ALTER TABLE llx_convomail_scheduled ADD INDEX idx_convomail_scheduled_user (fk_user);
ALTER TABLE llx_convomail_scheduled ADD INDEX idx_convomail_scheduled_draft (fk_account, draft_uid);
