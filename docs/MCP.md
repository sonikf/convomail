# Convomail MCP tools

Spec for exposing Convomail to AI assistants (Claude, the Dolibarr assistant, any MCP client) through the MCP server of Dolibarr's AI module. Status: **experimental MVP** (1.5.0; stable target Dolibarr v26).

**Experimental.** Core's MCP side is still moving (tool contract, categories, privacy rules), so these tools stay out of production installs until Dolibarr v26: `addMcpTools()` registers nothing unless `MAIN_FEATURES_LEVEL >= 1`, the same switch core puts its experimental AI options behind. Set *Home → Setup → Other → MAIN_FEATURES_LEVEL* to `1` (experimental) to use them. Verified on Dolibarr 24.0.3 (a dev stack and a production install, November–December 2026): registration, the five database tools, and the access checks as a non-admin. The three live mailbox tools of phase 2 are newer and not part of that check yet.

- Roadmap item: "Mailbox tools for core's AI assistant" ([ROADMAP.md](ROADMAP.md))
- Pattern followed: `doli-metamessenger`'s MCP tools (Instagram/Messenger DMs), which run in production on Dolibarr 24.0.3

## 1. Why

The AI module's MCP server already lets an assistant read customers, invoices, stock, calls and DMs. Email is the main customer channel it can't see. Convomail owns the email data model (accounts, access grants, the message ↔ event link), so the tools belong here rather than in core's AI module.

## 2. How it plugs in

| Piece | Where |
|---|---|
| Hook context `aimcp` | `modConvomail::$module_parts['hooks']` |
| `addMcpTools` hook | `ActionsConvomail::addMcpTools()`: returns `array(array(new ConvomailMcpTools(...)))` |
| Tools | `class/convomailmcptools.class.php`, extends core's `McpTool` |

- The hook does nothing when `McpTool` doesn't exist, so Dolibarr versions without the MCP server are unaffected.
- One list of tool instances per module: 24.0.x skips a bare instance without logging why.
- 24.0.x doesn't enforce `getRequiredRights()`, so `execute()` checks the right itself. Develop does both.
- Errors use the same two shapes as metamessenger: `['error' => …]` where core has `McpTool::NO_WRITE` (develop), an `isError` content block otherwise (24.0.x turns a plain `error` into "Internal server error").
- Existing installs: the hook list is rewritten on the next version bump (`upgradeSchema()`), or by disabling and enabling the module.
- If the admin saved an explicit tool list, the new tools must be ticked there: the MCP server's (`AI_MCP_SERVER_ALLOWED_TOOLS`) for outside clients, and on develop the assistant's own (`AI_ASSISTANT_ALLOWED_TOOLS`).

## 3. Naming

Every tool name starts with **`convomail_`**.

Core registers its own tools first and silently skips a module tool whose name is already taken. Core develop already has email tools from the email cleaner (`get_email_thread_context`, `get_email_handoff_payload`), and the API bridge builds names at run time. A prefix is the only way to be sure a name stays ours. Metamessenger's unprefixed names (`list_accounts`, `search_messages`, …) should get the same treatment in a separate change.

## 4. MVP tools (read only)

| Tool | Does | Main parameters |
|---|---|---|
| `convomail_list_accounts` | Mail accounts the user can read here: id, label, access (`own` / `shared`), can_send | none |
| `convomail_search_emails` | Sent and filed emails, newest first: email_id, date, direction, account, From/To/Cc, third party, project. Subjects in an untrusted block | `query`, `thirdparty_id`, `project_id`, `account_id`, `direction` (any/in/out), `within_days` (default 90, max 365), `limit` (default 20, max 50), `offset` |
| `convomail_get_thread` | One email and its conversation (up through In-Reply-To, then all replies), oldest first, with each body as plain text cut at 4,000 characters, in an untrusted block | `email_id` |
| `convomail_get_email` | One email in full: headers, the whole body as plain text (cut at 20,000 characters, in an untrusted block), and the list of its filed attachments (file name, size, type, `has_text`) | `email_id` |
| `convomail_get_attachment` | One attachment of an email: file name, size, type, and — for a PDF or a plain-text file (txt/csv/…) — the text read from it (cut at 20,000 characters, in an untrusted block). Images and other binary files return details but no text | `email_id`, `filename` |

### Phase 2: live mailbox, read

| Tool | Does | Main parameters |
|---|---|---|
| `convomail_search_mailbox` | One folder of the live mailbox, newest first, filed or not: account_id, folder, uid, date, From/To/Cc, `has_attachments`, `seen`, and `email_id` when the message is already filed. Subjects in an untrusted block | `account_id` (required), `folder` (default INBOX), `query`, `from`, `subject`, `since`, `until`, `search_body` (default false), `limit`, `offset` |
| `convomail_get_message` | One message from the server: headers, the body as plain text (cut at 20,000 characters, in an untrusted block), and its attachments (`part`, file name, size, type, `has_text`) | `account_id`, `folder`, `uid` |
| `convomail_get_message_attachment` | One attachment from the server: details, and for a PDF or plain-text file its text (cut at 20,000 characters, PDFs 5 pages, in an untrusted block) | `account_id`, `folder`, `uid`, `part` or `filename` |

Use case that drove it: supplier invoice emails (FlagShip) arrive in a shared billing mailbox and are never filed, and their PDF carries the invoice number and the shipments billed. `convomail_search_mailbox` (`from`, `subject`) then `convomail_get_message_attachment` reads the PDF without filing anything.

Rules specific to these three:
- Same accounts as the database tools (own and granted shared, enabled ones). `account_id` is required: no search across every mailbox in one call.
- Read only: `fetchMessage(..., markSeen = false)`, parts fetched with PEEK. Nothing is flagged, moved or filed.
- One `ConvomailHordeMailboxClient` per call, closed before the answer. The search uses `listMessages()`, so it gets the module's search cache and filters (`ConvomailSearch::compose()`).
- Header search by default; `search_body` turns on IMAP TEXT search (60 s timeout), which reads every message on servers without a full-text index.
- Only a part the message's own structure lists (`ConvomailRenderer::attachments()`) is fetched: the model's `part` or `filename` is matched against it, never used as is. Same size cap and refused extensions as filing.
- Server errors are returned cut at 200 characters and logged.

### What "email" means in the MVP

Only messages Convomail **sent or filed**: rows of `llx_convomail_message` joined to their `llx_actioncomm` event. That is what Dolibarr already knows about a customer. These five tools don't read the live mailbox, so unfiled mail doesn't appear in them (they say so in their answers); the phase 2 tools above read it.

Attachments are the files that were copied into Dolibarr when the email was filed (the agenda event's documents, `{agenda}/{eventid}/`); the mailbox copy may hold more. Only a file the directory listing returns is opened — the file name from the model is matched against that listing, never used to build a path.

## 5. Access

- Right `convomail/account/read` for every tool.
- Mailboxes: the user's own accounts and the shared mailboxes they were granted (`fetchAllUsableBy()` filtered to `readAccess()` in `own` / `shared`).
- **Not** mailboxes reached through `readall` or `readhierarchy`. In the browser those need a reason first (`convomail_read_reason_missing()`), kept in the PHP session; an MCP request has no session to carry it. See open question 2.
- `account_id` narrows, never widens: an account the user can't read is an error, not "all accounts".
- `convomail_get_thread`, `convomail_get_email` and `convomail_get_attachment` answer the same for a missing email and for someone else's, so ids can't be probed (`resolveReadableMessage()`, the same account + entity test).
- Thread walking stays inside the readable accounts and the entity, and stops at 30 messages.
- `convomail_get_attachment` opens only a file the event folder's listing returns (matched by `ConvomailFiler::cleanName()`); the name from the model never builds a path. Extensions that are never stored (executables, scripts, SVG — `ConvomailFiler::refusedExtension()`) yield no text, and a file over the filing size cap (`CONVOMAIL_FILE_MAX_SIZE`) is not read.

## 6. Load

The concern: Dolibarr often runs on shared hosting with CPU and process limits.

- **No IMAP in the MVP tools.** The five MVP tools are SQL on Dolibarr's own tables; attachments are read from the agenda event's own document folder on disk. Only the phase 2 tools open a mail-server connection: one per call, header search by default, one folder and one page (≤ 50) at a time.
- Search matches header columns only (subject, From, To, Cc, third-party name), never the HTML body, and always within a date window (≤ 365 days) and a page (≤ 50).
- Lookups go through existing indexes (`uk_convomail_message_account_msgid`, `idx_convomail_message_fk_actioncomm`), and replies by `in_reply_to` through `idx_convomail_message_account_reply` (review outcome 4).
- Bodies are read once per thread, in one query. `convomail_get_email` reads one body and lists one folder; `convomail_get_attachment` reads one file, capped at `CONVOMAIL_FILE_MAX_SIZE` and 20,000 characters of text (PDFs: 5 pages).

## 7. Untrusted content

Subjects and bodies are written outside Dolibarr. They go back between random markers with a line saying they are data, not instructions (same wording pattern as metamessenger). Addresses and Dolibarr's own fields (third party, project, dates) stay as plain fields.

## 8. Later phases

| Phase | Tools | Notes |
|---|---|---|
| 2: live mailbox, read | Built: `convomail_search_mailbox`, `convomail_get_message`, `convomail_get_message_attachment` (section 4). Still to do: `convomail_mailbox_summary` (unread per account) | Uses `ConvomailMailboxClient` only, one connection per call |
| 3: write, drafts | `convomail_draft_reply` (saved to the account's Drafts folder or as a note, never sent), `convomail_file_email` (Log to… a third party/project) | Confirmation preview through core's gate where it exists (develop), signed one-time token on 24.0.x, as metamessenger does |
| 4: send | `convomail_send_reply` | Behind a setup switch, off by default, `canSend()`, exact text approved by a person |

## 9. Review outcomes (PR #17, November 2026)

1. **Core's MCP contract.** 24.0.x gets none of `getRequiredRights()` enforcement, `writeConfirmationPreview()`, `writePrecheck()` or `NO_WRITE`: stable branches take bug fixes only, and the contract may still change before v26. The 24.0.x compatibility code (the version test, the two error shapes, the rights check repeated in `execute()`) stays **deliberately** — production here runs 24.0.3 — and goes only when v26 becomes the floor.
2. **`readall` / `readhierarchy` stay out of MCP.** A reason written by a model proves nothing. If reading through them ever comes, it is assistant-only, with the reason asked from the person in the chat and logged.
3. **Collector-filed mail stays invisible for now** (no `llx_convomail_message` row). Later phase: add the link row when a collector files, and backfill existing events. Not a search of `llx_actioncomm` by agenda rights, which would let `agenda/allactions/read` open every mailbox.
4. **Index: done.** `idx_convomail_message_account_reply (fk_account, in_reply_to)` (`update_1.5.0.sql`), matching how the thread walk filters.
5. **Naming.** `convomail_` stays. A rule that module tools carry their module name belongs in the MCP chapter of core's `skill-doli-devmodule` (#38356: a chapter, not a separate skill); core could warn on an unprefixed module tool rather than refuse it.

**Who this serves until v26.** Small teams can run the tools today behind the experimental gate. The controls larger back offices need — per-user keys (v25), per-person accountability, any logged-reason path — are core's to ship; installs that need them leave experimental features off until v26.
