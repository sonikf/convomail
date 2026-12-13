-- ============================================================================
-- Copyright (C) 2026 DPG Supply
-- Copyright (C) 2026 Nick Fragoulis
--
-- This program is free software; you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation; either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- Emails to send later (Send later on the compose page). The email itself waits in the Drafts folder of its account
-- (draft_folder, draft_uid, draft_msgid); the scheduled job ConvomailScheduler::runDue() sends it at date_send as
-- fk_user, logs it and deletes the draft. status: 0 waiting, 2 sending, 1 sent, -1 failed (error), 9 cancelled. A run that
-- dies while sending marks the email failed, never sends it again (docs/SEND-LATER.md).

CREATE TABLE llx_convomail_scheduled(
    rowid           INTEGER       AUTO_INCREMENT PRIMARY KEY,
    entity          INTEGER       NOT NULL DEFAULT 1,
    fk_account      INTEGER       NOT NULL,
    fk_user         INTEGER       NOT NULL,             -- who scheduled it: it is sent as this user
    draft_folder    VARCHAR(255)  NOT NULL,
    draft_uid       INTEGER       NOT NULL,
    draft_msgid     VARCHAR(255)  NOT NULL,
    subject         VARCHAR(255),                       -- shown in the list of scheduled emails
    recipients      VARCHAR(512),
    date_send       DATETIME      NOT NULL,
    status          SMALLINT      NOT NULL DEFAULT 0,
    error           TEXT,
    notified        SMALLINT      NOT NULL DEFAULT 0,   -- 1 once the user was shown it was not sent
    fk_actioncomm   INTEGER,                            -- the event of the sent email
    date_creation   DATETIME      NOT NULL,
    tms             TIMESTAMP
) ENGINE=innodb;
