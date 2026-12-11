# Context panel

An optional column to the right of the open message, showing the Dolibarr records around the email. That means the documents the conversation is about, plus the third party, contact and project it belongs to. Status: **v1 built** on branch `context-panel` (2026-12-09), for review. Decisions taken with the owner are in section 11, and the open question on project documents is in section 12.

- Roadmap item: "Context panel" ([ROADMAP.md](ROADMAP.md))
- Builds on:
  - project detection (`ConvomailProjectResolver`, ARCHITECTURE 4)
  - the record types and access checks of the "From this email" panel (`ConvomailTargets`, ARCHITECTURE 6.12)
  - the conversation (6.11)

## 1. Why

A customer replies to a proposal. The user reads the reply in the mailbox, then opens the proposal in another tab to see its amount, status and validity date. Before this change, the reading pane named the project and the logged event's record, and nothing else.

The panel answers "what is this email about, and where does it stand?" without leaving the mailbox:

- **The thread's documents.** Customer replies to proposal PR2612-0042: a card for that proposal (status, amount, valid until), and the order made from it.
- **The third party at a glance.** Unpaid invoices (and how much is late), open proposals, orders, invoices and tickets.
- **The project.** Status, dates, opportunity, open tasks.

## 2. What the user sees

```
┌ folders ┬ list ──────┬ message ────────────────────────┬┬ Context ──────────── × ┐
│         │            │ Re: Your quote for the meters   ││ IN THIS CONVERSATION    │
│         │            │ From  Dana (Acme)               ││ ┌ PR2612-0001   Open ┐  │
│         │            │ …                               ││ │ Amount  4,200.00 € │  │
│         │            │                                 ││ │ Valid until 01/08  │  │
│         │            │                                 ││ │ This email replies │  │
│         │            │                                 ││ └────────────────────┘  │
│         │            │                                 ││ ┌ SO2612-0001 Validated┐│
│         │            │                                 ││ │ Linked to PR2612-0001││
│         │            │                                 ││ THIRD PARTY             │
│         │            │                                 ││  Acme Hospital          │
│         │            │                                 ││  Unpaid 1,250.00 (late) │
│         │            │                                 ││  Open proposals 1 …     │
│         │            │                                 ││ CONTACT · PROJECT       │
│         │            │                                 ││ OPEN FOR ACME HOSPITAL  │
│         │            │                                 ││  IN2610-0001 late …     │
└─────────┴────────────┴─────────────────────────────────┴┴─────────────────────────┘
```

- **Placement.** A column right of the message, inside the reading pane, with its own resize handle and a × to close it. A button in the message toolbar (`fa-columns`) opens and closes it.
- **Sections**, in this order, each left out when empty or switched off by the admin:
  1. **In this conversation**: documents the email and its thread point at (section 4).
  2. **Third party**: summary card. If other known third parties are in To / Cc, it ends with a line "Also in this email: …" linking to them.
  3. **Contact**: the correspondent, when known.
  4. **Project**: summary card.
  5. **Open for \<third party\>**: open documents not already shown above. It shows N per type (admin setting, default 3); the third party card's counts link to core's lists for the rest.
- **Document cards** show the ref (core's link, new tab, no tooltip), status badge, the type's key figures (5.2), and a reason line saying why the card is there.
- **Loading.** The panel loads after the message, like the conversation, and only while it is shown. A message with nothing known shows one line: "Nothing in Dolibarr for this email yet", pointing at **Log to…** and the "From this email" buttons.
- **Read only in v1.** Every action is a link to the record's card. Card actions are in section 10.

## 3. Switching it on

Setup has its own tab, **Context panel**, in Convomail setup.

| Who | Where | Setting |
|---|---|---|
| Admin | Setup › Context panel › **Context panel** | `CONVOMAIL_CONTEXT_PANEL` (0/1, off when missing). Off: no button, no panel, `ajax/context.php` answers 403 |
| Admin | Same tab › **Shown to users by default** | `CONVOMAIL_CONTEXT_PANEL_DEFAULT` (0/1). What a user who never chose gets. A default only: users can always close it |
| Admin | Same tab › **Show amounts** | `CONVOMAIL_CONTEXT_AMOUNTS` (default `1`, declared in `$this->const`; the switch writes `0` instead of deleting). Off: no amounts on any card, for shared screens |
| Admin | Same tab › **Sections** | `CONVOMAIL_CONTEXT_SECTIONS`: comma list of `conversation, thirdparty, contact, project, open`; empty = all, `none` = all unticked |
| Admin | Same tab › **Open documents per type** | `CONVOMAIL_CONTEXT_OPEN_LIMIT`, 0–10, default 3. 0 hides the list; the counts stay on the third party card |
| User | × on the panel, the toolbar button, the mailbox **Display** menu, and the *Context panel* block of their Mail accounts tab | User param `CONVOMAIL_CONTEXT_PANEL`: `on`, `off`, unset = admin default. Stored as words, since `dol_set_user_param()` drops a `0` |
| Admin for a user | That user's Mail accounts tab (`user_accounts.php?id=<user>`) | Same user param, written on `$object` like `save_unread`. Choices are "Default (shown/hidden)", "Show", "Hide" |

- **Who decides.** `convomail_context_available()` reads the admin switch. `convomail_context_choice($user)` reads the user's word, and `convomail_context_panel($user)` adds the default (all in `lib/convomail.lib.php`).
- **Remembering.** On a wide screen the × and the toolbar button POST `ajax/context.php action=setpanel show=on|off` (token), so the choice follows the user to other browsers.
  - The Display menu stores the choice only when it changed. It posts every display option, and saving the panel's current state each time would freeze the admin default for that user.
  - The panel's width stays per browser: `localStorage` `convomail.layout` key `ctx`, CSS variable `--cm-ctx-w`, double-click on the handle resets it.

## 4. What counts as "in this conversation"

Signals, strongest first (`ConvomailContext::REASONS`). A record found by several signals keeps every reason, and the strongest sorts it.

| # | Signal | Read from | Reason shown |
|---|---|---|---|
| 1 | **Tracking id** in a Message-ID the email quotes. Core and Convomail put `pro<id>`, `ord<id>`, `inv<id>`, `tic<id>`… in the Message-ID of what they send (`…swiftmailer-dolibarr-pro12@…`), and a reply quotes it in In-Reply-To / References. The email's own Message-ID counts too | `ConvomailProjectResolver::parentIds()` + the DB walk below, then `ConvomailTargets::fromTrackid()`. `thi` / `proj` trackids set the third party / project instead | *This email was sent from it* / *This email replies to it* / *Earlier in this conversation* |
| 2 | **Event of a message in the thread**: the agenda event whose `email_msgid` is the email or one of its parents, with `fk_element` / `elementtype`. Any event code, not only `AC_EMAIL` / `AC_EMAIL_IN`: core's own sends write `AC_PROPAL_SENTBYMAIL`, `AC_BILL_SENTBYMAIL`… with the Message-ID | `llx_actioncomm` by `email_msgid`; type through `ConvomailTargets::fromEventType()` | *An email of this conversation is filed on it* |
| 3 | **Reference in the subject** ("Question about invoice IN2610-0001") | `ConvomailTargets::matches()` on the document types | *Its reference is in the subject* |
| 4 | **Linked documents**, one hop from 1–3: the order made from the proposal, the invoice of the order | `llx_element_element` in both directions, one query for all found records | *Linked to PR2612-0001*. If the user can't open the source: *Linked to a document of this conversation* |

- **Thread scope without IMAP.** Parents come from the email's own In-Reply-To and References. Convomail's replies carry only the parent in References, so the chain is walked further up through `llx_convomail_message.in_reply_to`: at most 10 levels and 50 ids, one query per level. There is no mailbox search, so the panel never repeats the work of `ajax/thread.php`.
- **Project filing is unchanged.** The resolver keeps its `AC_EMAIL` filter for filing. The panel has its own event lookup.
- **Third party**, first found wins:
  1. the resolver's
  2. the main correspondent's (sender, or first non-own recipient for sent mail)
  3. a `thi` trackid, then the first document of the conversation (*Found from the documents of this conversation*)
  4. the sender's domain (`thirdPartyForDomain()`, never for free-mail domains), marked *Found from the email's domain*
- **Project:** the resolver's (`logged` > `thread` > `code`). A resolver *suggestion* gives way to the project of a `proj` trackid or of the conversation's documents. When nothing better exists, it shows marked *Suggested*.

## 5. Design

### 5.1 Pieces

| Piece | Where | Does |
|---|---|---|
| `ConvomailContext` | `class/convomailcontext.class.php` | `collect($user, $message, $myemails)`: anchors, thread records (section 4), open documents. Returns records already checked with `fetchVisible()`. `html($ctx, $hooks)`: the panel. `hookCards()`: section 7. No IMAP, nothing from the email body |
| `ajax/context.php` | GET `accountid, folder, uid`; POST (token) `action=setpanel, show=on\|off` | `convomail_get_usable_account()`, `myEmails()`, `convomail_release_session()`, then the email's envelope and threading headers, then `ConvomailContext`, which returns an HTML fragment. POST answers `{ok}` |
| Reading pane | `ConvomailView::render()`, `ConvomailView::contextSlot()` | Wraps the message in `.cm-split` and adds the handle and an empty `aside.cm-context[data-url][data-token][data-error]`. Only when the admin switch is on, the user is internal, and the item is a mail (not a draft or template being edited). Closed (`cm-context-closed`) when `convomail_context_panel()` is false |
| Layout | `css/convomail.css`, `js/convomail.js` | `loadContext()` fetches the fragment once per message, only while shown. `setContext()` toggles and remembers. `bindLayout()` has a `ctx` handle (220–640 px, keeping room for the message) |
| Settings | `admin/setup.php` tab `context`, `user_accounts.php` `save_context`, `mailbox.php` `setdisplay` | Section 3 |
| Strings | `langs/en_US/convomail.lang` | `ConvomailContext*` keys (section 8) |

- **Reading the email.** The endpoint uses `envelopes($folder, array($uid))`, the call the Combined Inbox uses: envelope and threading headers, no text, one IMAP round trip, and the message is not marked read again.
- It stays on `ConvomailHordeMailboxClient`, built directly as every endpoint does; the `ConvomailMailboxClient` interface is unchanged.

**Why inside the reading pane rather than a fourth grid column.** The `.cm-split` wrapper gives the panel to every place that renders a message the same way: list and table layouts, the Combined Inbox and `message.php`. The `.cm-app` grid and its existing handles are untouched.

### 5.2 Cards

Every record goes through `ConvomailTargets::fetchVisible()` first, so only what the user may open shows. Amounts follow the read right of the type, plus the admin's **Show amounts** switch.

| Type | Key figures |
|---|---|
| Proposal | status, amount excl. tax, date, valid until (warning when past) |
| Order | status, amount, date, delivery date, billed |
| Invoice | status, amount, date, due date (warning when late), remaining to pay |
| Supplier proposal / order / invoice | the same as their customer side |
| Ticket | status, subject, date, assigned to |
| Contract / Intervention | status, date |
| Third party | customer / supplier kinds and codes, unpaid customer invoices (and how much is late, `getOutstandingBills()`), unpaid supplier invoices, counts of open documents per type, each a link to core's list filtered on it (`?socid=`) |
| Contact | position, phones, its third party when different |
| Project | status, title, dates, opportunity status and amount (when used), budget, open tasks, link to its Emails tab |

- Status uses `getLibStatut(5)`. Links use the type's `getNomUrl()` **without tooltip**: core binds tooltips at page load, and HTML fetched later gets none. Contacts get a plain link, since `Contact::getNomUrl()`'s arguments changed between Dolibarr 20 and develop.
- Dates go through `dol_print_date(…, 'day', 'tzuserrel')`, amounts through `price(…, 0, $langs, 1, -1, -1, $conf->currency)`.
- **Attach** (paperclip in the card head): on a card whose type the user may add files to (`ConvomailTargets::canWrite()`, a documents folder from `uploadDir()`), when the **File attachments** tool is on.
  - The card carries `data-cm-file-type` / `data-cm-file-id`; the panel adds one `<template class="cm-ctx-attach-tpl">` form when a card has the button.
  - The button shows only when the open message offers **File attachments...** (`.cm-split:has(… [data-cm-record="file"])`), so the panel endpoint still reads no message structure.
  - The form lists the message's attachments (`.cm-attachment[data-cm-part]` of the reading pane, not the thread's), PDFs ticked, else the only file. It posts to `ajax/record.php` `action=file`, `target=other`: `ConvomailRecord::file()` checks the record with `fetchWritable()` and every file through `ConvomailFiler`, like the "From this email" panel. Nothing is filed until the user presses **Attach**.

### 5.3 What "open" means (`ConvomailContext::openRules()`)

| Type | Open statuses |
|---|---|
| Proposal | 1 validated |
| Order | 1 validated, 2 shipment in progress |
| Invoice | 1 validated, unpaid (paid ones are 2) |
| Supplier proposal | 1 validated |
| Supplier order | 1–4 (validated, approved, ordered, partly received) |
| Supplier invoice | 1 validated, unpaid |
| Ticket | everything but 8 closed and 9 canceled |
| Contract | 1 validated |
| Intervention | 1 validated |

There are two queries for all types: one `UNION ALL` count and one `UNION ALL` list, each part limited, filtered on `entity IN (getEntity())` and the user's read rights.

### 5.4 Limits

- At most 8 records in *In this conversation*, N per type in *Open for* (setting, max 10), and 25 cards in all. Each record is a `fetch()` + `restrictedArea()`, so the caps bound the cost.
- Lookups are batched: one query per signal and per thread level, never per message.
- Not cached. If needed later: a one-minute cache per user and Message-ID in `<documents>/convomail/temp/context/`, as the unread count does.

### 5.5 Where it shows

| View | Panel |
|---|---|
| Mailbox, list or table layout; Combined Inbox | Right of the message in the reading pane |
| Full-page message (`message.php`) | Right column, sticky; the page widens to 1420 px while it shows |
| Under 1200 px | Never in the flow. The toolbar button lays it over the page for that message only, fixed to the screen at z-index 1006: above core's sticky top bar (1005), below its jQuery UI dialogs (1007). Closed by ×, a tap on the dimmed page behind it, or a swipe to the right. Not remembered: a narrow window doesn't change the choice made on a wide one |

## 6. Access

- Right `convomail/account/read` and an account usable by the user (`convomail_get_usable_account()`), like the reading pane.
- Internal users only (`empty($user->socid)`), like the "From this email" tools.
- **Every record** goes through `ConvomailTargets::fetchVisible()`: the record's own read right, sales representative restriction, private projects.
  - A record the user can't open is left out, not greyed: its existence is not revealed.
  - A linked card names its source only when that source is visible.
- Open counts and lists only cover types the user may read, and only when the third party itself is visible.
- Nothing from the email body is read. Subjects and addresses go through the usual escaping.
- The Attach button is only a hint: `ajax/record.php` checks the File attachments tool, the account, the record's write right and row access, and each file again.

Tested as a user with only third-party and order read rights:
- Not a sales representative of the customer: empty panel.
- Assigned to the customer: the order card and open orders, with no proposal, invoice, ticket or project.

## 7. Extensibility

A hook `convomailContextPanel` (context `convomailcontext`) is called after collection.

- Parameters: `msgid`, `socid`, `contactid`, `projectid`, `records` (list of `{type, id}` of the conversation's documents).
- A module prints extra cards into `resPrint`. They are printed as given, in a section of their own: the module is trusted as any hooked module is.
- Examples: recent calls with the third party from a PBX module, the open task for this email from a tasks module.

## 8. Translation

The UI calls it **Context**, and the code calls it `context` everywhere. To keep it easy to translate:

- Every string is a whole phrase with `%s` placeholders: "Linked to %s", "Open for %s", "Default (%s)". There are no sentences built from fragments, and no word order fixed in code.
- Keys are grouped under `ConvomailContext*`, including setup (`…Setting`, `…SettingDesc`, `…Section_<name>`) and one key per open-document type (`ConvomailContextOpen_<type>`).
- Record kinds, statuses and field labels reuse core's own translations (`getLibStatut()`, `Customer`, `DateEnd`…) where one exists.

## 9. Tests

Fixtures in `dev/context/` (see that folder's comments):
- `records.php` makes a proposal, its linked order, a late invoice and a ticket.
- `links.php` makes a sent reply's link row and an event filed on the invoice.
- `seed_mail.py` sends the five emails below to GreenMail.

| Case | Result |
|---|---|
| Reply to the proposal's email (`pro<id>` in In-Reply-To) | Proposal, *This email replies to it*; order, *Linked to PR…*; third party, contact, project; open invoice and ticket |
| Subject "Question about invoice IN…" from an unknown address at the customer's domain | Invoice, *Its reference is in the subject*; third party from it; open proposal and order |
| Second reply whose References carry only our reply | Proposal, *Earlier in this conversation*, found through `llx_convomail_message.in_reply_to` |
| Reply to an email filed on the invoice | Invoice, *An email of this conversation is filed on it* |
| Personal address, nothing in Dolibarr | "Nothing in Dolibarr for this email yet" |
| Rights | As section 6 |
| Settings | Admin switch, default, sections and limit saved; × and toolbar remember `on`/`off`; Display menu; admin resets a user to the default from their tab |
| Layout | Closed panel not fetched; resize saved per browser; overlay under 1200 px not remembered; full-page view |

Not covered yet:
- **Attach** on the dev stack: the button, the ticked PDFs, filing on the record and logging the email.
- Dolibarr 20 (`dev/compat/`).
- Dark theme.
- Real Gmail / Microsoft 365 threads.

## 10. Later phases

- **Card actions**, each opening the existing panels, never acting by itself:
  - *Link this email here* (the Link to record panel with the record chosen)
  - *Reply with this document* (compose with origin set, so the trackid follows)
- **Attachment names** as a signal: core names a document's PDF after its ref (`PR2612-0042.pdf`), and customers often send it back signed.
- **The panel in compose** for replies, to quote an amount or a date.
- **Activity**: the third party's next and last agenda events that are not emails.
- **Per-user sections**: the admin's section list, narrowed by each user.
- **The project's documents** (section 12).

## 11. Decisions (owner, 2026-12-09)

| Question | Decision |
|---|---|
| Can an admin force the panel on for everyone? | **Default only.** Users can always close it |
| Amounts on cards | **Shown to users with the read right**, with admin settings to tune the view: amounts switch, sections, open documents per type |
| Several third parties in To / Cc | **The main correspondent's**, the others as a line of links |
| Open documents: also the project's? | **Needs discussion** against core's conventions (section 12). v1 shows the third party's only |
| Name | **Context**, easy to translate (section 8) |

## 12. Discussion: should "Open for…" also show the project's documents?

Core has two conventions for "documents around a record".

**1. Third-party card** (`comm/card.php`, `fourn/card.php`)
- Shows the last *N* proposals, orders, invoices… of the third party, newest first, whatever their status.
- *N* is `MAIN_SIZE_SHORTLIST_LIMIT`: `conf.class.php` sets it to 3 when empty, and `comm/card.php` falls back to 5.
- Each block has a count badge, an "All" link to the list filtered with `?socid=`, late warnings (`hasDelay()`), and `getLibStatut(5)`.
- It is a summary: what moved recently, with the list one click away.

**2. Project overview** (`projet/element.php`, the project's *Overview* tab)
- Shows **every** object with `fk_projet` = the project, grouped by type.
- The types come from `$listofreferent`, which other modules extend with the hook `completeListOfReferent` (context `projectOverview`).
- It is the project's ledger: amounts, margins, totals per type.

The v1 panel follows the first convention (open rather than last, since the reader is answering a correspondent), with core's default limit of 3.

Options for the project:

| Option | For | Against |
|---|---|---|
| A. Third party only (v1) | Matches the third-party card; short; the project card already links to the project | A project with documents for several third parties (or none) shows none of them |
| B. Also "Open in \<project\>", same rules, when a project is known | Same open rules and limit; useful when the project is the subject | Duplicates "Open for" when project and third party share the documents (deduplicate by id); another section to scroll |
| C. Project documents through core's `$listofreferent` + `completeListOfReferent` | Picks up every module's types, as core's overview does | `$listofreferent` is built inside `element.php`, not a reusable function. We would copy core's list (UPSTREAM gap) or call the hook with a partial list; heavy for a side panel |
| D. Project card shows counts only ("3 open documents"), linking to the Overview tab | Cheap; core's page does the full job | One more click for the common case |

**Recommendation:** B, with deduplication and the same section and limit settings. Use D's counts when the section is switched off. Skip C until core exposes the referent list as a function: that is a candidate UPSTREAM item if B proves useful. To decide with the owner before building.
