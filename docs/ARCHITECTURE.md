# Convomail architecture

How the module is put together: what each part does, what it stores, and how information moves between Dolibarr, the user's mail server and the agenda. Written for whoever (person or agent) works on it next. State as of **1.4.0**.

- What the module does for users: [README.md](../README.md)
- What is planned: [ROADMAP.md](ROADMAP.md)
- Core gaps it works around: [UPSTREAM.md](../UPSTREAM.md)
- How to work on it: [CLAUDE.md](../CLAUDE.md)

## Contents

1. [Big picture](#1-big-picture)
2. [Repository layout](#2-repository-layout)
3. [Data model](#3-data-model)
4. [Identifiers and conventions](#4-identifiers-and-conventions)
5. [Classes](#5-classes)
6. [Flows](#6-flows)
7. [Pages and endpoints](#7-pages-and-endpoints)
8. [Registration: rights, menus, tabs, hooks, settings](#8-registration-rights-menus-tabs-hooks-settings)
9. [Security model](#9-security-model)
10. [External code](#10-external-code)
11. [Known limits](#11-known-limits)

---

## 1. Big picture

Convomail adds email to Dolibarr without copying the mailbox into it.

- **Mail stays on the mail server.** The mailbox pages talk to the user's IMAP server on every request. Dolibarr stores only accounts, plus one link row per message that was sent or filed.
- **Every message that matters is an agenda event.** Sent mail, mail filed with *Log to…* and replies filed automatically all become `llx_actioncomm` rows linked to a third party, contacts and a project. Core's conversation views and the module's project Emails tab read those events. Nothing else is needed to see a customer's email history.
- **Sending goes through core.** `CMailFile` sends through the user's own SMTP server, with a dedicated `convomail` send context whose settings are put in memory for one send.

```
            Dolibarr pages                          Convomail services                 Outside
 ┌──────────────────────────────┐      ┌──────────────────────────────────┐      ┌──────────────┐
 │ mailbox.php  (3 panes)       │─────▶│ ConvomailHordeMailboxClient      │─────▶│ IMAP server  │
 │ ajax/message.php (pane)      │      │   (ConvomailMailboxClient)       │      └──────────────┘
 │ ajax/action.php  (actions)   │      │ ConvomailRenderer (safe HTML)    │
 │ message.php      (full page) │      │ ConvomailProjectResolver         │
 │ compose.php                  │─────▶│ ConvomailTransport ── CMailFile ─┼─────▶ SMTP server
 │ project_emails.php (tab)     │      │ ConvomailMatcher                 │
 │ user_accounts.php  (tab)     │      │ ConvomailLogger ─────────────────┼──┐
 │ admin/setup.php              │      │ ConvomailView (shared views)     │  │
 │ public/open.php (no login)   │─────▶│ ConvomailTracker                 │  │
 └──────────────────────────────┘      └──────────────────────────────────┘  │
                                                                              ▼
                     llx_convomail_account · llx_convomail_message · llx_actioncomm (+ _resources)
                                        └── read by core conversation views and the project Emails tab
```

## 2. Repository layout

```
convomail/
  README.md               User documentation
  UPSTREAM.md             Core gaps the module works around (one table)
  CLAUDE.md / AGENTS.md   Guide for agents working on the repo
  docs/
    ARCHITECTURE.md       This file
    ROADMAP.md            Done, next, open decisions
    *.jpg                 Screenshots used by the README
  patches/                Optional core patch (Email setup tab) + held upstream PR draft
  dev/                    Fixtures and end-to-end scripts for the Docker dev stack
  bin/build.py            Release build: version bump, composer install, zip
  docker-compose.yml      Dev stack: Dolibarr (port 8114), MariaDB, GreenMail
  module/                 Installed as htdocs/custom/convomail
    core/modules/modConvomail.class.php     Descriptor: ID, rights, menus, tabs, hooks, constants
    core/triggers/interface_99_...Trigger   Placeholder trigger (debug log only)
    class/                Business classes (section 5)
    lib/convomail.lib.php Helpers (account access, folder cache, presets, templates, project contacts)
    mailbox.php           Three-pane mailbox + automatic filing
    tpl/combined.tpl.php  Combined Inbox (mailbox.php?view=combined, 6.2d)
    message.php           One message on its own page + full "Log to..." form
    compose.php           New mail, reply (agenda event or mailbox message), forward
    project_emails.php    Emails tab of a project
    user_accounts.php     Mail accounts tab of a user
    oauth.php             Connect with Google / Microsoft 365: consent redirect, provider callback, disconnect
    attachment.php        Streams one MIME part
    ajax/message.php      Reading-pane HTML fragment
    ajax/thread.php       Conversation under a message, and one of its messages opened
    ajax/context.php      Context panel right of a message (HTML fragment), and the user's show/hide choice
    ajax/folder.php       Folder management: create, rename, delete an empty folder (JSON)
    ajax/action.php       Mailbox actions (JSON)
    ajax/poll.php         New-mail check of the mailbox page (JSON, 6.2b)
    ajax/unread.php       Unread count and shortlist of the top-bar indicator (JSON, 6.2c)
    ajax/combined.php     Mark all as read of the Combined Inbox (JSON, 6.2d)
    ajax/template.php     Email template, substituted (JSON)
    ajax/projectcontacts.php  Project contacts for compose chips (JSON)
    ajax/thirdpartycontacts.php  A third party's address and contacts for compose chips (JSON)
    ajax/addresses.php    Address suggestions for To / Cc / Bcc (JSON)
    ajax/debug.php        Diagnostics (admin + debug mode)
    public/open.php       Open-tracking image (no login)
    admin/setup.php       Module setup
    sql/                  Tables, keys, upgrades (section 3)
    js/convomail.js       Mailbox behaviour; full-page view toolbar; iframe sizing
    js/convomail-compose.js   Templates and project contact chips
    css/convomail.css     Mailbox, project tab and compose styles (theme variables)
    langs/en_US/convomail.lang
    composer.json/.lock   bytestream/horde-imap-client, ezyang/htmlpurifier
    vendor/               Composer output (not in git; built into the release zip)
```

## 3. Data model

### Module tables

**`llx_convomail_account`**: one row per mailbox a user can use (`ConvomailAccount`).

| Column | Meaning |
|---|---|
| `rowid`, `entity` | Id; multicompany entity |
| `fk_user` | Owner. Only the owner sends from it; a user with `account->admin` may manage and read it |
| `label`, `email` | Display name and address used as From |
| `imap_host`, `imap_port`, `imap_encryption` | IMAP server; encryption `ssl` (implicit TLS), `tls` (STARTTLS) or `none` |
| `smtp_host`, `smtp_port`, `smtp_encryption` | SMTP server; same encryption values |
| `login`, `pass_crypted` | Login; password encrypted with `dolEncrypt()`, never sent to the browser (empty for OAuth accounts) |
| `auth_type`, `oauth_app` | `password` or `oauth`; for OAuth, the core OAuth app used (`GOOGLE-<name>`, `MICROSOFT3-<name>`, `MICROSOFT-<name>`) |
| `sent_folder` | Folder for the Sent copy; auto-detected (SPECIAL-USE `\Sent`, then common names), created as `Sent` if missing |
| `server_saves_sent` | 1 = the server keeps its own copy of sent mail (Gmail, Microsoft 365); skip the IMAP copy |
| `is_default` | One per user; first account offered |
| `status` | 1 enabled, 0 disabled |
| `date_creation`, `tms`, `fk_user_creat`, `fk_user_modif`, `import_key` | Standard |

Keys: `(entity, fk_user)`, `status`.

**`llx_convomail_account_access`**: users granted a shared mailbox (`fk_account`, `fk_user`, `can_send`; unique per account and user). An account with `fk_user = 0` is shared.

**`llx_convomail_scheduled`**: emails to send later (`ConvomailScheduler`). The email is a draft of the account's Drafts folder (`draft_folder`, `draft_uid`, `draft_msgid`); `fk_user` sends it at `date_send`. `status` 0 waiting, 2 sending, 1 sent (`fk_actioncomm`), -1 failed (`error`), 9 cancelled; `notified` 1 once the user was shown a failed one; `subject` and `recipients` only for the list. `tms` is written by the class (the stale-sending check reads it). Keys: `(status, date_send)`, `fk_user`, `(fk_account, draft_uid)`.

**`llx_convomail_message`**: one row per message Convomail sent or filed (`ConvomailMessage`). It links a Message-ID to its agenda event.

| Column | Meaning |
|---|---|
| `fk_account` | Account it was sent from or read in |
| `folder`, `uid` | Where it was in the mailbox (Sent copy for sent mail; may be empty); `uid` is BIGINT (1.4.0: IMAP UIDs are unsigned 32-bit integers) |
| `msgid` | Message-ID without angle brackets (see section 4) |
| `in_reply_to` | Parent Message-ID. Used to build threads in the project Emails tab |
| `direction` | 1 out (sent), 2 in (received, filed) |
| `fk_actioncomm` | The agenda event |
| `date_message` | Message date |
| `read_receipt` | 1 = a read receipt was requested |
| `track_key` | Open-tracking key (32 hex) when tracking was on for that send |
| `nb_open`, `date_first_open`, `date_last_open` | Open counters (counted kinds only, 6.6) |
| `open_detail` | JSON `{"k": {kind: count}, "r": [[time, kind], …]}`: loads by kind, the team's and scanners' included, and the latest 20 (1.1.0; no address or user agent) |
| `date_creation`, `tms`, `fk_user_creat`, `import_key` | Standard (`fk_user_creat` = sender, used for the "opened" event owner) |

Keys: unique `(fk_account, msgid)`, unique `track_key`, `fk_actioncomm`.

**Index added to core:** `idx_actioncomm_email_msgid` on `llx_actioncomm.email_msgid`. Every project and thread lookup goes through it.

### Core tables used

| Table | Use |
|---|---|
| `llx_oauth_token` | OAuth accounts: one row per account, service `<Google\|Microsoft3\|Microsoft>-convomail<account id>`, `token` = serialized phpoauth token encrypted by `DoliStorage`, `fk_user` = owner. The Google service may also leave its consent `state` in the same row |
| `llx_actioncomm` | The agenda event of each message. Fields: `code`, `fk_action` (type), `label` (subject), `note` (cleaned HTML body), `datep`, `fk_soc`, `fk_project`, `fk_element`/`elementtype` (origin document), `email_msgid`, `email_from`, `email_sender`, `email_to`, `email_tocc`, `email_tobcc`, `email_subject`, `fk_user_action` (owner) |
| `llx_actioncomm_resources` | Assigned contacts (`element_type = socpeople`) and users of each event |
| `llx_c_actioncomm` | Event types. `AC_EMAIL` is activated by the module (inactive by default in core) |
| `llx_socpeople`, `llx_societe` | Matching addresses to contacts and third parties |
| `llx_projet`, `llx_element_contact` | Projects and their contacts (compose chips, suggestions) |
| `llx_c_email_templates` | Email templates offered in compose |
| `llx_user` (`signature`), `llx_user_param` | Signature; `CONVOMAIL_LAST_ACCOUNT` / `CONVOMAIL_LAST_FOLDER` (mailbox remembers where the user was) |
| `llx_const` | Module settings (section 8) |
| Agenda documents directory | Attachments copied to `<agenda dir_output>/<event id>/` |

### Agenda event codes written by Convomail

| What | `type_code` | `code` | Linked to |
|---|---|---|---|
| Sent from Convomail | `AC_EMAIL` | `AC_EMAIL` | third party, matched contacts, project, origin document |
| Received, filed (Log to…, one-click, automatic) | `AC_OTH_AUTO` | `AC_EMAIL_IN` | third party, contacts, project. Same codes as core's Email Collector |
| Filed message the user had sent from elsewhere (From is one of their accounts) | `AC_EMAIL` | `AC_EMAIL` | same |
| First open of a tracked message | `AC_OTH_AUTO` | `AC_CONVOMAIL_OPENED` | same third party, contacts, project as the sent event; owner = sender |

## 4. Identifiers and conventions

- **Message-IDs** are stored without `<>`.
  - Mail sent by Convomail gets core's form: `<time>.<n>.swiftmailer-dolibarr-<trackid>@<instance hash>`.
  - Swift Mailer replaces the Message-ID right after sending, so `ConvomailTransport` puts the delivered one back before building the Sent copy.
- **Tracking id in the Message-ID** (`ConvomailTransport::buildTrackId()`, the same scheme core and Email Collector use):
  - `proj<id>` when a project is set;
  - else `pro` / `ord` / `inv` / `tic` / `con` + id for the origin document;
  - else `thi<id>` (third party), else `ctc<id>` (contact).

  Replies quote it in In-Reply-To / References, which is how both the resolver (`-proj<id>@`) and core's Email Collector route them.
- **Messages without a Message-ID** get a stable stand-in, `convomail-<account id>-<md5(folder|uid|date)>@local` (`ConvomailView::msgid()`).
- **IMAP identity of a message** is account + folder + UID. UIDs are only stable within a folder; moving a message changes them.
- **List order** is newest arrival first: INTERNALDATE (when the server received the message), then UID (`newestFirst()`). A message moved back into a folder (Not spam, or back from Archive) keeps its arrival time but gets a new, higher UID, so it returns to its place rather than the top. Server-side SORT is not used (results vary between servers, and the bundled Horde can lose their order). Arrival times never change for a UID, so they are kept per mailbox folder in `<documents>/convomail/temp/arrival/<account>-<hash>.json` (with the UIDVALIDITY; shared by the mailbox's users) and only those of messages not seen before are fetched; a listing of the whole folder drops the times of messages gone. New-mail checks still go by UID (`pollFolder()`), so a message moved back while a list is open is announced as new and lands in its place.
- **Other orders** (`sortUids()`, the user's `CONVOMAIL_SORT`): correspondent, first recipient, subject and size come from the envelope and size of each message, fetched once and kept beside the arrival times in `<account>-<hash>.sort.json`. The first sort of a folder fetches every message (about 2 s of CPU per 20,000 on the dev Dovecot) and saves its progress every 10,000 messages, so a request killed by the host's time or memory limit is not started over. Each list load then sorts with one `array_multisort()` on ICU collation keys (`Collator::getSortKey()`, the user's language), newest first for ties and empty values last. A list longer than `CONVOMAIL_SORT_MAX_MESSAGES` (hidden, default 50,000) is not sorted that way: `listMessages()` returns it newest first with `unsorted`, and `mailbox.php` says so in a line above the list (`.cm-list-note`; not a popup, since the order is remembered and it would show at every load). Oldest first is never limited.
- **Effective sender:** `ConvomailMatcher::senders()` = the Reply-To people when they differ from From (`replyToOthers()`; servers copy From into an absent Reply-To), else From. Used for the list row ("X via Y"), `correspondent()`, the resolver's suggestion, and to decide that mail From the user but answering someone else is received (logging, Reply). `otherAddresses()` includes Reply-To, so filing links the visitor's contact and third party.
- **Folder roles:** `inbox`, `sent`, `drafts`, `junk`, `trash`, `archive`, or `''`. They come from SPECIAL-USE attributes, then common names (`ConvomailHordeMailboxClient::folderRole()`). Archive and Trash are created when missing.
- **Project match strengths** (`ConvomailProjectResolver`): `logged` > `thread` > `code` > `suggested`. Only `thread` and `code` are filed automatically.

## 5. Classes

| Class (file) | Responsibility | Key methods |
|---|---|---|
| `modConvomail` (core/modules) | Descriptor | `init()` loads `sql/`, activates `AC_EMAIL`, `delete_menus()`, `_init()`; `remove()` |
| `ConvomailAccount` | Account CRUD (CommonObject `*Common()`), password crypto, access, host allowlist | `fetchDefaultForUser()`, `fetchAllForUser()`, `canBeUsedBy()`, `readAccess()` (returns `own`/`shared`/`all`/`hierarchy`/`''`), `canRead()`, `canSend()`, `canManage()`, `checkHostAllowed()` / `isHostAllowed()`, `setPassword()`, `getPassword()`, `countForUser()` (tab badge), `clearSessionCache()` |
| `ConvomailCollector` | Automatic filing through core's Email Collector | `enable()` creates/updates `CONVOMAIL<id>_IN` (INBOX, `isanswer`) and `_OUT` (Sent folder, `isanswer` + `withouttrackingidinmsgid`, `code=SET:AC_EMAIL`), action `recordevent` with `userownerid/authorid=SET:<owner>`; `disable()`, `sync()` (called by `ConvomailAccount::update()` and on shared-mailbox access changes), `remove()` (by `delete()`), `status()`, `runNow()`, `refreshAll()` (on upgrade). Collector label "Convomail: Inbox/Sent replies of <address> (<owner or shared mailbox>)"; the description names the Dolibarr user (or the shared mailbox's users) and what the job does |
| `ConvomailOAuth` | OAuth sign-in (Google, Microsoft 365) on top of core's phpoauth services and `DoliStorage` | `providers()`, `availableApps()`, `appFor()`, `authorizationUrl()`, `handleCallback()`, `accessToken()` (refresh 5 minutes before expiry), `status()`, `disconnect()`, `mailSettings()` (in-memory settings for `CMailFile`) |
| `ConvomailMessage` | Link row CRUD | `fetchByMsgid()`, `fetchByTrackKey()` (no entity filter: public URL), `fetchByActioncomm()`, `countForProject()` (tab badge) |
| `ConvomailMailboxClient` (interface) | What the module needs from a mailbox protocol | `testConnection`, `listFolders`, `listMessages`, `fetchMessage`, `fetchPart`, `setSeen`, `setFlag`, `moveMessages`, `append`, `createFolder`, `renameFolder`, `deleteFolder`, `folderStatus`, `folderNamespace`, `findSentFolder`, `findFolderByRole`, `findRelated` |
| `ConvomailHordeMailboxClient` | IMAP implementation (Horde_Imap_Client). Returns plain arrays, never Horde objects | Summaries carry `uid, msgid, subject, date, from/to/cc/reply_to, in_reply_to, references, seen, answered, flagged, size, has_attachments, snippet`. `fetchMessage()` adds `parts` (`id, type, charset, name, disposition, cid, size`). Fallbacks: In-Reply-To from headers when ENVELOPE omits it; whole small parts when partial fetch returns nothing. `listFolders()` keeps subscribed folders only (`MBOX_SUBSCRIBED_EXISTS`; Horde always counts INBOX, so INBOX alone = no subscriptions = every folder), plus INBOX and the account's Sent folder. `createFolder()` subscribes and `renameFolder()` moves the subscription only when the server keeps subscriptions (`subscribedNames()`), or the first one would hide every other folder. `folderNamespace()` (personal prefix such as `INBOX.` + separator; `getNamespaces()` with `ob_return`), `folderStatus()` (messages, subfolders), `deleteFolder()`. `folderTree()` returns the list in tree order with `parent`, `depth`, `children`, `display` (name, or the unlisted levels too: "Ghost › Child") and `path` ("Clients › Acme", for menus): hierarchy read after the namespace prefix, standard folders always top level. `renameFolder()` moves the subscriptions of the folder and its subfolders |
| `ConvomailThread` | Conversation of a message across Inbox, Sent, Archive | `folders()`, `find()` (rounds of `findRelated()`), `html()`, `bodyHtml()` |
| `ConvomailContext` | Context panel: the records around one email (6.14) | `collect()` (conversation documents, third party, contact, project, open documents; every record through `fetchVisible()`), `html()`, `hookCards()`, `openRules()`, static settings `sections()`, `showAmounts()`, `openLimit()`, `canRead()` |
| `ConvomailRenderer` | Message body to safe HTML | `cleanBody($allowImages, $forStorage)`, `iframeDocument()`, `attachments()`, static `purify()` (HTMLPurifier; `cid:` scheme via `ConvomailHTMLPurifierCidScheme`) |
| `ConvomailTransport` | Send through the account's SMTP via `CMailFile`, copy to Sent | `send()`, `buildTrackId()`. Private: `overrideSmtpSettings()` / `restoreSmtpSettings()` (in-memory `MAIN_MAIL_*_CONVOMAIL`), `dedupePastedImages()` (core bug), `copyToSent()` |
| `ConvomailMatcher` | Addresses to contacts and third parties | `parseAddresses()`, `mapEmails()` (per address), `matchRecipients()` (contacts + single third party), `loggedEvents()` (Message-ID → event) |
| `ConvomailProjectResolver` | Which project a message belongs to | `resolvePage()` (whole page in about 4 queries), `resolve()`, `parentIds()`; `$projects` cache (ref, title, socid) |
| `ConvomailScheduler` | Send later (6.15) | `schedule()`, `forDraft()`, `cancelForDraft()` (the user's own rows), `cancel()`, `listForUser()`, `jobState()`, `isLate()`, `takeUnnotified()`, `runDue()` (scheduled job) |
| `ConvomailLogger` | Write agenda events + link rows | `logSent()`, `logReceived()`, `fetchReplyTarget()` |
| `ConvomailTracker` | Open tracking | `isEnabled()`, `newKey()`, `pixelHtml()`, `requestKind()` (`classify()` of the request: `signedIn()`, `ownRanges()`, user agent), `recordOpen($key, $kind)` (counted kinds update the counters; the first creates `AC_CONVOMAIL_OPENED`; every load goes in `open_detail`), `opens()` / `openOf()` (count, first and last open, kinds, latest loads), `openText()`, `recentText()`, `openIcon()`, `networkPatterns()` — shown on mailbox rows, the message, the conversation and the event card |
| `ConvomailUnread` | Unread indicator of the top bar (6.2c) | `mailboxes($user, $param)` (usable mailboxes and the chosen ones; also used by the Combined Inbox), `summary()`, `markAllRead($user, $maxuids, $mode, $param)`, `clearCache()` |
| `ConvomailCombined` | Combined Inbox (6.2d) | `choices()`, `mailboxes()`, `available()` (two or more), `page($user, $before, $after, $limit, $search, $searchBody, $refresh)`, `parseCursor()` / `cursorString()`, `patchCache()`, `clearCache()` |
| `ConvomailView` | Shared server-side views and filing | `render()` (reading pane / full page), `logMessage()` (filing used by all paths), `defaultLinks()`, `projectThreads()`, `projectBadge()`, `myEmails()`, `msgid()` |
| `ConvomailInvoiceFill` | The only door to the invoice reading component (6.13) | `enabled()`, `aiEnabled()`, `isCandidate()`, `fill($files, $values, 'data'\|'ai')` |
| Invoice reading component: `ConvomailEInvoice`, `ConvomailPdfEmbedded`, `ConvomailInvoiceAi`, `ConvomailInvoiceReader` | Reads invoice data from attachments; depends on core only (6.13) | `parse()`, `find()` / `text()` / `extract()`, `scrub()` / `prompt()` / `validate()` / `checkAmounts()` / `checkRates()`, `read()` / `readWithAi()` / `problemText()` |
| `ActionsConvomail` | Hooks | `getElementProperties`, `addMoreActionsButtons` (**Reply** on email events; third party, contact and project cards keep only core's **Send email**, see ROADMAP), `formObjectOptions` (receipt status on the event card) |

## 6. Flows

### 6.1 Send (compose → SMTP → Sent → agenda)
1. `compose.php` (GET) prefills from the context:
   - `socid` / `contactid` / `projectid` / `origin` + `originid`;
   - `replyto` (an agenda event);
   - `accountid` + `folder` + `uid` + `mode=reply|replyall|forward` (a mailbox message).

   Signature (`$user->signature`) when `CONVOMAIL_ADD_SIGNATURE`. Templates via `ajax/template.php`, project chips via `ajax/projectcontacts.php`, third party chips via `ajax/thirdpartycontacts.php` (`convomail_thirdparty_contacts()`: the third party's address, then its active contacts, private ones only for their creator; reloaded when `socid` changes, which also resets `contactid`), a `mailto=` link read by `convomail_parse_mailto()` (RFC 6068: to, cc, bcc, subject, body; other fields ignored, control characters taken out of addresses and subject, the body escaped) and, for a new email with recipients and no record, the third party and contact of the first known recipient (`ConvomailMatcher::mapEmails()`, each through `ConvomailTargets::fetchVisible()`), address suggestions in To / Cc / Bcc via `ajax/addresses.php` (jQuery UI autocomplete, multi-address).

   **To user(s) / Copy to user(s) / Cached copy to user(s)** (`sendtouser`, `sendtoccuser`, `sendtobccuser`) show when `MAIN_MAIL_ENABLED_USER_DEST_SELECT` is on (Setup > Emails, "Suggest emails of employees"; `"0"` is off, as core reads it). They suggest with `ajax/addresses.php?only=user` (active employees, up to 50, listed on click). On send, `convomail_user_addresses()` refuses any address that isn't an active employee's and adds the users to To, Cc or Bcc, skipping addresses already in an earlier field. With `CONVOMAIL_USERS_AS_ATTENDEES`, the To and Cc users (never Bcc) are passed as `userids` to `ConvomailLogger`, which assigns them to the event after the sender.

   The editor gets extra allowed content (`DolEditor::Create()` third argument) so CKEditor's filter keeps the reply quote's `<blockquote>` and border, and plain-text quotes come as `<br>` lines (`cleanBody(…, true)`).

   **AI writing tools** (core AI module enabled, rich editor): a panel posting to core's `ai/ajax/generate_content.php` (JSON `format=html`, `function` = `textgenerationemail` | `textrephraser` | `textsummarize` | `texttranslation`; core's prompts, service and model). `js/convomail-compose.js` `splitBody()` cuts the editor content at the first top-level block that is the signature (`-- `), a blockquote, or the quote intro (`data-intro`); only the part above is sent and replaced. Write adds that draft, and for replies/forwards the quoted message as text (`data-quote`, 8,000 characters at most). `cleanAiHtml()` drops code fences, a whole-body `<section>`, scripts, styles, event handlers and `style` attributes, so core's injection filter accepts the send. Core answers 200 with an error text when the provider is unreachable (UPSTREAM item 15): answers starting with core's error texts are shown as errors. **Undo** restores the editor content from before the change (CKEditor's own undo can't step over `setData()`).
2. POST `action=send`:
   - the account must be the user's own and enabled;
   - the body is read with `restricthtml` (rich editor) or raw and escaped (plain textarea);
   - attachments are uploaded to a per-send temp dir; the original message's parts the user ticked (`fwdparts[]`) are re-fetched from IMAP into it. Listed: `attachments()` (ticked for a forward, unticked for a reply) and `inlineImages()`, the images the HTML body shows by `cid:` (`shownCids()`; an image with a Content-ID the text never refers to counts as an attachment). For a forward, an image `cleanBody()` put in the quote (`embeddedCids`) starts unticked, one it could not (too large, SVG) starts ticked; for a reply all start unticked. Part names come from `convomail_part_filename()` (`image-<part>.png` when unnamed);
   - a forward's quote keeps inline raster images as `data:` images (`ConvomailRenderer::cleanBody(…, true, true)`, 1 MB each, 4 MB together, no SVG), which core embeds like pasted images (`dedupePastedImages()`, UPSTREAM 10); a reply's quote turns them into `[name]`;
   - files picked with the optional Document Browser module come as `dbfile[]` keys. Each goes through `DocBrowserService::resolve()` (the record's own access checks; one refused key stops the send) and `copyForMail()` into the same temp dir. Then `split()` turns the largest picks into share links when the total, uploads included, is over `DOCBROWSER_MAX_ATTACH_MB`. `shareLinks()` + `linksBlock()` go into the body above the signature or quote (`convomail_insert_before_signature()`), so the agenda copy has them too.
3. `ConvomailMatcher::matchRecipients()` gives the contacts and, if unambiguous, the third party. `buildTrackId()` makes the tracking id.
4. `ConvomailTransport::send()`:
   1. puts the account's SMTP settings in memory under the `convomail` context (swiftmailer mode, `MAIN_MAIL_ADD_INLINE_IMAGES_IF_DATA`);
   2. builds `CMailFile` (In-Reply-To / References = parent, read receipt flag);
   3. dedupes pasted images, then `sendfile()`;
   4. restores the Message-ID and removes the tracking image from the Sent copy;
   5. appends the copy to Sent over IMAP, unless `server_saves_sent`. A failure here is only a warning.
5. `ConvomailLogger::logSent()` creates an `AC_EMAIL` event (body without pasted images) and a `llx_convomail_message` row (direction 1), and copies the attachments.
6. Redirect to the third party's or project's conversation view.

### 6.2 Read (mailbox → reading pane)
1. `mailbox.php`:
   1. `convomail_get_usable_account()` picks the account: requested, else last used, else default;
   2. `convomail_folders()` lists folders (session cache, 5 minutes);
   3. the folder is chosen: explicit, else role, else last used, else INBOX;
   4. **Search**, when there is one (`ConvomailHordeMailboxClient::searchUids()`):
      - every word must match, each in From, To, Cc or Subject (`OR` of `HEADER` criteria). With `searchbody=1` it uses `TEXT` (headers and body), with a 120 s timeout;
      - servers that refuse grouped criteria get one simple search per header and word, merged by the module;
      - the matching UIDs are cached for 10 minutes in `<documents>/convomail/temp/search/<user>-<hash>.json`, keyed on the query and the folder's UIDVALIDITY, UIDNEXT and message count, so pages 2+ and repeats don't search again, and new or removed mail refreshes it.
   5. `listMessages()` loads one page (`convomail_page_size()`: the user's `CONVOMAIL_PAGE_SIZE`, else the setup default, else 25; 10/25/50/100), newest arrival first (UIDs descending, sorted by the module, not by server SORT), with References and previews.
2. `mapEmails()` and `resolvePage()` give each row its known contact or third party and its project chip.
3. **Automatic filing** (6.4) runs, then the page renders the three panes. `data-*` attributes on `.cm-app` carry the account, folder, CSRF token and endpoint URLs for `js/convomail.js`.
4. A row click fetches `ajax/message.php`. `ConvomailView::render()` then:
   1. `fetchMessage()` marks the message `\Seen`;
   2. resolves its project;
   3. `ConvomailRenderer::iframeDocument()` purifies the body, blocks remote images unless `showimages`, and rewrites `cid:` to `attachment.php`;
   4. returns the pane: toolbar, people, project line, attachments, sandboxed `<iframe srcdoc>`, and an empty `.cm-thread-slot` when the message has a Message-ID.

   In the pane, `.cm-view` is a column: `.cm-view-main` (toolbar to body, scrolls) / `.cm-resize-row` / `.cm-conv-slot` (scrolls; shown once the conversation has content: `cm-has-conv`). The full-page view keeps one flow. Mailbox columns are `var(--cm-col1) 5px var(--cm-col2) 5px 1fr` with `.cm-resize-col` handles; `bindLayout()` drags them (pointer capture, iframes made inert while dragging), keys ±16px (Shift ±64), double-click resets, sizes in `localStorage` `convomail.layout` (`col1`, `col2` px, `conv` fraction of the pane).

   The JS then fills the slot from `ajax/thread.php` (6.11). Message frames carry `data-compose` (compose URL with the account): `bindFrames()` listens for clicks inside the same-origin frame and sends `mailto:` links (to, cc, bcc, subject, body) to compose (`composeFromMailto()`), unless a modifier key is held (Shift: the system mail app). Compose puts a prefilled `message` above the signature.

   The JS swaps the pane, marks the row read and `history.replaceState`s the URL.
5. Under 768px wide, rows open `message.php` instead, the same view on a page.

### 6.3 File a message (Log to…)
- **One click** in the pane: POST `ajax/action.php action=log` with the resolved project, third party and contacts. The JS then reloads the pane and the list rows (`refreshRows()`: fetches the current list page and swaps its `.cm-rows`, keeping the selection, ticked rows and scroll), so project chips and replies filed with it show at once.
- **Full form** on `message.php?action=log`: choose third party, contacts and project, then POST `action=confirm_log`. A posted Cancel never logs.
- Both call `ConvomailView::logMessage()`:
  1. returns 0 if the Message-ID already has an event;
  2. copies the attachments to temp;
  3. `ConvomailLogger::logReceived()` writes `AC_EMAIL_IN`, or `AC_EMAIL` when the From is one of the user's own addresses, with the body from `cleanBody(false, true)` (inline images become `[name]`);
  4. writes the link row, direction 2.

### 6.4 Automatic filing of replies
- In `mailbox.php`, for the Inbox and Sent roles only, and when `CONVOMAIL_AUTOFILE_REPLIES` is set.
- Each listed message with strength `thread` or `code` that isn't logged yet is fetched and filed by `logMessage()`:
  - project from the resolver;
  - third party from the parent event or the project, else the matcher.
- At most 10 per page view; the user sees "N reply(ies) filed…".
- Only messages someone lists are filed. Background filing is on the roadmap.

### 6.5 Project Emails tab
`project_emails.php`:
1. Access checks: `restrictedArea()`, `restrictedProjectArea()`, and the agenda read right.
2. `ConvomailView::projectThreads()` loads every `AC_EMAIL` / `AC_EMAIL_IN` event of the project, joined to its link row.
3. A message joins its parent's thread via `in_reply_to`; otherwise it starts a thread keyed by its subject without Re:/Fwd:. A thread is titled by its first non-reply subject.
4. Threads are shown as `<details>`, each message with **Reply** (`compose.php?replyto=<event>`).

### 6.6 Open tracking (off by default)
1. At send time, when tracking is on and the box is ticked, a key goes into the link row and a 1×1 image pointing at `public/open.php?k=<key>&entity=<n>` goes into the delivered HTML only.
2. `public/open.php` (no login) always returns the GIF. When tracking is on and the key is 32 hex, `ConvomailTracker::requestKind()` classifies the load, then `recordOpen($key, $kind)` records it:
   - **team** (`internal`, not counted): `signedIn()` reads the session of the `DOLSESSID_<prefix>` cookie, if any, read-only with `use_cookies` off (no cookie is sent back), and checks that its login is an active internal user; or the address (`getUserRemoteIP()`, the same reading core uses at sign-in) is in `ownRanges()`: loopback, `SERVER_ADDR`, the admin's `CONVOMAIL_OPEN_IGNORE_IPS` (`networkPatterns()`), and `iplastlogin` / `ippreviouslogin` of active internal users (`fk_soc` empty) signed in within 30 days, an IPv6 one as its /64. Ranges are matched by `ConvomailAccount::ipInRange()`;
   - then by user agent: `gmail` (GoogleImageProxy), `yahoo` (YahooMailProxy), `apple` (exactly `Mozilla/5.0`, or 17.0.0.0/8), `scanner` (bots, scripts, mail security products; not counted), else `direct`.

   Counted kinds update `nb_open` and the dates; the first creates `AC_CONVOMAIL_OPENED`, whose note names the kind. Every load goes in `open_detail`, read again under `SELECT … FOR UPDATE` so two loads at once don't lose one. The address and user agent are not stored.
3. `ConvomailRenderer::stripTrackers()` removes any `<img>` whose source contains `convomail/public/open.php` (also after `#` behind Gmail's proxy) from incoming HTML before purifying, in `cleanBody()` and `purify()`: the reading pane with images on, quotes and forwards, and logged copies never load a tracking image.
4. `ActionsConvomail::formObjectOptions()` shows `openText()` on the sent event's card, the latest loads in its tooltip.

### 6.2b New-mail checks
- **Server:** `ajax/poll.php` (GET `accountid`, `folder`, `since`): `convomail_get_usable_account()`, the folder names from the session cache of `convomail_folders()` (no IMAP LIST; Sent, Trash and Drafts left out, 40 at most), `convomail_release_session()`, then `pollFolder()`: one `STATUS` (MESSAGES, UNSEEN, UIDNEXT, UIDVALIDITY) for the shown folder and the listed ones, and only when UIDNEXT moved past `since` a `UID SEARCH` limited to those new UIDs (the last 1000 at most). Nothing is fetched or marked read. Answers `{ok, new, newest, uidvalidity, unseen}`, or `{ok: false, error, halt}`: `halt` for an expired or revoked sign-in (`ConvomailOAuthReconnect`) and an account no longer usable.
- **Page:** `mailbox.php` puts `data-poll-*` on `.cm-app`: the interval (`convomail_poll_interval()`, `CONVOMAIL_POLL_INTERVAL`, 0/30/60/120/300 s, default 60, 0 = off), `data-maxuid` (the folder's newest UID from `listMessages()`, -1 on a search, whose first check then takes the baseline), `data-page`, `data-searching`, `data-folder-url` and the texts. The script checks every interval while `document.hidden` is false, pauses when the tab is hidden and checks on return when the last check is older than the interval.
- **New mail:** unread badges (`.cm-count`) and the title (`(n) Mailbox`) follow `unseen`. On the first page without a search, nothing ticked and nothing dragged, `refreshRows()` brings the rows, the count and the page arrows, and new rows flash (`cm-row-new`); otherwise the notice bar (`.cm-notice`) says "n new messages · Show" (Show refreshes in place on the first page, else opens it). A new UIDVALIDITY, or a newest UID below the page's (UIDs never go down otherwise), means the folder was recreated: the bar offers Reload and checks stop.
- **Errors:** a failed check is retried after 2×, then 4× the interval without a word; the third failure, or a `halt`, stops the checks and the bar shows the error with **Retry** (checks at once and resumes). An HTML answer (Dolibarr's login page) means the session ended: the bar offers Reload. Text only in the bar: no HTML from the server.

### 6.2c Unread indicator in the top bar
- **Hook:** `ActionsConvomail::printTopRightMenu` (context `toprightmenu`, Dolibarr 20+; `upgradeSchema()` rewrites `MAIN_MODULE_CONVOMAIL_HOOKS` so upgraded installs get it without re-enabling) prints an envelope link with `data-*` (endpoint, token, preview, interval, texts) and its own CSS/JS (`css/convomail-topbar.css`, `js/convomail-topbar.js`). Nothing is read from the mail server while the page renders.
- **Endpoint:** `ajax/unread.php` (GET, token, `refresh`) → `ConvomailUnread::summary()`: for each mailbox counted (`mailboxes()`: usable ones; user param `CONVOMAIL_UNREAD_ACCOUNTS`, ids or `none`, unset = own ones), `unreadMessages('INBOX', 200)` (STATUS UNSEEN, then SEARCH UNSEEN and the envelopes of the newest 200, no text). Mode (`CONVOMAIL_UNREAD_MODE`: `contacts` default, `all`, `off`): *contacts* keeps the messages whose sender (`ConvomailMatcher::senders()`, Reply-To aware) maps to a contact or third party (`mapEmails()`, names from `names()`), a count that is a lower bound past 200 unread (`plus`); *all* uses the STATUS count. The 8 newest form the shortlist (sender, matched name, subject, date, mailbox, `mailbox.php?accountid&folder=INBOX&uid` link). The result is cached a minute in `<documents>/convomail/temp/unread/<user>.json`, cleared when a message is opened (`ConvomailView::render()`), marked, moved or deleted (`ajax/action.php`) or the settings change.
- **Script:** loads the count after the page, then every `max(60, poll interval)` s while visible; a click shows the shortlist (`CONVOMAIL_UNREAD_PREVIEW`, `yes`/`no`; words, since `dol_set_user_param()` drops a `0`), Ctrl/Cmd-click or preview off opens the Inbox. The mailbox page sends `convomail:unread-refresh` when its new-mail check sees mail or a message is read (at most every 20 s). Values are written as text.
- **Mark all as read:** the dropdown's button (after a `confirm()`) POSTs `action=markread` with `maxuid[<account>]`, the newest unread UID counted per mailbox (`summary()`'s `accounts[].maxuid`). `ConvomailUnread::markAllRead()` takes the unread messages of each counted Inbox up to that UID (1000 newest at most), keeps those from contacts in *contacts* mode, and sets `\Seen` on the server: no record of its own, so every mail app agrees and mail that arrived after the count stays unread. The answer is the new count; the page sends `convomail:unread-marked`, and an open mailbox page refreshes its rows.
- **Settings:** admin `CONVOMAIL_UNREAD_INDICATOR` (on, also switched on once on upgrade to 1.0.90); user block "Unread emails and Combined Inbox" on `user_accounts.php` (`action=save_unread`), shared with the Combined Inbox choice (6.2d).
- **Contact mark in the list:** `mailbox.php` marks rows whose sender is a known contact or third party (`cm-row-contact`, `fa-address-card` with the name from `ConvomailMatcher::senderName()`); not in Sent and Drafts.


### 6.2d Combined Inbox
- **Choice:** user param `CONVOMAIL_COMBINED_ACCOUNTS` (ids, `none`, unset = own mailboxes), set in the same block of `user_accounts.php` as the unread indicator (`action=save_unread`); who may read what comes from `ConvomailUnread::mailboxes($user, ConvomailCombined::PARAM_ACCOUNTS)`. `available()` (two or more) adds `combined` at the top of the mailbox picker; `mailbox.php` includes `tpl/combined.tpl.php` for `view=combined` (or `accountid=combined`, or no account asked and `CONVOMAIL_LAST_VIEW=combined`).
- **Listing:** `ConvomailCombined::page()`: per mailbox `folderUids('INBOX', search)` (SEARCH ALL, or the cached header/text search), then `envelopes()` of the next `limit` candidates (envelope, flags, structure, threading headers and INTERNALDATE as `arrival`; no text, no snippet). A k-way merge takes, each time, the head of the mailbox whose arrival is newest, so each mailbox's rows are a run in its own order and a page is described by a cursor per mailbox, a position (arrival time, UID): `before=<acc>:<arrival>.<uid>,…` (older: below the oldest row it gave) or `after=` (newer: from just above the newest, merged oldest first then reversed), plus `pos` for the count. A mailbox already found unreachable (folder list failed) is skipped and reported.
- **Cache:** `<documents>/convomail/temp/combined/<user>.json`, a minute, keyed on the mailboxes and the search: UID lists and the envelopes read (600 newest per mailbox). `patchCache()` keeps it in step: `ajax/action.php` (read, unread, flag, unflag; moved, archived and deleted rows removed) and `ConvomailView::render()` (opened = read). `refresh=1` reads the mailboxes again.
- **Page:** rows from `ConvomailView::listRow()` with `data-accountid`, `data-folder` and a mailbox label; contacts, projects (`resolvePage()` per mailbox) and opens per mailbox; automatic filing (6.4) per mailbox, 10 rows per page view in all. The folder column lists each mailbox's Inbox, Archive, Junk and Trash as drop targets (`data-accountid`); the Move menu has a group per mailbox (`<acc>|<folder>`).
- **Script:** rows are keyed `account:uid`; `post()` sends one `ajax/action.php` request per mailbox; moves and drops keep only the rows of the target's mailbox and say how many stayed. The reading pane is that mailbox's own (`ajax/message.php?accountid=`), so Reply and Forward use its account. New-mail checks call `ajax/poll.php?view=combined&since[<acc>]=<uid>` (one `pollFolder('INBOX')` per mailbox; per-mailbox answers, `ok: false` only when all fail); new rows slide in through a `refresh=1` reload of the list. **Mark all as read** POSTs `ajax/combined.php` (`maxuid[<acc>]`, the newest UID shown) → `ConvomailUnread::markAllRead(…, 'all', PARAM_ACCOUNTS)`.
### 6.7 Mailbox actions
POST `ajax/action.php` with `uids[]` and `action`:
- `read`, `unread`, `flag`, `unflag`: `setFlag()`.
- `move` (`dest` must be a listed folder), `archive`, `delete` (to Archive / Trash, created if missing; refused when already there): `moveMessages()`.
- `junk`, `notjunk`: `setJunkKeywords()` first (adds `$Junk` or `$NotJunk`, removes the other; skipped on Gmail, `X-GM-EXT-1`, where the move is the report and keywords would become labels, and where PERMANENTFLAGS has no `\*`; failures ignored), then to the Junk folder (by role, `Junk` created if missing) or `INBOX`; already there, only the keywords change. The buttons and the `!` key show **Spam**, or **Not spam** in the Junk folder (`ConvomailView::isJunkFolder()`); the Combined Inbox clears its cache when an email goes back to an Inbox.
- `log`.

The response is JSON `{ok, removed, message, events}`; the JS updates rows and the pane.

### 6.8 OAuth connect and token use
**Setup (admin, once):** the app (client ID, secret, tenant) is registered in core's Home → Setup → OAuth (`OAUTH_<TYPE>-<name>_ID/_SECRET/_TENANT`). Convomail setup stores which app each provider uses (`CONVOMAIL_OAUTH_GOOGLE_APP`, `CONVOMAIL_OAUTH_MICROSOFT_APP`) and shows the redirect URI, `oauth.php`.

**Connect (owner):**
1. The account form saves `auth_type=oauth` and `oauth_app`, then sends the owner to `oauth.php?action=connect`.
2. `authorizationUrl()` puts `{account, nonce, time}` in the session and redirects to the provider:
   - state `<account id>-<nonce>`, `login_hint`;
   - Google: offline access with a forced consent prompt (for a refresh token), scope `https://mail.google.com/`;
   - Microsoft: `prompt=select_account`, scopes `offline_access`, IMAP.AccessAsUser.All, SMTP.Send.
3. The provider redirects back to `oauth.php?code&state`. `handleCallback()` checks:
   - the nonce (single use, 30 minutes);
   - that the account belongs to the signed-in user.

   It then exchanges the code (`requestAccessToken`) and sets `fk_user` on the token row.

**Use:**
- `ConvomailOAuth::accessToken()` returns the stored access token, refreshing it within 5 minutes of expiry. It keeps the old refresh token when none comes back.
- **IMAP:** the token goes to Horde as `xoauth2_token` (`AUTHENTICATE XOAUTH2`). The same object is also passed as the password, because Horde refuses blank passwords.
- **SMTP:**
  - `ConvomailTransport` refreshes first;
  - it then sets in memory `MAIN_MAIL_SMTPS_AUTH_TYPE_CONVOMAIL=XOAUTH2`, `MAIN_MAIL_SMTPS_OAUTH_SERVICE_CONVOMAIL=<TYPE>-convomail<id>`, and copies of the app's settings under that key;
  - `CMailFile` then reads the token from `llx_oauth_token` itself.
- **Failure:** with no token, or a failed refresh, the mailbox and sending show "Reconnect this account", and nothing is sent or logged.

**Disconnect / delete:** deletes the account's token row, by its service key.

### 6.9 Third party from an email
1. `ConvomailView::render()` takes the correspondent (`correspondent()`: the sender, or the first other recipient of mail the user sent). If that address isn't mapped to a contact or third party, it shows `.cm-unknownline` with:
   - **Add as contact…** / **Add as contact of X**: core `contact/card.php?action=create` prefilled with the name and email. The third party is chosen on core's form, or preset (and the button labelled with it) when `ConvomailMatcher::thirdPartyForDomain()` finds a visible third party using the domain (its email, website or a contact's address; not for free-mail domains). Needs `societe->contact->creer`;
   - **Create third party**: core `societe/card.php?action=create` prefilled by `newThirdPartyUrl()`. Company: the vCard's `ORG` or a signature line with a legal form, else `nameFromDomain()`, and `https://<domain>`. Free mail: that company, else empty (the person's name is rarely the company's). Needs `societe->creer`.
   - The person's name for both buttons: `ConvomailPersonName::find()`. In order: an attached vCard (2.1 to 4.0; `.vcf`, `text/vcard`, `text/x-vcard`, up to 256 kB; used when its `EMAIL` is the person's, or it has none and is the only card), a signature line of the email's own text (`ConvomailRenderer::ownText()`: cut at the quote) written in another script whose transliteration matches the From name or the address (`key()` brings Greeklish spellings together; Greek by its own table, other scripts through intl's `Transliterator` when installed), else `splitName()` of the From header. Arabic, Persian and Hebrew lines are compared by consonants (`consonants()`). Company: the vCard's `ORG`, else `companyFromSignature()` (a line opening or closing with a legal form of `LEGAL_FORMS`). With `CONVOMAIL_NAME_SCRIPT` (`el`, `sr`: `SCRIPTS`, the languages that convert reliably), a name still in Latin letters from the From header is written in that script (`toGreekCapitals()`: no accents; `toSerbianCyrillic()`: letter for letter, names with letters Serbian lacks unchanged). The button's title says the source. The name goes back to `message.php` as `addrfirst` / `addrlast`.
2. Core creates the third party with all its own rules, then redirects to `backtopage` = `message.php?…&newthirdparty=1&addr&addrname`, adding `&socid=<new id>`. Cancel comes back without `socid`. It is a flag rather than an `action`, because core redirects without a token and CSRF level 3 (`MAIN_SECURITY_CSRF_WITH_TOKEN=3`) refuses any GET `action` without one.
3. `message.php` checks access to the third party (`restrictedArea`) and offers adding the person as a contact (`addrfirst` / `addrlast` from the button, else `splitName()`; unless a contact has the address) and logging the email. POST `action=confirm_thirdparty` creates the contact (`Contact::create`) and calls `ConvomailView::logMessage()` with the third party and contact, then returns to the mailbox on that message.

### 6.10 Shared mailboxes and automatic filing
- **Access:** `ConvomailAccount::canRead()` (true when `readAccess()` is non-empty), `readAccess()` returns `'own'` (owner), `'shared'` (access grant), `'all'` (`account->readall`, or `account->admin` before `CONVOMAIL_RIGHTS_SPLIT`), or `'hierarchy'` (`account->readhierarchy`, the account owner is a subordinate). `convomail_log_read()` logs `all` and `hierarchy` reads as a `CONVOMAIL_READ_OTHER` security event (once per session per account). Before that, `convomail_read_reason_page()` asks the reason unless `CONVOMAIL_READ_REASON` is 0 (`convomail_read_reason_asked()`); the event then says no reason was asked. `canSend()` (own, or shared granted with `can_send`; admins need a grant too), `canManage()` (owner of a personal account, or `account->admin`). `fetchAllUsableBy()` gives the mailbox switcher and compose's From list; `convomail_get_usable_account()` falls back to granted shared mailboxes.
- **Dashboard** `accounts.php` (`account->admin`): every account, shared mailbox create/edit (same form as the user tab, `convomail_account_form_fields()`), access grants, automatic filing cells.
- **Automatic filing:** `convomail_filing_cell()` / `convomail_filing_actions()` (`filing_on|filing_off|filing_run`, owner or admin) drive `ConvomailCollector`. Core's cron *Email collector* runs the collectors every 5 minutes; Convomail's cron *ConvomailCronRefreshTokens* (`ConvomailOAuth::refreshTokens()`, every 5 minutes) refreshes OAuth tokens expiring within 15 minutes, because the collector can't. OAuth collectors need `MAIN_IMAP_USE_PHPIMAP=1` (button on the dashboard).

### 6.11 Conversation under a message
0. Only when `convomail_show_conversation()` (the user didn't turn **Show conversation** off: **Hide** in the conversation title, POST `ajax/thread.php` `action=setconversation`, stored as user param `CONVOMAIL_HIDE_CONVERSATION`). Otherwise `render()` prints the slot with a "Conversations are hidden. Show conversation" line (`ConvomailThread::offHtml()`) and `ajax/thread.php` returns nothing without connecting.
1. `ajax/thread.php` (after the message is shown, session released) calls `ConvomailThread::find()` over `ConvomailThread::folders()`: the current folder, Inbox, the account's Sent folder and Archive.
2. Rounds (at most 4, 40 messages): for the messages found last round (first: the open one), `findRelated()` searches each folder for their parents by `Message-ID` (sent before them) and their replies by `In-Reply-To` / `References` (sent after them), with a day of margin on the header dates. Several rounds are needed because Convomail's replies carry only the parent in References. Header text search matches substrings, so only exact links are kept (`answersOneOf()`).
3. `findRelated()` runs one plain `UID SEARCH HEADER … SENTSINCE/SENTBEFORE` per id and header, never an `OR (…)` group: GreenMail stalls on `(HEADER X <id>)` (it reads `id>)` as one word), and Horde ORs a date into an `orSearch()` group instead of ANDing it.
4. `ConvomailThread::html()` lists the messages oldest first (own ones marked, folder chip when not the current folder); the first 3 after the open one load open. A click fetches `ajax/thread.php?body=1` (`bodyHtml()`: Reply / Reply all / Forward to `compose.php` with that message's folder and uid, Open on its own page, recipients, attachments, sandboxed body; never marks read).
5. Cost on 20,000 messages (Dovecot, no full-text index): 0.02–0.05 s once the server has cached the headers; about 16 s the very first time while it indexes them.

### 6.12 From an email into Dolibarr (the "From this email" panel)
- **`ConvomailTargets`** — record types (from Document Browser's table, extended with tickets): per type the class, module, `canWrite()` (each Documents tab's `$permissiontoadd`), `fetchWritable()` (that right + `restrictedArea()` with the tab's own arguments; `dol_check_secure_access_document()` has no write branch for tickets or supplier proposals), `uploadDir()` (as each tab builds it: supplier invoice = `get_exdir(id,2)` + ref, contact = `societe/contact/<id>`), `fetchVisible()` (no write right: a third party or project chosen for a new record), `search()` (the pickers: LIKE on a few columns per type, then each candidate through `fetchWritable()` / `fetchVisible()`), `matches()` (suggestions: documents whose ref / ref_client / ref_supplier is a word of the subject with a digit, then the sender's latest documents), `cardUrl()`, `fromTrackid()`, and `eventType()` / `fromEventType()` for `llx_actioncomm.elementtype` (ActionComm stores facture/commande/contrat as invoice/order/contract).
- **`ConvomailFiler`** — `stage()` keeps only part ids `ConvomailRenderer::attachments()` lists, caps sizes (`CONVOMAIL_FILE_MAX_SIZE` MB per file, 3× in total; structure size before fetching, decoded size after), cleans names, refuses executables/scripts/svg (`MAIN_FILE_EXTENSION_UPLOAD_RESTRICTION` or `getExecutableContent()`), runs `dolCheckVirus()` with the target name (PDF JavaScript check). `fileOnRecord()` / `fileInEcm()` use `dol_move(…, overwrite 0, …, index 1, src_object_type/id)` with `name-2.ext` on clashes and a realpath check; ECM recounts the folder. `ConvomailView::logMessage()` uses it too for the agenda copy.
- **`ConvomailCreator`** — `types()` (setup constant, menu `group` customer/supplier/other, third-party `role`), `groups()`, `available()` (setting on, module, right, internal user), `defaults()` (sender → contact/third party, kept only when it has the kind's role: `hasRole()` supplier = `fournisseur=1`, customer = `client` 1/2/3; project from the resolver; invoice/PO numbers from the subject), `fromPost()` (the panel's few fields, typed and bounded; `<input type="date">` as Y-m-d; ticket codes from the dictionaries' defaults), `duplicates()` (links to the records found) (block: same supplier + `ref_supplier`, ticket/project with this `email_msgid`; warn: same supplier amount ±7 days, the PDF's MD5 in `ecm_files.label` on a supplier invoice, same customer + `ref_client`), `create()` in a transaction. Proposal: validity `PROPALE_VALIDITY_DURATION`, customer terms, contact CUSTOMER. Customer invoice: standard, today, customer terms, contact BILLING (its switch on by default since 0.13.1, like the others). Supplier quote: `SupplierProposal` with the supplier's terms. Ticket: `getDefaultRef()`, `email_msgid`, `origin_*`, `notify_tiers_at_create` (internal notices stay). Project: ref from `PROJECT_ADDON`, `email_msgid`, `PROJECTLEADER` = the user.
- **Linking** — `ConvomailLogger::logReceived()` takes `origin`/`originid`; `linkEvent()` links an already logged event in SQL only when it has no other link (one link per event), or moves it (`$replace`, the user asked: the third party follows) and fills an empty project. **Link to record** (`ConvomailRecord::link()`, `linkTypes()` = documents): not logged → `logMessage()` on the record; logged → `linkEvent()`, a move only with `relink` and when the user owns the event or has `agenda->allactions->create`; `fileit` files the attachments too (`fetchWritable()`). The pane's logged line shows the event's record (`ConvomailView::eventRecordLink()`), if the user may open it. `buildTrackId()` puts a ticket before its project.
- **`ConvomailRecord`** — one message's panel: `open()` reads it (not marked read), `panel($type)` renders the file or create panel (defaults, the email blocks — a ticket/project with its Message-ID, or its event already linking that kind of record — and the duplicate warnings, shown before anything is typed), `create()` / `file()` do it and answer for JSON. Third party and project ids come from the browser and go through `fetchVisible()`.
- **Menu** — `ConvomailView::createMenu()`: the available kinds by group, the sender's side first (a known supplier that is not a customer: Supplier first). A panel's kind switch (`data-cm-kind`) reloads it as another kind of its group with `carry_socid` / `carry_ref` (checked again: role and visibility).
- **Flow** — the reading pane's File button and menu items (`data-cm-record`) fetch the panel (`ajax/record.php` GET `action=panel`, token) into `.cm-recordpanel` under them, in the mailbox pane and the full-page view. Submitting POSTs it: create answers the card's URL (the browser goes there; the result is a flash message on the card), or errors / warnings shown in the panel (warnings turn the button into "anyway", which any change resets); file answers a message, then the message is shown again. The panel uses native inputs only (scripts in HTML put in the page by script don't run): pickers search `ajax/records.php`.

### 6.13 Reading supplier invoices (off by default)
- **A component of its own, kept apart so it can leave.** `ConvomailEInvoice` (CII / UBL XML: DOCTYPE refused, `LIBXML_NONET` only, 2 MB), `ConvomailPdfEmbedded` (smalot/pdfparser: the `Filespec` named `factur-x.xml`, `zugferd-invoice.xml` or `xrechnung.xml`, and PDF text; 10 MB, memory and time budget, decode limit, encrypted PDFs skipped), `ConvomailInvoiceAi` (prompt and answer check for a later AI step; does not call the AI) and `ConvomailInvoiceReader` (tries an XML attachment, then XML embedded in a PDF, else returns the PDF text), with `langs/en_US/invoicereader.lang`. They include each other with `__DIR__`, find `vendor/` and their lang file relative to their own folder, return hints and problem codes (`{code, args}`, args never text from the document), and use Dolibarr core only. Nothing in them knows Convomail, so they can move to their own module or to core unchanged but for the class prefix.
- **One seam.** `ConvomailInvoiceFill` is the only Convomail class that loads the component: `enabled()`, `isCandidate()` (an XML or PDF attachment up to 10 MB), `fill()` (hints → the panel's values, the fields' sources for the badges, notes). `ConvomailRecord` includes it only when `CONVOMAIL_INVOICE_READ` is on, and calls `fill()` only for `readinvoice=1`.
- **Third party field.** A chosen third party (pre-selected, filled or picked) shows as Dolibarr's own link (`ConvomailTargets::nomUrl()`: `getNomUrl(1)`, opening in a new tab) with a pen to pick another, in every Create panel; the search results carry that link (`html`) for the script.
- **Flow.** Setting on: the supplier invoice panel shows **Fill from the invoice** when the email has a candidate attachment. The button reloads the panel (`action=panel&readinvoice=1`, with `carry_socid` and `carry_ref`), and the server reads the attachments (`ConvomailRecord::partData()`, fetched once per request and shared with the duplicate MD5s). Filled: supplier number, invoice date, due date, and one amount line per VAT rate (`nblines`, `amount_N`, `vat_N`; up to 10), each with a badge naming the source (Factur-X, ZUGFeRD, XRechnung, e-invoice). While the server reads (the AI can take up to a minute), the panel stays on screen, dimmed and locked except its close button, the clicked button disabled under a status line with a spinner and the seconds elapsed (`startBusy()` in `js/convomail.js`, texts in `data-cm-busy`); a failed request unlocks it as it was, with the error in that line. Setting off: the button is absent and `readinvoice=1` is ignored; the panel is as before.
- **Rules.** The supplier pre-selected from the sender stays, with a warning when its `tva_intra` differs from the invoice's VAT number (an info note when it has none). With none, the supplier whose `tva_intra` (spaces, dots, dashes ignored) is the invoice's VAT number is selected when there is exactly one the user may see (`fetchVisible()`), with a *VAT number* badge, and a warning when no sender address, or its domain, is the third party's or one of its contacts' (a forged invoice using a real supplier's number); several matches, or a match that is not a supplier, only give a note. A credit note (type code 381/396 or UBL `CreditNote`) fills nothing. Amounts are filled only in the company currency. VAT rates are checked against the seller's country when the e-invoice gives it (else the company's), amounts for net × rate ≈ VAT and lines ≈ totals; failed checks are warnings. Bank details are never read.
- **Read with AI** (`CONVOMAIL_INVOICE_AI`, off; needs `CONVOMAIL_INVOICE_READ` and core's AI module). With it on, *Fill from the invoice* also extracts the PDF text (3 pages, 20,000 characters); when there is no e-invoice data but there is text, the panel offers **Read with AI** (`readinvoice=2`). `ConvomailInvoiceReader::readWithAi()`: `ConvomailInvoiceAi::scrub()` removes IBANs (15+ characters, so VAT numbers stay), BICs, labelled account and phone numbers and emails; core's `PrivacyGuard` masks the text too only when the admin turned on `AI_PRIVACY_REDACTION`, as core's assistant does (24.0's also masks amounts and the invoice number, so little gets filled; 25's keeps them, and its placeholders carry a salt, `[[REF_1a2b3]]`, which `MASK_TOKEN` matches); `prompt()`; `Ai::generateContent($prompt, 'auto', 'docparsing')`, the feature code of core's own document import (from 25: its own model setting `AI_API_<SERVICE>_MODEL_DOCPARSING`, a JSON-only system prompt, the providers' JSON mode, a 60-second timeout; before 25 a plain text request); the answer's values unmasked one by one (unmasking the raw JSON can put a newline inside a string); `validate()` against the company's country. Core's errors (an array; `getAIErrorMessage()` words them from 25, timeouts included) are shown in the panel; an error text with HTTP 200 ends as "could not read". From 25, each request goes to core's AI request log through `ai_log_request()` when the admin turned on `AI_LOG_REQUESTS` (tool `invoice_reader`, the scrubbed prompt and the answer). Fields get an **AI** badge and a check-every-field warning. Successful readings (checked values only) are kept a week in `<documents>/convomail/temp/aiinvoice/<sha256 of entity, country, text>.json`, so reopening the panel does not pay again. With core's `AI_DEBUG` on, core writes every request, invoice text included, to `dolibarr_ai.log` (from 25 it appends instead of overwriting).
- **Dolibarr 25's AI work, and where this sits.** Core 25 has its own supplier invoice import from a file (`core/upload_page.php`, *Direct import*: `dolDocToText()` with `pdftotext`, `docparsing`, its own broad JSON schema read by `Ai::decodeJsonIntoArray()`, no PrivacyGuard, no value checks). Convomail's reading stays separate because it starts from an email, reads e-invoice data without any AI first, and checks every value; it follows core's conventions (feature code, error wording, request log, redaction switch) so that it can be handed to core later. Core 25's AI assistant can also take tools from modules (`addMcpTools` hook, context `aimcp`, and `addMcpApiBridgeEnrichments` for a module's API endpoints): Convomail registers read-only mailbox tools through `addMcpTools` (MVP, [MCP.md](MCP.md)); the API bridge enrichments are not used yet.
- **Tests.** `dev/invoices/` (CLI checks of the component, fixtures made with core TCPDF, hostile files; seed emails and suppliers for the panel; `mock_ai.php` and `ai_setup.php` for the AI step without a real provider).

### 6.14 Context panel (off by default)
Spec, decisions and tests: [CONTEXT-PANEL.md](CONTEXT-PANEL.md).
1. `ConvomailView::render()` wraps the message in `.cm-split` and adds `contextSlot()`: a resize handle and an empty `aside.cm-context` with `data-url` (`ajax/context.php` + the message's account, folder, uid) and `data-token`. It does this only when `convomail_context_available()` (setup switch `CONVOMAIL_CONTEXT_PANEL`), the user is internal and the item is a mail. It is closed unless `convomail_context_panel($user)`: user param `on`/`off`, else `CONVOMAIL_CONTEXT_PANEL_DEFAULT`.
2. `js/convomail.js` `loadContext()` fetches the fragment once per message, only while the panel shows. Under 1200 px the panel never takes space: the toolbar button lays it over the message (`cm-context-forced`), for that message only. On a wide screen the toolbar button and × toggle `cm-context-closed` and POST `action=setpanel`. The width is `localStorage` `convomail.layout.ctx`.
3. `ajax/context.php` gets the usable account, releases the session, then reads only the envelope and threading headers (`envelopes()`, as the Combined Inbox; not marked read again). It then calls `ConvomailContext::collect()`:
   - **Conversation documents** come from four signals: tracking ids (`…-dolibarr-pro12@…`) in the email's Message-ID, In-Reply-To and References, extended up the thread through `llx_convomail_message.in_reply_to` (10 levels, 50 ids); agenda events of any code with one of those `email_msgid`; refs in the subject (`ConvomailTargets::matches()`); and one hop of `llx_element_element`.
   - **Third party and project**: the resolver's, then the correspondent's, then the documents', then the sender's domain.
   - **Open documents**: per `openRules()`, in two `UNION ALL` queries.
4. `hookCards()` runs hook `convomailContextPanel` (context `convomailcontext`, parameters `msgid, socid, contactid, projectid, records`); modules print cards into `resPrint`.

### 6.15 Send later, Undo send, checks before sending
1. **Checks and Undo** are the compose script's (`js/convomail-compose.js`), set up on `#cm-sendchecks` (`CONVOMAIL_CHECK_ATTACHMENT`, missing = on; `CONVOMAIL_VISIBLE_RECIPIENTS`, missing = 10; `CONVOMAIL_UNDO_SEND`, missing = 5 seconds). On submit by Send or Schedule: an attachment word in the typed text (`splitBody()`: not the signature or quote) with no upload, Dolibarr file, ticked original attachment or main document; more addresses in To, Cc and the user fields than the limit. Each asks in a jQuery UI dialog (Send anyway / Go back). Then Send waits `undo` seconds (Undo, Send now; `beforeunload` asks meanwhile) and posts with `requestSubmit()`, after the submit event (a submit asked for during one is ignored). Core's double-submit guard skips the prevented submit.
2. **Send later**: offered only while `ConvomailScheduler::jobState()` is ok: the Scheduled jobs module is on, the job *ConvomailCronSendScheduled* is enabled, and it ran (or was created) within its interval plus `LATE_SECONDS` (1 hour). Otherwise compose prints neither the menu item nor the panel, refuses a posted `sendlater` with the reason (form kept), and the setup page shows the reason. `compose.php` with `sendlater` and `sendat` (`YYYY-MM-DDTHH:MM`, user time zone, 1 minute to a year ahead) validates as a send, saves the draft as Save draft does (Document Browser files attached, not linked), then `ConvomailScheduler::schedule()` with the draft's UID and Message-ID, and goes back to `backtopage`. Saving, sending or scheduling from a form whose draft was scheduled cancels that schedule; opening a scheduled draft in compose cancels it too, with a notice. Both only for the current user's rows (`fk_user`), and on send only for the draft target `convomail_draft_target()` accepted: account, folder and UID come from the form.
3. The scheduled job *ConvomailCronSendScheduled* (`ConvomailScheduler::runDue()`, every 5 minutes; see [SEND-LATER.md](SEND-LATER.md) and UPSTREAM item 23) works on its own entity's rows only. It first marks rows left sending more than 15 minutes failed with *ConvomailScheduledInterrupted* (never sent again: the mail server may already have taken them). Then it takes up to 20 due rows, each with `UPDATE … status = 2 WHERE status = 0` so two runs never send one twice. `sendOne()` loads the user (active, `message->send`, `canSend()` on the account), fetches the draft and checks its Message-ID, rebuilds it as compose's draft mode does (`cleanBody(false, true, true)`, attachments and images too large to embed through `convomail_virus_free()`, context of the `X-Convomail-Draft` header), sends with `ConvomailTransport::send()` as that user, `logSent()`, deletes the draft. A failure sets `error` and `notified = 0`; the run then returns -1 with `$this->error` set, so core's Scheduled jobs list shows it.
4. `user_accounts.php` lists the user's own waiting and failed rows (`listForUser()`) with Open (compose in draft mode) and Cancel / Remove (`action=cancel_scheduled`, POST, own rows only). Waiting rows past their time by more than the interval plus an hour show **Late** (`isLate()`); while `jobState()` is not ok, a warning says why waiting emails won't go. `convomail_scheduled_notices()` (mailbox, Combined Inbox, compose; before `llxHeader()`) shows each failed row once (`takeUnnotified()` sets `notified = 1`).

## 7. Pages and endpoints

| Path | Method | Parameters | Access | Output |
|---|---|---|---|---|
| `mailbox.php` | GET | `accountid, folder, role, search, searchbody, page, limit, refresh, uid, showimages`; Combined Inbox: `view=combined, before, after, pos, search, searchbody, refresh, openaccount, uid, showimages` | `account->read`; account usable by user (Combined Inbox: the user's chosen mailboxes, each usable) | Page |
| `message.php` | GET / POST | `accountid, folder, uid, showimages, action=log\|confirm_log\|confirm_thirdparty, newthirdparty, socid, projectid, contactids[], copyfiles, addr, addrname, addcontact, firstname, lastname, logit` | same | Page |
| `compose.php` | GET / POST | `socid, contactid, projectid, origin, originid, replyto, accountid, folder, uid, mode, backtopage` (Cancel and a sent email go back there; a path of this site only. Without it, read once when the form opens: the page of this site it was opened from (`HTTP_REFERER`, same-origin policy; not a page opened with an `action` parameter, which Cancel would run again), else what the page was opened with (the project's Emails tab, the third party's card, the event), else the mailbox; a third party picked later, by the form or the user, never decides. Cancel of a reply goes back to the message); POST `action=send` (with `sendlater` and `sendat`: Send later, 6.15), `sendto, sendtocc, sendtobcc, subject, message, attachments[], fwdparts[], dbfile[], read_receipt, track_opens` | `message->send`; own account | Page |
| `attachment.php` | GET | `accountid, folder, uid, part, inline` | `account->read`; usable account | File (`nosniff`, sandbox CSP; inline only for png/jpeg/gif/webp) |
| `project_emails.php` | GET | `id` | project read + private-project check + agenda read | Page |
| `accounts.php` | GET / POST | `accountid, action=create\|add\|edit\|update\|delete\|confirm_delete\|test\|detectsent\|grant\|revoke\|filing_on\|filing_off\|filing_run\|phpimap_on, userid, cansend, backtocard` | `account->admin` (`phpimap_on`: `$user->admin`) | Page |
| `oauth.php` | GET / POST | `action=connect&accountid&token` (GET); provider callback `code, state` or `error, error_description`; `action=disconnect&accountid` (POST) | connect: account owner; disconnect: owner or `account->admin` | Redirect |
| `user_accounts.php` | GET / POST | `id` (user), `accountid, action=create\|add\|edit\|update\|delete\|confirm_delete\|test\|detectsent\|filing_on\|filing_off\|filing_run` | own (`account->read`) or any (`account->admin`) | Page |
| `admin/setup.php` | GET / POST | `action=update, CONVOMAIL_ALLOWED_HOSTS` | admin | Page |
| `ajax/message.php` | GET | `accountid, folder, uid, showimages` | `account->read`; usable account | HTML fragment |
| `ajax/record.php` | GET (token) / POST (token) | `accountid, folder, uid`; GET `action=panel, type=file\|link\|<Create kind>`; POST `action=link`, `target` (as file), `relink, fileit`; POST `action=create, type`, `parts[]`, panel fields (`socid, contactid, projectid, subject, date, ref_supplier, amount, vat, ref_client, notify, acceptwarnings`) or `action=file`, `parts[]`, `target` (`s<type><id>` + hidden type/id, `other` + `othertype`/`otherid`, `ecm` + `ecmdir`), `logit` | `account->read`; usable account; internal user; the tool's setup switch; create: `ConvomailCreator::available()`; file: `ConvomailTargets::fetchWritable()` / `ecm->upload` | HTML fragment / JSON |
| `ajax/records.php` | GET (token) | `q, types, role=supplier\|customer, write` | `account->read`; internal user; each result through `fetchWritable()` / `fetchVisible()` | JSON |
| `ajax/folder.php` | POST | `token, accountid, action=create\|rename\|move\|delete, name, newname, parent` (create in a folder; move into a folder, '' = top level, refused into itself or its subfolders) | `account->read`; usable account; `canManage()`. Never Inbox / role folders / the account's Sent folder; delete only empty without subfolders | JSON |
| `ajax/thread.php` | GET | `accountid, folder, uid`; `body=1, showimages` for one message | `account->read`; usable account | HTML fragment |
| `ajax/context.php` | GET / POST (token) | GET `accountid, folder, uid`; POST `action=setpanel, show=on\|off` | `account->read`; internal user; `CONVOMAIL_CONTEXT_PANEL`; GET: usable account, each record through `fetchVisible()` | HTML fragment / JSON `{ok}` |
| `ajax/action.php` | POST + token | `accountid, folder, uids[], action, dest, projectid, socid, contactids` | `account->read`; usable account | JSON |
| `ajax/template.php` | GET | `id, socid, contactid, projectid` | `message->send`; template public or own | JSON `{subject, body}` |
| `ajax/projectcontacts.php` | GET | `id` | `message->send` + project read + private-project check | JSON list |
| `ajax/thirdpartycontacts.php` | GET | `socid` | `message->send` + `ConvomailTargets::fetchVisible('societe')` (module right, sales representative restriction, external users); contacts need `societe->contact->lire` | JSON list |
| `ajax/addresses.php` | GET | `term` (2+ chars), or `only=user` (employees, empty term allowed) | `message->send`; contacts need `societe->contact->lire`, third parties `societe->lire`, both limited like core lists (`societe_commerciaux` without `client->voir`, private contacts, external users to their company); users need `user->user->lire` (or `MAIN_MAIL_ENABLED_USER_DEST_SELECT` with `only=user`, as core's mail form); recent = the user's own email events, minus their own addresses | JSON list, up to 15 (`only=user`: 50, then a `{kind: more}` entry) |
| `ajax/debug.php` | GET | `mode` | admin + `CONVOMAIL_DEBUG_MODE` | Text |
| `ajax/combined.php` | POST + token | `action=markread, maxuid[<account>]` | `account->read`; internal user; the user's Combined Inbox mailboxes | JSON `{ok, marked, errors, message}` |
| `public/open.php` | GET | `k, entity` | none (public) | 1×1 GIF |

The AJAX files define `NOTOKENRENEWAL`, so the page's CSRF token stays valid for many calls. Core's `main.inc.php` refuses POSTs without a valid token.

## 8. Registration: rights, menus, tabs, hooks, settings

- **Schema version:** `CONVOMAIL_DB_VERSION` (entity 0) records the version the tables are at. `modConvomail::upgradeSchema()` runs `sql/` (create missing tables and keys, then `update_*.sql`; changes already applied are skipped) on activation. `ConvomailAccount::checkSchema()`, run once per request from the account constructor, calls it when the files are newer, so deploying files without disable/enable is safe.
- **Module:** ID `194282` (reserved range 194281–194309), family crm. Depends on `modSociete`, `modAgenda`, `modFckeditor`. PHP ≥ 8.1, Dolibarr ≥ 20 (tested on 23.0).
- **Rights:**

  | Id | Code | Meaning |
  |---|---|---|
  | 19428201 | `account->read` | Use and manage own mail accounts; see the Mailbox |
  | 19428202 | `message->send` | Send from Dolibarr |
  | 19428203 | `account->admin` | Manage every user's accounts (create, edit, delete, test, shared mailbox access, automatic filing); implies `readall` until `CONVOMAIL_RIGHTS_SPLIT` is set (1.4.0 migration) |
  | 19428204 | `account->readall` | Read the mailboxes of all users (1.4.0); each read is logged as a `CONVOMAIL_READ_OTHER` security event, once per session per account |
  | 19428205 | `account->readhierarchy` | Read the mailboxes of the user's direct and indirect subordinates (1.4.0); same logging |

- **Menus:** top `Mailbox` (`mainmenu=convomail`, position 87, after Agenda), with left entries Inbox, Sent, Compose email and My mail accounts (`user_accounts.php?id=__USER_ID__`). Also "Compose email" under Agenda. The tab shows to everyone with `account->read`: a per-user "has an account" condition is not possible in core (UPSTREAM item 9).
- **Tabs:**
  - `user:+convomail` (Mail accounts, badge `ConvomailAccount::countForUser`);
  - `project:+convomail_emails` (Emails, badge `ConvomailMessage::countForProject`);
  - `email_admin:+convomail`, shown only with the [core patch](../patches/README.md).
- **Hook contexts:** `elementproperties`, `thirdpartycard`, `contactcard`, `projectcard`, `actioncard`, `usercard`, `toprightmenu`, `aimcp` (`addMcpTools`: the MCP tools of [MCP.md](MCP.md), `ConvomailMcpTools`), `composeemail` (compose page), `convomailmessage` (message page; 1.4.0), `convomailcontext` (context panel, hook `convomailContextPanel`; 6.14).
- **Settings** (`llx_const`):

  | Name | Default | Effect |
  |---|---|---|
  | `CONVOMAIL_ALLOWED_HOSTS` | empty | Host allowlist (lines, `*` wildcard). Empty = any public host, private/loopback/reserved refused |
  | `CONVOMAIL_ALLOW_SELF_SIGNED` | 0 | Accept self-signed SMTP certificates |
  | `CONVOMAIL_AUTOFILE_REPLIES` | 1 (created on activation) | Automatic filing (6.4) |
  | `CONVOMAIL_PAGE_SIZE` | 25 (unset) | Default messages per mailbox page (10, 25, 50, 100) |
  | `CONVOMAIL_UNREAD_INDICATOR` | 1 (created on activation, and on upgrade to 1.0.90) | Unread emails indicator in the top bar (6.2c) |
  | `CONVOMAIL_POLL_INTERVAL` | 60 (unset) | Seconds between new-mail checks of the mailbox page (0, 30, 60, 120, 300; 0 = off) |
  | `CONVOMAIL_ADD_SIGNATURE` | 1 (created on activation) | Insert signature in compose |
  | `CONVOMAIL_READ_REASON` | 1 (created on activation and on upgrade; off is stored as 0, a missing constant means on) | Ask a reason before opening another user's mailbox through a read-all or read-subordinates right |
  | `CONVOMAIL_USERS_AS_ATTENDEES` | 0 (unset) | Users in To user(s) / Copy to user(s) are assigned to the email's event (6.1) |
  | `CONVOMAIL_MAILTO_LINKS` | 0 (unset) | Email links (`mailto:`) of Dolibarr's pages open compose (`js/convomail-mailto.js`, loaded by `printTopRightMenu` for users with `message->send`; `compose.php?mailto=`); a modifier key keeps the mail app, and the compose page itself is left alone |
  | `CONVOMAIL_UNDO_SEND` | 5 (unset) | Seconds Send waits with Undo (0, 5, 10, 20, 30; 0 sends at once) |
  | `CONVOMAIL_CHECK_ATTACHMENT` | 1 | Ask before sending when the text mentions an attachment and none is attached (0 stored when off) |
  | `CONVOMAIL_VISIBLE_RECIPIENTS` | 10 (unset) | Ask before sending when To and Cc hold more addresses (0, 5, 10, 20, 50; 0 never) |
  | `CONVOMAIL_NAME_SCRIPT` | '' | Write a Latin name of a new contact in Greek capitals (`el`) or Serbian Cyrillic (`sr`) |
  | `CONVOMAIL_READ_RECEIPT_DEFAULT` | 0 | Read receipt box ticked by default |
  | `CONVOMAIL_OPEN_TRACKING` | 0 | Open tracking available |
  | `CONVOMAIL_OPEN_IGNORE_IPS` | empty | *Your networks*: addresses and ranges whose image loads are the team's (6.6) |
  | `CONVOMAIL_OAUTH_GOOGLE_APP`, `CONVOMAIL_OAUTH_MICROSOFT_APP` | empty | Core OAuth app used for each provider; empty = provider not offered |
  | `CONVOMAIL_INVOICE_READ` | 0 (unset) | **Fill from the invoice** on the supplier invoice panel (6.13) |
  | `CONVOMAIL_INVOICE_AI` | 0 (unset) | **Read with AI** for invoice PDFs without e-invoice data, through core's AI module (6.13) |
  | `CONVOMAIL_CONTEXT_PANEL` | 0 (unset) | Context panel offered to users (6.14) |
  | `CONVOMAIL_CONTEXT_PANEL_DEFAULT` | 0 (unset) | Context panel shown to users who never chose |
  | `CONVOMAIL_CONTEXT_AMOUNTS` | 1 (created on activation and on upgrade; off is stored as 0) | Amounts on the context panel's cards |
  | `CONVOMAIL_CONTEXT_SECTIONS` | empty = all | Context panel sections: `conversation, thirdparty, contact, project, open`; `none` = all unticked |
  | `CONVOMAIL_CONTEXT_OPEN_LIMIT` | 3 (unset) | Open documents per type in the context panel (0–10) |
  | `CONVOMAIL_DEBUG_MODE` | 0 | Enables `ajax/debug.php`, and records an IMAP protocol trace per user in `<documents>/convomail/temp/imap-trace-<user id>.log` (`?mode=imaptrace`) |
  | `CONVOMAIL_RIGHTS_SPLIT` | 0 | Set to 1 by `migrateReadRights()` (1.4.0) once the read-all right has been distributed to users who had the admin right; before this flag is set, `account->admin` still implies `readall` |
  | `CONVOMAIL_ACTIVATED_AC_EMAIL` | 0 | Set to 1 by `init()` when Convomail activates the AC_EMAIL event type (which is inactive by default in core); `remove()` deactivates it only when this is set |

- **In-memory only, during one send:** `MAIN_MAIL_SENDMODE_CONVOMAIL`, `MAIN_MAIL_SMTP_SERVER_CONVOMAIL`, `_PORT_`, `MAIN_MAIL_SMTPS_ID_`, `_PW_`, `_AUTH_TYPE_`, `MAIN_MAIL_EMAIL_TLS_`, `_STARTTLS_`, `MAIN_MAIL_EMAIL_SMTP_ALLOW_SELF_SIGNED_CONVOMAIL`, `MAIN_MAIL_ADD_INLINE_IMAGES_IF_DATA`. For OAuth accounts also `MAIN_MAIL_SMTPS_OAUTH_SERVICE_CONVOMAIL` and `OAUTH_<TYPE>-convomail<id>_ID/_SECRET/_TENANT/_SCOPE/_URLCALLBACK`. They are never written to `llx_const`.
- **User params:** `CONVOMAIL_UNREAD_MODE`, `CONVOMAIL_UNREAD_ACCOUNTS`, `CONVOMAIL_UNREAD_PREVIEW` (6.2c), `CONVOMAIL_COMBINED_ACCOUNTS`, `CONVOMAIL_LAST_VIEW` (`combined` while the user is in the Combined Inbox; 6.2d), `CONVOMAIL_LAST_ACCOUNT`, `CONVOMAIL_LAST_FOLDER`, `CONVOMAIL_PAGE_SIZE` (overrides the setup default), `CONVOMAIL_HIDE_CONVERSATION` (1 = the user turned **Show conversation** off; unset = on), `CONVOMAIL_CONTEXT_PANEL` (`on` / `off`; unset = the setup default; 6.14).
- **Session:** `convomail_folders_<accountid>` (folder list, 5 minutes), cleared on account changes and when Archive / Trash are created.

- In a phone app's web view (`convomail_in_app()`: core's `dol_use_jmobile`, sent by DoliDroid) the `.cm-app` gets `.cm-inapp`. Rows and folders are printed `draggable="false"`, with `touch-action: pan-x pan-y`. Under 768 px the mailbox is a flex column as high as the screen below the page header (`--cm-apph`, set by `js/convomail.js` on load, resize and rotation, minus what the page adds below), and `.cm-rows` scrolls inside it: DoliDroid's web view (in a pull-to-refresh layout) scrolled the list in the wider layout but not the page in portrait. While the list is scrolled, the page is kept 1 px down (the page is 1 px taller than the screen): DoliDroid's pull-to-refresh only takes a pull down when the page is at its top, so it leaves it to the list; back at the list's top the page returns to 0 and a pull down reloads (UPSTREAM item 22).

## 9. Security model

- **Ownership:** every page and endpoint that touches a mailbox goes through `convomail_get_usable_account()`. It requires an enabled account owned by the user, or `account->admin`. Compose and reply additionally require the user's *own* account.
- **CSRF:** core's token check on every POST, including `ajax/action.php`. State-changing GET links carry `token=`.
- **Incoming HTML:**
  1. HTMLPurifier strips scripts, forms, frames, event handlers and `javascript:` URLs; external resources are removed unless "Show images". `CSS.AllowTricky` is on, so `display`, `visibility` and `overflow` survive (newsletters hide their preview text with them); positioning (`position`, `top`, `z-index`...) is still removed;
  2. the result is shown in `<iframe sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox">`, with no `allow-scripts`;
  3. a CSP inside the frame allows only inline styles and images from `data:` and this Dolibarr (plus https/http when images are allowed).
- **Attachments:** always `Content-Disposition: attachment`, except raster images requested inline; `X-Content-Type-Options: nosniff`; `Content-Security-Policy: default-src 'none'; sandbox`. Part ids are validated (`^[0-9]+(\.[0-9]+)*$`).
- **Outgoing HTML:** rich editor → `restricthtml`; plain textarea → `htmlspecialchars`. HTML prefilled into the editor (quoted mailbox messages, quoted agenda events, templates) is purified first; otherwise core's injection filter refuses the send.
- **SSRF:** `checkHostAllowed()` on save and before every send, so a user can't point the server at internal hosts.
- **Secrets:** passwords are encrypted with `dolEncrypt()`, OAuth tokens by `DoliStorage` (also `dolEncrypt()`). SMTP settings live in memory only for one send. `ajax/debug.php` takes no SQL from the request (the free query mode lives only on the `debug-tools` branch), prints only a token's expiry, and the IMAP trace passes through `ConvomailTraceMaskFilter`, which replaces XOAUTH2 credentials with `[TOKEN]` (Horde masks only passwords).
- **OAuth:** the consent state is a random nonce in the session, single use, checked with `hash_equals()`, and tied to an account the signed-in user owns. Only the owner can connect an account.
- **Public endpoint:** `public/open.php` accepts only 32-hex keys, does nothing when tracking is off, and always returns the same GIF (no oracle). The request's address and user agent are compared to tell the team's loads apart and never stored; the session check reads the session read-only and sends no cookie.

## 10. External code

| Code | Where | Why |
|---|---|---|
| `bytestream/horde-imap-client` 2.34 (+ Horde Mime, Mail, Util…), LGPL-2.1 | `module/vendor` | IMAP, MIME structure, charset conversion |
| `ezyang/htmlpurifier` 4.19, LGPL-2.1-or-later | `module/vendor` | Cleaning incoming HTML |
| `smalot/pdfparser` 2.13.1 (+ symfony/polyfill-mbstring), LGPL-3.0 | `module/vendor` | Reading PDFs for invoice data (6.13), loaded only when an invoice is read |
| Core `CMailFile` + bundled Swift Mailer | Dolibarr | Sending, Message-ID, inline images, read receipt header |
| Core FCKeditor module (CKEditor 4) | Dolibarr | Rich-text compose |
| Core Email Collector | Dolibarr (optional) | Uses the same trackid scheme; can file replies automatically on the server side |

## 11. Known limits

- **IMAP only.** Sign-in is by password, or OAuth with Google or Microsoft 365. OAuth was tested against a local Dovecot with a token check, not yet against Google or Microsoft themselves. Other OAuth providers aren't offered.
- **No sync of its own.** Replies are filed when a mailbox page lists them, or in the background through core's Email Collector (*Log replies automatically*, 6.10). An open mailbox page checks for new mail by polling (6.2b), not by IMAP IDLE or server push: that would hold a PHP worker and an IMAP connection per open page.
- **No local copy of the mailbox.** Every page talks to IMAP (about 2–4 round trips per list page), and search is the server's. The default header search took 0.1–0.3 s on 20,000 messages (Dovecot without full-text index); a search in the message text about 4 s there, and much more on a remote server with large messages.
- **Session lock:** mailbox, message, reading pane and attachment requests call `convomail_release_session()` before talking to the mail server, so a slow server never blocks the user's other Dolibarr pages. Session writes after that point are not saved; pending notices are moved out first so they show once.
- **Drafts aren't saved**, and nothing is permanently deleted (emptying Trash is left to the mail client).
- **Tested** on Dolibarr 23.0 with PHP 8.2 and GreenMail, on Dolibarr 20.0 (install, mailbox, compose, File / Create panels) with `dev/compat/`, and by the owner on a Dolibarr 24 test instance. Not yet tested on real Gmail / Microsoft 365, Dolibarr 21 or 22, or the dark theme.
- **Older Dolibarr:** core functions newer than 20 are used only behind `function_exists()`: `getExecutableContent()` (22; `ConvomailFiler::executableExtensions()` has a copy of its list) and `getListForAIRephraseStyle()` / `getListForAISummarize()` (22; no AI writing tools before). Dolibarr 20's notices show HTML as text, so `notify()` in `js/convomail.js` shows plain text.
- **Test-server quirks:** GreenMail omits In-Reply-To from ENVELOPE, returns nothing for partial fetches, doesn't search Latin-1 bodies, refuses grouped search criteria, and matches FROM / TO / CC against whole addresses only (so "dana" finds nothing there; real servers match any part). The client works around the first two and the grouping.
