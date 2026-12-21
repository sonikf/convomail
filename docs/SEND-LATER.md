# Send later

Schedule an email from the compose page; Dolibarr sends it at that time, as the user, even with Dolibarr closed. Built in PR #30 with Undo send and the checks before sending; those two run in the browser only and are described in [ARCHITECTURE.md](ARCHITECTURE.md) 6.15.

- Code: `ConvomailScheduler` (`class/convomailscheduler.class.php`), `compose.php`, `user_accounts.php`, `convomail_scheduled_notices()` (`lib/convomail.lib.php`)
- Table: `llx_convomail_scheduled` (ARCHITECTURE 3)
- Scheduled job: *Send scheduled emails* (`ConvomailCronSendScheduled`, `ConvomailScheduler::runDue()`)

## 1. What the user sees

1. Compose: **Save → Send later…** opens a date and time under the buttons (the user's time zone; tomorrow 08:00 to start with), with **Schedule** and **Cancel**. The time must be at least a minute ahead and within a year.
2. **Schedule** saves the email in the Drafts folder of the account and goes back to where compose was opened from, with "Scheduled for …".
3. The user card's **Mail accounts** tab lists the user's scheduled emails: waiting, sending, or not sent with the reason. Each has **Open** (compose on the draft) and **Cancel** (the draft stays) or **Remove**.
4. At the first run of the job after that time, the email goes from the account as the user, is logged on the agenda like any email sent from compose, and the draft is deleted.
5. When it could not be sent, the user is told once on their next mailbox, Combined Inbox or compose page, and the Mail accounts tab keeps the reason until removed.

Opening a scheduled draft in compose cancels its schedule (the email may change): the notice says so, and the user sends it or uses Send later again. Saving or sending that form cancels it too.

## 2. How

### Scheduling

`compose.php` handles `action=send` with `sendlater` and `sendat` as a send: the same checks on account, recipients and files. It then saves the draft as **Save draft** does, with Document Browser files attached rather than linked, since a link made now could expire before the send. `ConvomailScheduler::schedule()` stores the account, user, entity, the draft's folder, UID and Message-ID, the subject and recipients for the list, and the time.

The email itself stays on the mail server. The table holds no body and no files, so nothing is copied into Dolibarr's database, and the user can see and change the draft in any mail app.

### Sending

`runDue()` runs as the job, per entity:

1. Rows left **sending** for more than 15 minutes belong to a run that died. They are marked **not sent** with *Sending was interrupted…*, never retried (see section 3).
2. Up to 20 due rows of this entity are taken one by one with `UPDATE … SET status = 2 WHERE rowid = … AND status = 0`. A row another run took meanwhile is skipped, so two runs never send one email twice.
3. `sendOne()`:
   - loads the user: active, with `message->send`, and `canSend()` on the account at that time;
   - fetches the draft by UID and checks its Message-ID, so a draft replaced or changed in another mail app is not sent;
   - rebuilds it as compose's draft mode does (body, attachments, embedded images, the context in the `X-Convomail-Draft` header);
   - sends with `ConvomailTransport::send()` as that user (Sent copy, triggers, event author);
   - logs it with `logSent()`, deletes the draft, and stores the event id.
4. A failure stores the reason and `notified = 0`. The run returns -1, with `$this->error` set, so **Scheduled jobs** shows the run as failed.

### Availability

`jobState()` answers whether anything will send a scheduled email:

| Reason | When |
|---|---|
| `ConvomailSendLaterNoCron` | The Scheduled jobs module is off |
| `ConvomailSendLaterJobOff` | The job is missing or disabled |
| `ConvomailSendLaterNotRunning` | The job has not run (or, if new, been created) within its interval plus an hour: no system cron calls `cron_run_jobs.php` |

When not ok:
- compose doesn't print **Send later…** or its panel, and refuses a posted `sendlater` with the reason, keeping the form;
- Convomail's setup page shows the reason on its **Send later** row;
- the Mail accounts tab warns that waiting emails won't go, and why.

A waiting email past its time by more than the interval plus an hour shows **Late** (`isLate()`).

## 3. Why

- **Drafts folder, not the database.** The email exists once, where the user expects it. Dolibarr stores no body or attachment it would have to secure and purge. Cancelling is just forgetting the row.
- **Every 5 minutes, not every minute.** Core runs jobs on a fixed interval and a module can't ask for a run at a given time (UPSTREAM item 23). A run a minute is a query a minute on every install, for a feature most users rarely use; 5 minutes is close enough for "send tomorrow at 8". Admins can change the interval in **Home → Admin tools → Scheduled jobs**; the setting survives upgrades and disabling the module.
- **Offered only when it will work.** Many servers never set up the system cron for Dolibarr's jobs. Without the check, an email would wait forever with nobody told.
- **An interrupted send is never retried.** The draft is deleted only after the mail server took the email. A run that died in between leaves the row sending: retrying could send it twice. The user is told, and decides after looking at the Sent folder.
- **Told once, kept in the list.** People schedule emails because they will be away. A warning on the next page they open reaches them; the list keeps the detail.

## 4. Security model

- **Own rows only.** The account, folder and UID that cancel a schedule come from the compose form. `forDraft()` and `cancelForDraft()` match the current user (`fk_user`), and on send only the draft target `convomail_draft_target()` accepted. Another user naming someone's draft can't cancel their schedule. The Mail accounts tab lists and cancels the user's own rows only (POST with token).
- **Rights at sending time.** The email goes as the user who scheduled it, with the rights they have then. A user disabled meanwhile, or who lost `message->send` or access to a shared mailbox, gets *not sent* instead.
- **Same path as a send from compose.** The draft is rebuilt and sent through the same code (`ConvomailTransport`, virus check on attachments, `logSent()`), so a scheduled email is filtered and logged as any other.
- **Draft checked by Message-ID.** A draft replaced on the server under the same UID (another mail app) is not sent.
- **Entity.** Each entity's job sends that entity's rows, with that entity's settings.

## 5. Tests

On the dev stack (`dev/README.md`), with Dolibarr's cron run by hand: `php scripts/cron/cron_run_jobs.php <key> admin <job id> --force`.

1. Schedule, then set `date_send` in the past and run the job: sent, logged, draft deleted, row sent.
2. A second user posts compose with `draftaccountid`, `draftfolder`, `draftuid` of the first user's scheduled draft (save, send, open): the row stays waiting. The owner opening it cancels it.
3. Set a row to sending with `tms` 20 minutes ago and run the job: not sent with the interrupted reason, nothing sent. The next mailbox page shows it once.
4. A row of another entity is left alone.
5. Disable the job, set its last run 3 hours ago, turn the Scheduled jobs module off, in turn: no **Send later…**, a forced POST is refused, and setup shows each reason.
6. Delete the draft over IMAP, then run: not sent, *The draft is no longer in the Drafts folder…*.
