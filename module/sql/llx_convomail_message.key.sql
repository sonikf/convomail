-- Copyright (C) 2026 DPG Supply

ALTER TABLE llx_convomail_message ADD UNIQUE INDEX uk_convomail_message_account_msgid (fk_account, msgid);
ALTER TABLE llx_convomail_message ADD INDEX idx_convomail_message_fk_actioncomm (fk_actioncomm);
-- Replies are looked up by In-Reply-To within a mailbox (conversations, and the MCP thread walk)
ALTER TABLE llx_convomail_message ADD INDEX idx_convomail_message_account_reply (fk_account, in_reply_to);
