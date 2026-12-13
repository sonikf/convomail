<?php
/* Copyright (C) 2026 DPG Supply
 * Copyright (C) 2026 Nick Fragoulis
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    compose.php
 * \ingroup convomail
 * \brief   Compose, reply and send through the user's own mailbox; the sent message is logged to the agenda
 *
 * GET parameters (all optional): socid, contactid, projectid, origin + originid, replyto (agenda event id), accountid, backtopage,
 * and a message of a mailbox (srcaccountid, folder, uid) with mode: reply, replyall, forward, draft (edit a draft),
 * template (a new email from a template of the mailbox's Templates folder) or asnew (a new email from a copy of the
 * message)
 */

// Save draft and Save as template post the form in the background: the page's token must stay valid for the next post
if (isset($_POST['cmajax'])) {
	define('NOTOKENRENEWAL', 1);
}

$res = 0;
if (file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/doleditor.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
dol_include_once('/convomail/class/convomailaccount.class.php');
dol_include_once('/convomail/class/convomailtransport.class.php');
dol_include_once('/convomail/class/convomailmatcher.class.php');
dol_include_once('/convomail/class/convomaillogger.class.php');
dol_include_once('/convomail/class/convomailtracker.class.php');
dol_include_once('/convomail/class/hordemailboxclient.class.php');
dol_include_once('/convomail/class/convomailrenderer.class.php');
dol_include_once('/convomail/class/convomailtemplates.class.php');
dol_include_once('/convomail/lib/convomail.lib.php');

// Document Browser (separate module, optional): pick files stored in Dolibarr as attachments
$docbrowser = null;
if (isModEnabled('docbrowser') && dol_include_once('/docbrowser/class/docbrowserservice.class.php') && class_exists('DocBrowserService')
	&& DocBrowserService::available($user) && dol_include_once('/docbrowser/class/actions_docbrowser.class.php')) {
	$docbrowser = new DocBrowserService($db);
}

$langs->loadLangs(array('convomail@convomail', 'mails', 'companies', 'projects', 'other'));

$action    = GETPOST('action', 'aZ09');
$cancel    = GETPOST('cancel', 'alpha');
// The page the email was started from, for Cancel and after sending: a path of this site only (GETPOST() takes
// out the scheme and host of a full URL, which would leave a relative path that leads nowhere)
$backtopage = GETPOST('backtopage', 'alpha');
if (!preg_match('#^/(?![/\\\\])#', $backtopage)) {
	$backtopage = '';
}
// Not given (the menu, an email link of a message): the page of this site the form was opened from, as the browser
// tells it (Dolibarr's Referrer-Policy is same-origin), kept in the form from then on. Not a page opened with an
// action (card.php?…&action=presend): Cancel would run that action again
if ($backtopage === '' && $action == '' && !empty($_SERVER['HTTP_REFERER'])) {
	$referer = parse_url((string) $_SERVER['HTTP_REFERER']);
	$refpath = (string) ($referer['path'] ?? '');
	$refquery = array();
	parse_str((string) ($referer['query'] ?? ''), $refquery);
	if (!empty($referer['host']) && !isset($refquery['action']) && strcasecmp((string) $referer['host'], (string) parse_url('//'.($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) === 0
		&& preg_match('#^/(?![/\\\\])#', $refpath) && basename($refpath) !== 'compose.php') {
		$backtopage = $refpath.(isset($referer['query']) ? '?'.$referer['query'] : '');
	}
}
// Neither (a browser's email link handler): from what the page was opened with only, so a third party the form
// picks itself (from the address) or the user picks later never sends Cancel to that third party's events
if ($backtopage === '' && $action == '') {
	$backtopage = convomail_back_url(GETPOSTINT('socid'), GETPOSTINT('projectid'), GETPOSTINT('replyto'), GETPOSTINT('accountid'));
}
$socid     = GETPOSTINT('socid');
$contactid = GETPOSTINT('contactid');
$projectid = GETPOSTINT('projectid');
$origin    = GETPOST('origin', 'aZ09');
$originid  = GETPOSTINT('originid');
$replyto   = GETPOSTINT('replyto');
$accountid = GETPOSTINT('accountid');
// Reply to / forward a message of the mailbox (srcaccountid: the mailbox it is in, when sending from another account)
$srcaccountid = GETPOSTINT('srcaccountid') ?: $accountid;
$srcfolder = GETPOST('folder', 'restricthtml');
$srcuid    = GETPOSTINT('uid');
$mode      = GETPOST('mode', 'aZ09');
// Draft, template, edit as new: the message is copied into the form instead of being answered
$copymode  = in_array($mode, array('draft', 'template', 'asnew'), true);
// Send later: the email waits in Drafts until its time (ConvomailScheduler)
if ($action === 'send' && GETPOST('sendlater', 'alpha') !== '') {
	$action = 'sendlater';
}
// Save draft, Save as template (buttons of the form), in the background when posted by the script
if ($action === 'send' && in_array(GETPOST('cmsave', 'aZ09'), array('draft', 'template'), true)) {
	$action = 'save'.GETPOST('cmsave', 'aZ09');
}
$cmajax    = GETPOSTINT('cmajax');

if (!isModEnabled('convomail') || !$user->hasRight('convomail', 'message', 'send')) {
	accessforbidden();
}

$accountstatic = new ConvomailAccount($db);
// Accounts the user may send with: their own, then shared mailboxes granted with "send"
$accounts = $accountstatic->fetchAllUsableBy($user, true, true);
if (!is_array($accounts)) {
	$accounts = array();
}

$logger = new ConvomailLogger($db);
$replyevent = $replyto > 0 ? $logger->fetchReplyTarget($replyto) : null;
if ($replyto > 0 && !$replyevent) {
	accessforbidden($langs->trans('ConvomailErrorReplyTargetNotEmail'));
}

$srcmessage = null;
$srcclient = null;
$srcrenderer = null;
$srcevent = null;
if ($srcuid > 0 && $srcfolder !== '' && in_array($mode, array('reply', 'replyall', 'forward', 'draft', 'template', 'asnew'), true)) {
	// Any mailbox the user may read; the reply goes out from it when they may send with it
	$srcaccount = convomail_get_usable_account($db, $user, $srcaccountid);
	if (!$srcaccount) {
		accessforbidden();
	}
	$srcclient = new ConvomailHordeMailboxClient($srcaccount);
	$srcmessage = $srcclient->fetchMessage($srcfolder, $srcuid, false);
	if ($srcmessage === false) {
		accessforbidden($langs->trans('ConvomailMessageNotFound'));
	}
	$srcattachmentbase = dol_buildpath('/convomail/attachment.php', 2).'?accountid='.((int) $srcaccount->id).'&folder='.urlencode($srcfolder).'&uid='.((int) $srcuid);
	$srcrenderer = new ConvomailRenderer($srcclient, $srcfolder, $srcuid, $srcmessage, $srcattachmentbase);
	$srcaccountid = (int) $srcaccount->id;
	if (GETPOSTINT('accountid') <= 0 || !in_array($action, array('send', 'sendlater', 'savedraft', 'savetemplate'), true)) {
		$accountid = $srcaccount->canSend($user) ? (int) $srcaccount->id : 0;
	}

	// If the message was logged, the reply inherits that event's third party and project
	if ($srcmessage['msgid'] !== '' && !$copymode) {
		$srcmatcher = new ConvomailMatcher($db);
		$srclogged = $srcmatcher->loggedEvents(array($srcmessage['msgid']));
		if (!empty($srclogged[$srcmessage['msgid']])) {
			$srcevent = new ActionComm($db);
			if ($srcevent->fetch($srclogged[$srcmessage['msgid']]) <= 0) {
				$srcevent = null;
			}
		}
	}
}

// Compose context of a draft saved by Convomail: third party, project, document, the email it answers
$draftcontext = array();	// numbers: socid, projectid, originid, contactid, replyto, receipt, track
$draftorigin = '';
$draftinreplyto = '';
if ($srcmessage && $mode === 'draft' && is_string($srcmessage['draft_context'] ?? null) && $srcmessage['draft_context'] !== '') {
	parse_str($srcmessage['draft_context'], $parsed);
	foreach (array('socid', 'projectid', 'originid', 'contactid', 'replyto', 'receipt', 'track') as $k) {
		$draftcontext[$k] = is_numeric($parsed[$k] ?? null) ? (int) $parsed[$k] : 0;
	}
	// The header is the mail server's: an element type, and a Message-ID of printable characters only
	$draftorigin = (string) preg_replace('/[^a-z0-9_]/i', '', is_string($parsed['origin'] ?? null) ? $parsed['origin'] : '');
	$draftinreplyto = trim((string) preg_replace('/[^\x21-\x7E]/', '', is_string($parsed['inreplyto'] ?? null) ? $parsed['inreplyto'] : ''), '<>');
}

// Message-ID this message answers (none for a forward, a template or a copy; a draft's own)
$inreplyto = '';
if ($replyevent) {
	$inreplyto = $replyevent->email_msgid;
} elseif ($srcmessage && $mode === 'draft') {
	$inreplyto = $draftinreplyto;
} elseif ($srcmessage && !$copymode && $mode !== 'forward') {
	$inreplyto = $srcmessage['msgid'];
}

// The draft this form replaces when saved again, and removes once sent (a draft opened, or saved from this form)
$draftaccountid = GETPOSTISSET('draftuid') ? GETPOSTINT('draftaccountid') : ($mode === 'draft' ? $srcaccountid : 0);
$draftfolder = GETPOSTISSET('draftuid') ? GETPOST('draftfolder', 'restricthtml') : ($mode === 'draft' ? $srcfolder : '');
$draftuid = GETPOSTISSET('draftuid') ? GETPOSTINT('draftuid') : ($mode === 'draft' ? $srcuid : 0);

// A scheduled draft opened here is no longer scheduled: it may change, and it must not go while being edited
dol_include_once('/convomail/class/convomailscheduler.class.php');
$scheduler = new ConvomailScheduler($db);
$unscheduled = null;
if ($action == '' && $mode === 'draft' && $srcmessage) {
	$unscheduled = $scheduler->forDraft($user, $draftaccountid, $draftfolder, $draftuid);
	if ($unscheduled) {
		$scheduler->cancelForDraft($user, $draftaccountid, $draftfolder, $draftuid);
	}
}

/**
 * Where to go after sending or cancelling, when the page the email was started from is not known
 *
 * @param  int    $socid     Third party
 * @param  int    $projectid Project
 * @param  int    $eventid   Agenda event
 * @param  int    $accountid Mail account the email is sent from
 * @return string            URL
 */
function convomail_back_url($socid, $projectid, $eventid = 0, $accountid = 0)
{
	if ($projectid > 0) {
		return dol_buildpath('/convomail/project_emails.php', 1).'?id='.((int) $projectid);
	}
	if ($socid > 0) {
		return DOL_URL_ROOT.'/societe/card.php?socid='.((int) $socid);
	}
	if ($eventid > 0) {
		return DOL_URL_ROOT.'/comm/action/card.php?id='.((int) $eventid);
	}
	// An email written from nowhere in particular: back to the mailbox
	return dol_buildpath('/convomail/mailbox.php', 1).($accountid > 0 ? '?accountid='.((int) $accountid) : '');
}


/*
 * Defaults from the context (only when the form is first shown)
 */

// Trailing separators are left by the address suggestions ("a <x@y>, ")
$sendto = trim(GETPOST('sendto', 'alphawithlgt'), " ,;");
$sendtocc = trim(GETPOST('sendtocc', 'alphawithlgt'), " ,;");
$sendtobcc = trim(GETPOST('sendtobcc', 'alphawithlgt'), " ,;");
// "To user(s)" / "Copy to user(s)" / "Cached copy to user(s)": shown, like in core's mail form, when the email setup lets users be picked
$withuserdest = (bool) getDolGlobalString('MAIN_MAIL_ENABLED_USER_DEST_SELECT');	// read as core does: "0" (No in Setup > Emails) is off
$sendtouser = $withuserdest ? trim(GETPOST('sendtouser', 'alphawithlgt'), " ,;") : '';
$sendtoccuser = $withuserdest ? trim(GETPOST('sendtoccuser', 'alphawithlgt'), " ,;") : '';
$sendtobccuser = $withuserdest ? trim(GETPOST('sendtobccuser', 'alphawithlgt'), " ,;") : '';
$subject = (string) (GETPOST('subject', 'alphanohtml') ?? '');
// HTML goes through core's sanitizer. Plain text (editor off) is read raw because that sanitizer
// collapses its line breaks; it is escaped before use, so it can never carry markup.
// Rich editor whenever FCKeditor is on (a Convomail dependency), whatever the global "WYSIWYG for emails" setting says
$editorishtml = isModEnabled('fckeditor');
$message = $editorishtml ? GETPOST('message', 'restricthtml') : GETPOST('message', 'none');
// A mailto: link handed over whole (mailto=..., from email links on Dolibarr's pages or the browser's handler):
// its recipients, subject and text, read once when the form is first shown. Its text is plain, escaped here.
if ($action == '' && GETPOSTISSET('mailto')) {
	$mailtofields = convomail_parse_mailto(GETPOST('mailto', 'none'));
	if ($mailtofields) {
		$sendto = $mailtofields['to'];
		$sendtocc = $mailtofields['cc'];
		$sendtobcc = $mailtofields['bcc'];
		$subject = dol_string_nohtmltag($mailtofields['subject'], 1);
		if ($mailtofields['body'] !== '') {
			$message = $editorishtml ? '<p>'.nl2br(htmlspecialchars($mailtofields['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8')).'</p>' : $mailtofields['body'];
		}
	}
}

// Receipts: defaults from setup (or the draft) when the form is first shown, the user's choice once posted
$trackingavailable = ConvomailTracker::isEnabled();
if ($action == '' && $draftcontext) {
	$readreceipt = $draftcontext['receipt'] ? 1 : 0;
	$trackopens = ($trackingavailable && $draftcontext['track']) ? 1 : 0;
} elseif ($action == '') {
	$readreceipt = getDolGlobalInt('CONVOMAIL_READ_RECEIPT_DEFAULT') ? 1 : 0;
	$trackopens = $trackingavailable ? 1 : 0;
} else {
	$readreceipt = GETPOSTINT('read_receipt') ? 1 : 0;
	$trackopens = ($trackingavailable && GETPOSTINT('track_opens')) ? 1 : 0;
}

// Email templates: whether the template filled in when the form opens from a record joins the record's document.
// The page adds the user's signature itself, so a template's signature keys are left empty.
$maindocticked = GETPOSTINT('maindoc') ? 1 : 0;
$ownsignature = getDolGlobalInt('CONVOMAIL_ADD_SIGNATURE', 1) && !empty($user->signature);
$origintype = '';
$originrecord = null;
$originresolved = false;

// The line introducing a quoted message, plain text (escaped where it goes into HTML)
$intro = '';
if ($srcmessage && !$copymode) {
	$fromtext = convomail_format_addresses($srcmessage['from'], true);
	$intro = ($mode === 'forward')
		? $langs->transnoentitiesnoconv('ConvomailForwardedHeader', $fromtext, dol_print_date($srcmessage['date'], 'dayhour'), is_string($srcmessage['subject']) ? $srcmessage['subject'] : '')
		: $langs->transnoentitiesnoconv('ConvomailOnDateWrote', dol_print_date($srcmessage['date'], 'dayhour'), $fromtext);
} elseif ($replyevent) {
	$intro = $langs->transnoentitiesnoconv('ConvomailOnDateWrote', dol_print_date($replyevent->datep, 'dayhour'), $replyevent->email_from);
}
$quotedhtml = '';

if ($action == '') {
	if ($srcmessage && $copymode) {
		// Draft, template or edit as new: the message as it is, its images kept in the text and its attachments ticked
		$sendto = convomail_message_addresses($srcmessage, 'to');
		$sendtocc = convomail_message_addresses($srcmessage, 'cc');
		$sendtobcc = convomail_message_addresses($srcmessage, 'bcc');
		$subject = convomail_message_text($srcmessage, 'subject');
		$copiedhtml = $srcrenderer ? $srcrenderer->cleanBody(false, true, $editorishtml) : '';
		if ($draftcontext) {
			$socid = $socid ?: $draftcontext['socid'];
			$projectid = $projectid ?: $draftcontext['projectid'];
			$contactid = $contactid ?: $draftcontext['contactid'];
			$replyto = $replyto ?: $draftcontext['replyto'];
			if ($origin === '' && $draftorigin !== '' && $draftcontext['originid'] > 0) {
				$origin = $draftorigin;
				$originid = $draftcontext['originid'];
			}
		}
		if ($mode === 'template' && strpos($subject.$copiedhtml, '__') !== false) {
			// Dolibarr substitutions (__THIRDPARTY_NAME__, __PROJECT_REF__...) of the third party, contact or project
			// the email is written from; keys with no value are left as they are
			$subobject = convomail_substitution_object($db, $user, $projectid, $contactid, $socid);
			$substitutions = getCommonSubstitutionArray($langs, 0, null, $subobject);
			complete_substitutions_array($substitutions, $langs, $subobject);
			$subject = (string) make_substitutions($subject, $substitutions, $langs);
			$copiedhtml = ConvomailRenderer::purify((string) make_substitutions($copiedhtml, $substitutions, $langs), true);	// values may hold markup
		}
		$message = $editorishtml ? $copiedhtml : dol_string_nohtmltag($copiedhtml, 2);
	} elseif ($srcmessage) {
		$myemails = array();
		foreach ($accounts as $acc) {
			$myemails[] = strtolower($acc->email);
		}
		$notmine = function ($list) use ($myemails) {
			return array_values(array_filter($list, function ($a) use ($myemails) {
				return !in_array($a['email'], $myemails, true);
			}));
		};
		// Sent by the user, unless a web form sent it as the user on behalf of someone in Reply-To
		$fromme = $srcmessage['from'] && in_array($srcmessage['from'][0]['email'], $myemails, true) && empty(ConvomailMatcher::replyToOthers($srcmessage));

		if ($mode === 'reply') {
			// Our own message: follow up to its recipients. Theirs: Reply-To, else From.
			$sendto = convomail_format_addresses($fromme ? $srcmessage['to'] : ($srcmessage['reply_to'] ?: $srcmessage['from']), true);
		} elseif ($mode === 'replyall') {
			$sendto = convomail_format_addresses($notmine(array_merge($srcmessage['reply_to'] ?: $srcmessage['from'], $srcmessage['to'])), true);
			$sendtocc = convomail_format_addresses($notmine($srcmessage['cc']), true);
		}

		$basesubject = $srcmessage['subject'];
		if ($mode === 'forward') {
			$subject = preg_match('/^(fwd?|tr|wg):/i', $basesubject) ? $basesubject : 'Fwd: '.$basesubject;
		} else {
			$subject = preg_match('/^(re|aw|sv):/i', $basesubject) ? $basesubject : 'Re: '.$basesubject;
		}

		// A forward keeps the images shown in the text (sent embedded, as pasted images); a reply quotes them as [name]
		$quotedhtml = $srcrenderer->cleanBody(false, true, $mode === 'forward' && $editorishtml);
		if ($editorishtml) {
			$message = '<br><br><div class="convomail-quote">'.dol_escape_htmltag($intro).'</div>';
			$message .= '<blockquote style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">'.$quotedhtml.'</blockquote>';
		} else {
			$quoted = dol_string_nohtmltag($quotedhtml, 2);
			$message = "\n\n".$intro."\n> ".str_replace("\n", "\n> ", trim($quoted));
		}

		if ($srcevent) {
			$socid = $socid ?: (int) $srcevent->socid;
			$projectid = $projectid ?: (int) $srcevent->fk_project;
		} else {
			$people = array();
			foreach (array('from', 'to', 'cc') as $k) {
				foreach ($notmine($srcmessage[$k]) as $a) {
					$people[] = $a['email'];
				}
			}
			$srcmatcher = new ConvomailMatcher($db);
			$suggest = $srcmatcher->matchRecipients($people);
			$socid = $socid ?: (int) $suggest['socid'];
		}
	} elseif ($replyevent) {
		$myemails = array();
		foreach ($accounts as $acc) {
			$myemails[] = strtolower($acc->email);
		}
		$fromaddr = ConvomailMatcher::parseAddresses($replyevent->email_from);
		$sentbyme = !empty($fromaddr) && in_array($fromaddr[0], $myemails, true);
		// Following up our own message: same recipients. Answering theirs: reply to the sender.
		$sendto = $sentbyme ? $replyevent->email_to : $replyevent->email_from;
		$sendtocc = $sentbyme ? $replyevent->email_tocc : '';
		$basesubject = $replyevent->email_subject ? $replyevent->email_subject : $replyevent->label;
		$subject = preg_match('/^(re|aw|sv):/i', $basesubject) ? $basesubject : 'Re: '.$basesubject;
		// Events logged by other tools (Email Collector, core's send form) keep the original HTML, with <style> and
		// event handlers: clean it like a mailbox quote, or core's injection filter refuses the whole form on send
		$quotedhtml = ConvomailRenderer::purify((string) $replyevent->note_private);
		if ($editorishtml) {
			$message = '<br><br><div class="convomail-quote">'.dol_escape_htmltag($intro).'</div>';
			$message .= '<blockquote style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">'.$quotedhtml.'</blockquote>';
		} else {
			// Plain textarea: quote as text, so the reply is sent as text with its line breaks
			$quoted = dol_string_nohtmltag($quotedhtml, 2);
			$message = "\n\n".$intro."\n> ".str_replace("\n", "\n> ", trim($quoted));
		}
		$socid = $socid ?: (int) $replyevent->socid;
		$projectid = $projectid ?: (int) $replyevent->fk_project;
		if (empty($origin) && !empty($replyevent->elementtype) && !empty($replyevent->elementid)) {
			$origin = $replyevent->elementtype;
			$originid = (int) $replyevent->elementid;
		}
	} else {
		if ($origin && $originid > 0) {
			$originobject = fetchObjectByElement($originid, $origin);
			if (is_object($originobject)) {
				// socid or fk_soc, depending on the record's class (neither is declared on CommonObject)
				// @phan-suppress-next-line PhanUndeclaredProperty
				$socid = $socid ?: (int) (!empty($originobject->socid) ? $originobject->socid : ($originobject->fk_soc ?? 0));
				$projectid = $projectid ?: (int) ($originobject->fk_project ?? 0);
				if (empty($subject) && !empty($originobject->ref)) {
					$subject = $originobject->ref;
				}
			}
		}
		// From a document's card: its default template (its own type, the recipient's language) filled in, as the
		// card's "Send by email" form does, unless the page was opened with a text already
		list($origintype, $originrecord) = convomail_origin_record($db, $user, $origin, $originid);
		$originresolved = true;
		if ($originrecord && $message === '') {
			$tpllangs = ConvomailTemplates::outputLangs($db, $originrecord, $socid);
			$tplid = ConvomailTemplates::defaultFor($db, $user, ConvomailTemplates::typeFor($origintype), $tpllangs);
			$filled = ($tplid > 0) ? ConvomailTemplates::fill($db, $user, $tplid, $originrecord, $tpllangs, $editorishtml, $ownsignature) : null;
			if ($filled) {
				$subject = ($filled['subject'] !== '') ? $filled['subject'] : $subject;
				$message = $filled['body'];
				$maindocticked = $filled['joinfiles'] ? 1 : 0;
			}
		}
		if ($contactid > 0) {
			$contact = new Contact($db);
			if ($contact->fetch($contactid) > 0) {
				$sendto = $contact->email ? $contact->getFullName($langs).' <'.$contact->email.'>' : '';
				$socid = $socid ?: (int) $contact->socid;
			}
		}
		if (empty($sendto) && $socid > 0) {
			$soc = new Societe($db);
			if ($soc->fetch($socid) > 0 && $soc->email) {
				$sendto = $soc->name.' <'.$soc->email.'>';
			}
		}
		// A new email to an address (a mailto: link, sendto=...) with no record named: the third party and the
		// contact of its first known recipient, if the user may see them. The recipients stay as given.
		if ($socid <= 0 && $contactid <= 0 && $sendto !== '') {
			dol_include_once('/convomail/class/convomailtargets.class.php');
			$addresses = ConvomailMatcher::parseAddresses($sendto);
			$known = (new ConvomailMatcher($db))->mapEmails($addresses);
			$targets = new ConvomailTargets($db);
			foreach ($addresses as $address) {
				$match = $known[strtolower($address)] ?? null;
				if (!$match) {
					continue;
				}
				$contactok = $match['contactid'] > 0 && $targets->fetchVisible('contact', $match['contactid'], $user);
				$socok = $match['socid'] > 0 && $targets->fetchVisible('societe', $match['socid'], $user);
				if ($contactok || $socok) {
					$socid = $socok ? $match['socid'] : 0;
					$contactid = $contactok ? $match['contactid'] : 0;
					break;
				}
			}
		}
	}

	// Signature below the typing area and above any quote, inserted once when the form opens. A new email
	// prefilled with text (message=..., e.g. from a mailto: link) keeps that text above the signature.
	if ($srcmessage && $copymode) {
		// A draft, a template or a copy already has its signature
	} elseif (getDolGlobalInt('CONVOMAIL_ADD_SIGNATURE', 1) && !empty($user->signature)) {
		$prefilled = (!$srcmessage && !$replyevent && $message !== '');
		if ($editorishtml) {
			$signature = '<div class="convomail-signature">-- <br>'.$user->signature.'</div>';
			$message = $prefilled ? $message.'<p>&nbsp;</p>'.$signature : '<p>&nbsp;</p>'.$signature.$message;
		} else {
			$signature = "-- \n".dol_string_nohtmltag($user->signature, 2);
			$message = $prefilled ? $message."\n\n".$signature : "\n\n".$signature.$message;
		}
	} elseif ($editorishtml && $message === '') {
		$message = '<p>&nbsp;</p>';
	}
}

// The record the email is written from, if the user may see it: its templates, the email's language, its main document
if (!$originresolved) {
	list($origintype, $originrecord) = convomail_origin_record($db, $user, $origin, $originid);
}
$outputlangs = ConvomailTemplates::outputLangs($db, $originrecord, $socid);
$maindoc = $originrecord ? ConvomailTemplates::mainDocument($origintype, $originrecord, $user, $outputlangs) : null;


/*
 * Actions
 */

// Other modules can act on the compose page (context convomailcompose); a hook that handled the action (> 0) replaces ours
$hookmanager->initHooks(array('convomailcompose'));
$object = null;
$parameters = array('accountid' => $accountid, 'socid' => $socid, 'contactid' => $contactid, 'projectid' => $projectid, 'origin' => $origin, 'originid' => $originid, 'replyto' => $replyto);
$reshook = $hookmanager->executeHooks('doActions', $parameters, $object, $action);
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
} elseif ($reshook > 0) {
	$action = 'retry';
}

if ($cancel) {
	if ($srcmessage) {
		header('Location: '.dol_buildpath('/convomail/message.php', 1).'?accountid='.((int) $accountid).'&folder='.urlencode($srcfolder).'&uid='.((int) $srcuid));
		exit;
	}
	header('Location: '.($backtopage !== '' ? $backtopage : convomail_back_url($socid, $projectid, $replyto, $accountid)));
	exit;
}

// Save as template: the subject and text become one of the user's own Dolibarr email templates (Setup > Emails >
// Email templates), offered in "Choose template" from then on. Recipients and files are not part of a template.
if ($action === 'savetemplate') {
	$tpltext = convomail_without_signature(is_string($message) ? $message : '');
	$tplbody = $editorishtml ? $tpltext : dol_nl2br(htmlspecialchars($tpltext, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	$saved = convomail_save_email_template($db, $user, dol_string_nohtmltag(is_string($subject) ? $subject : '', 1), $tplbody);
	if ($saved['id'] > 0) {
		setEventMessages($langs->trans('ConvomailTemplateSaved', $saved['label']), null, 'mesgs');
		$uploads = $_FILES['attachments']['name'] ?? array();
		if (array_filter(is_array($uploads) ? $uploads : array()) || GETPOST('fwdparts', 'array') || GETPOST('dbfile', 'array')) {
			setEventMessages($langs->trans('ConvomailTemplateNoFiles'), null, 'warnings');
		}
	} else {
		setEventMessages($langs->trans('ConvomailTemplateNotSaved', $saved['error']), null, 'errors');
	}
	if ($cmajax) {
		$events = convomail_take_event_messages();
		header('Content-Type: application/json; charset=UTF-8');
		print json_encode(array(
			'ok' => ($saved['id'] > 0),
			'messages' => array_merge($events['mesgs'], $events['warnings']),
			'errors' => $events['errors'],
			'template' => array('id' => $saved['id'], 'label' => $saved['label'], 'new' => $saved['new']),
		));
		$db->close();
		exit;
	}
	// Without the script the page comes back with what was typed (files have to be added again)
}

if (in_array($action, array('send', 'sendlater', 'savedraft'), true)) {
	$error = 0;
	$sending = ($action !== 'savedraft');	// a draft is saved as it is: no recipient or subject needed
	// Send later: a time in the future, within a year, read in the user's time zone
	$sendat = 0;
	if ($action === 'sendlater') {
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/', GETPOST('sendat', 'alphanohtml'), $reg)) {
			$sendat = (int) dol_mktime((int) $reg[4], (int) $reg[5], 0, (int) $reg[2], (int) $reg[3], (int) $reg[1], 'tzuserrel');
		}
		if ($sendat < dol_now() + 60 || $sendat > dol_now() + 366 * 86400) {
			setEventMessages($langs->trans('ConvomailSendLaterBadTime'), null, 'errors');
			$error++;
		}
		// Nothing would send it: refused rather than left waiting with nobody told
		$jobstate = $scheduler->jobState();
		if (!$jobstate['ok']) {
			setEventMessages($langs->trans('ConvomailSendLaterUnavailable').' '.$langs->trans($jobstate['reason']), null, 'errors');
			$error++;
		}
	}
	$linkedcount = 0;	// files picked from Dolibarr sent as share links
	$subject = is_string($subject) ? $subject : '';

	$account = new ConvomailAccount($db);
	if ($accountid <= 0 || $account->fetch($accountid) <= 0 || !$account->canSend($user) || (int) $account->status !== ConvomailAccount::STATUS_ENABLED) {
		setEventMessages($langs->trans('ConvomailErrorChooseAccount'), null, 'errors');
		$error++;
	}

	// Picked users join To / Cc / Bcc for sending and the event; the fields keep them apart if the form comes back.
	// An address already in an earlier field is not added again.
	$tousers = convomail_user_addresses($db, $sendtouser, $unknownto, $touserids, $sendto);
	$mailto = implode(', ', array_filter(array($sendto, $tousers)));
	$ccusers = convomail_user_addresses($db, $sendtoccuser, $unknowncc, $ccuserids, $mailto.', '.$sendtocc);
	$mailcc = implode(', ', array_filter(array($sendtocc, $ccusers)));
	$bccusers = convomail_user_addresses($db, $sendtobccuser, $unknownbcc, $bccuserids, $mailto.', '.$mailcc.', '.$sendtobcc);
	$mailbcc = implode(', ', array_filter(array($sendtobcc, $bccusers)));
	// Off by default: each copied user would get every such email on their own agenda. Never Bcc users: the event
	// hides its Bcc, but shows its attendees to everyone who can open it.
	$attendeeids = getDolGlobalInt('CONVOMAIL_USERS_AS_ATTENDEES') ? array_values(array_unique(array_merge($touserids, $ccuserids))) : array();
	foreach (array('MailToUsers' => $unknownto, 'MailToCCUsers' => $unknowncc, 'ConvomailBccToUsers' => $unknownbcc) as $label => $unknown) {
		if ($unknown) {
			setEventMessages($langs->trans('ConvomailNotAUser', $langs->transnoentitiesnoconv($label), implode(', ', $unknown)), null, 'errors');
			$error++;
		}
	}

	$recipients = array_merge(ConvomailMatcher::parseAddresses($mailto), ConvomailMatcher::parseAddresses($mailcc), ConvomailMatcher::parseAddresses($mailbcc));
	// At least one recipient in To, Cc or Bcc
	if (empty($recipients) && $sending) {
		setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('MailTo')), null, 'errors');
		$error++;
	}
	if (trim($subject) === '' && $sending) {
		setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('MailTopic')), null, 'errors');
		$error++;
	}

	$body = $message;
	if (!$editorishtml) {
		$body = dol_nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'));	// text exactly as typed, no markup
	}
	$subject = dol_string_nohtmltag($subject, 1);

	// Attachments: move uploads to a per-send temp dir
	$files = array();
	$upload_dir_tmp = $conf->convomail->dir_temp.'/'.((int) $user->id).'-'.dol_print_date(dol_now(), 'dayhourlog').'-'.mt_rand(1000, 9999);
	$upload = $_FILES['attachments'] ?? array();
	if (!$error && !empty($upload['name']) && is_array($upload['name'])) {
		dol_mkdir($upload_dir_tmp);
		foreach ($upload['name'] as $i => $name) {
			if ($name === '' || !empty($upload['error'][$i])) {
				continue;
			}
			$safename = dol_sanitizeFileName($name);
			$dest = $upload_dir_tmp.'/'.$safename;
			$moved = dol_move_uploaded_file($upload['tmp_name'][$i], $dest, 1, 0, $upload['error'][$i]);
			if (is_numeric($moved) && $moved > 0) {	// Returns 1 or 2 on success, an error string otherwise
				$files[] = array('path' => $dest, 'mime' => dol_mimetype($safename), 'name' => $safename);
			} else {
				setEventMessages($langs->trans('ErrorFailedToSaveFile').': '.$safename, null, 'errors');
				$error++;
			}
		}
	}

	// Forward or reply: attach the original attachments, and images of its text, that the user ticked
	if (!$error && $srcmessage) {
		$keep = GETPOST('fwdparts', 'array');
		foreach (array_merge($srcrenderer->attachments(), $srcrenderer->inlineImages()) as $att) {
			if (!in_array((string) $att['id'], $keep, true)) {
				continue;
			}
			$content = $srcclient->fetchPart($srcfolder, $srcuid, $att['id']);
			if ($content === false) {
				setEventMessages($langs->trans('ErrorFailedToSaveFile').': '.$att['name'], null, 'errors');
				$error++;
				continue;
			}
			dol_mkdir($upload_dir_tmp);
			$safename = dol_sanitizeFileName(convomail_part_filename($att));
			file_put_contents($upload_dir_tmp.'/'.$safename, $content['data']);
			dolChmod($upload_dir_tmp.'/'.$safename);
			// Same antivirus check as uploads and the filer
			if (!convomail_virus_free($upload_dir_tmp.'/'.$safename, $safename)) {
				$error++;
				continue;
			}
			$files[] = array('path' => $upload_dir_tmp.'/'.$safename, 'mime' => $att['type'] ?: dol_mimetype($safename), 'name' => $safename);
		}
	}

	// Files picked from Dolibarr (Document Browser): checked again, copied (resized if set up), and the largest ones
	// sent as share links when everything together is over its size limit. Uploads and forwarded parts always attach.
	$dbkeys = array();
	if ($docbrowser) {
		foreach ((array) GETPOST('dbfile', 'array') as $k) {
			if (is_string($k) && preg_match('/^[A-Za-z0-9_-]+$/', $k)) {
				$dbkeys[] = $k;
			}
		}
	}
	if (!$error && $dbkeys) {
		$langs->load('docbrowser@docbrowser');
		/** @var array<int,array<string,mixed>> $picked */
		$picked = array();
		foreach (array_unique($dbkeys) as $k) {
			$f = $docbrowser->resolve($k, $user);
			$copy = $f ? $docbrowser->copyForMail($f, $upload_dir_tmp) : null;
			if (!$copy) {
				setEventMessages($langs->trans($f ? 'DocBrowserCopyFailed' : 'DocBrowserFileRefused', ($f && is_string($f['name'] ?? null)) ? $f['name'] : ''), null, 'errors');
				$error++;
				break;
			}
			$copy['resolved'] = $f;
			$picked[] = $copy;
		}
		if (!$error) {
			$otherbytes = 0;
			foreach ($files as $file) {
				$otherbytes += (int) dol_filesize($file['path']);
			}
			// A draft keeps the files themselves: links are made when it is sent
			/** @var array{attach:array<int,array<string,mixed>>,link:array<int,array<string,mixed>>} $split */
			$split = ($action === 'send') ? DocBrowserService::split($picked, $otherbytes) : array('attach' => $picked, 'link' => array());
			foreach ($split['attach'] as $copy) {
				$files[] = array('path' => $copy['path'], 'mime' => $copy['mime'], 'name' => $copy['name']);
			}
			if ($split['link']) {
				$links = $docbrowser->shareLinks(array_column($split['link'], 'resolved'), $user);
				if (count($links) < count($split['link'])) {
					setEventMessages($langs->trans('DocBrowserSomeLinksFailed'), $docbrowser->errors, 'errors');
					$error++;
				} else {
					$body = convomail_insert_before_signature($body, DocBrowserService::linksBlock($links, true));
					$linkedcount = count($links);
				}
			}
		}
	}

	// The record's main document (its PDF), when ticked: found again here, never taken from the form
	if (!$error && $maindocticked && $maindoc) {
		$files[] = array('path' => $maindoc['path'], 'mime' => $maindoc['mime'], 'name' => $maindoc['name']);
	}

	if (!$error && $action !== 'send') {
		// Into the account's Drafts folder, replacing the draft this form was opened from or last saved as; the form's
		// context goes with it, so it reopens on the same third party and project. Send later saves it there too.
		$context = array_filter(array(
			'socid' => $socid, 'projectid' => $projectid, 'origin' => $origin, 'originid' => $originid, 'contactid' => $contactid,
			'replyto' => $replyto, 'inreplyto' => $inreplyto, 'receipt' => $readreceipt, 'track' => $trackopens,
		));
		$transport = new ConvomailTransport($db);
		$raw = $transport->buildRaw($account, array(
			'to' => $mailto, 'cc' => $mailcc, 'bcc' => $mailbcc, 'subject' => $subject, 'body' => $body, 'files' => $files,
			'in_reply_to' => $inreplyto, 'upload_dir_tmp' => $upload_dir_tmp, 'read_receipt' => $readreceipt,
			'context' => $context,
		));
		$replace = convomail_draft_target($db, $user, $draftaccountid, $draftfolder, $draftuid);
		// The draft replaced is no longer the email that was scheduled (only a draft this user may replace)
		if ($replace) {
			$scheduler->cancelForDraft($user, (int) $replace[0]->id, $replace[1], $replace[2]);
		}
		$stored = ($raw !== '') ? $transport->store($account, $raw, $replace) : null;
		if (is_dir($upload_dir_tmp)) {
			dol_delete_dir_recursive($upload_dir_tmp);
		}
		if ($stored && $action === 'sendlater') {
			$draftmsgid = preg_match('/^Message-ID:\s*<?([^>\r\n]+)>?/mi', $raw, $reg) ? trim($reg[1]) : '';
			$scheduled = ($stored['uid'] > 0 && $draftmsgid !== '')
				? $scheduler->schedule($user, $account, $stored['folder'], (int) $stored['uid'], $draftmsgid, $sendat, $subject, implode(', ', array_filter(array($mailto, $mailcc, $mailbcc))))
				: -1;
			if ($scheduled > 0) {
				setEventMessages($langs->trans('ConvomailSendLaterDone', dol_print_date($sendat, 'dayhour', 'tzuserrel'), $stored['folder'], $account->email), null, 'mesgs');
				header('Location: '.($backtopage !== '' ? $backtopage : convomail_back_url($socid, $projectid, $replyto, (int) $account->id)));
				exit;
			}
			// Saved, but not scheduled: the draft stays, and the form shows it
			setEventMessages($langs->trans('ConvomailSendLaterFailed', $scheduler->error), null, 'errors');
			$draftaccountid = (int) $account->id;
			$draftfolder = $stored['folder'];
			$draftuid = $stored['uid'];
			$stored = null;
		} elseif ($stored) {
			setEventMessages($langs->trans('ConvomailDraftSaved', $stored['folder'], $account->email), null, 'mesgs');
			$draftaccountid = (int) $account->id;
			$draftfolder = $stored['folder'];
			$draftuid = $stored['uid'];
		} else {
			setEventMessages($langs->trans('ConvomailDraftNotSaved', $transport->error), $transport->errors, 'errors');
		}
		if ($cmajax) {
			// The form stays as it is (with its files): the script shows the messages and keeps the new draft's place
			$events = convomail_take_event_messages();
			header('Content-Type: application/json; charset=UTF-8');
			print json_encode(array(
				'ok' => (bool) $stored,
				'messages' => array_merge($events['mesgs'], $events['warnings']),
				'errors' => $events['errors'],
				'draft' => array('accountid' => $draftaccountid, 'folder' => $draftfolder, 'uid' => $draftuid),
			));
			$db->close();
			exit;
		}
		if ($stored && $stored['uid'] > 0) {
			// Without the script: open the saved draft to go on with it
			$back = array('mode' => 'draft', 'accountid' => (int) $account->id, 'srcaccountid' => (int) $account->id,
				'folder' => $stored['folder'], 'uid' => $stored['uid']);
			header('Location: '.dol_buildpath('/convomail/compose.php', 1).'?'.http_build_query(array_filter($back)));
			exit;
		}
		$error++;
	} elseif (!$error) {
		$matcher = new ConvomailMatcher($db);
		$match = $matcher->matchRecipients($recipients);
		if (empty($socid) && $match['socid'] > 0) {
			$socid = $match['socid'];
		}
		$contactids = array_keys($match['contacts']);
		if ($contactid > 0 && !in_array($contactid, $contactids)) {
			$contactids[] = $contactid;
		}

		$trackid = ConvomailTransport::buildTrackId(array(
			'projectid' => $projectid,
			'origin'    => $origin,
			'originid'  => $originid,
			'socid'     => $socid,
			'contactid' => !empty($contactids) ? $contactids[0] : 0,
		));

		$trackkey = $trackopens ? ConvomailTracker::newKey() : '';

		$transport = new ConvomailTransport($db);
		$result = $transport->send($account, array(
			'to'             => $mailto,
			'cc'             => $mailcc,
			'bcc'            => $mailbcc,
			'subject'        => $subject,
			'body'           => $body,
			'files'          => $files,
			'trackid'        => $trackid,
			'in_reply_to'    => $inreplyto,
			'upload_dir_tmp' => $upload_dir_tmp,
			'read_receipt'   => $readreceipt,
			'track_key'      => $trackkey,
		), $user);

		if ($result < 0) {
			setEventMessages($transport->error, $transport->errors, 'errors');
			$error++;
		} else {
			$eventid = $logger->logSent($user, $account, array(
				'msgid'       => $transport->msgid,
				'in_reply_to' => $inreplyto,
				'subject'     => $subject,
				'body'        => convomail_strip_data_images($body),
				'to'          => $mailto,
				'cc'          => $mailcc,
				'bcc'         => $mailbcc,
				'socid'       => $socid,
				'contactids'  => $contactids,
				'userids'     => $attendeeids,
				'projectid'   => $projectid,
				'origin'      => $origin,
				'originid'    => $originid,
				'files'       => $files,
				'sent_folder' => $transport->sentFolder,
				'sent_uid'    => $transport->sentUid,
				'read_receipt' => $readreceipt,
				'track_key'   => $trackkey,
			));

			if (is_dir($upload_dir_tmp)) {
				dol_delete_dir_recursive($upload_dir_tmp);
			}
			// Sent: the draft it came from is no longer needed
			$sentdraft = convomail_draft_target($db, $user, $draftaccountid, $draftfolder, $draftuid);
			if ($sentdraft) {
				$scheduler->cancelForDraft($user, (int) $sentdraft[0]->id, $sentdraft[1], $sentdraft[2]);
				ConvomailTransport::deleteDraft($sentdraft[0], $sentdraft[1], $sentdraft[2]);
			}

			if ($eventid < 0) {
				// The mail left; only the logging failed. Say so plainly.
				setEventMessages($langs->trans('ConvomailSentButNotLogged', $logger->error), $logger->errors, 'warnings');
				$eventid = 0;
			} else {
				setEventMessages($langs->trans('ConvomailSentAndLogged', $mailto), null, 'mesgs');
			}
			if (!empty($transport->warnings)) {
				setEventMessages(null, $transport->warnings, 'warnings');
			}
			if (!empty($linkedcount)) {
				setEventMessages($langs->trans('DocBrowserSentAsLinks', $linkedcount), null, 'warnings');
			}

			header('Location: '.($backtopage !== '' ? $backtopage : convomail_back_url($socid, $projectid, $eventid, (int) $account->id)));
			exit;
		}
	}

	if (is_dir($upload_dir_tmp)) {
		dol_delete_dir_recursive($upload_dir_tmp);
	}
	if ($cmajax) {
		// A draft that could not be saved (no account, unknown user...): the messages go back to the script
		$events = convomail_take_event_messages();
		header('Content-Type: application/json; charset=UTF-8');
		print json_encode(array('ok' => false, 'messages' => array(), 'errors' => $events['errors']));
		$db->close();
		exit;
	}
	$action = 'retry';
}


/*
 * View
 */

$form = new Form($db);
$formproject = new FormProjets($db);

convomail_scheduled_notices($db, $user);
llxHeader(convomail_assets(array('/convomail/css/convomail.css'), array('/convomail/js/convomail-compose.js')), $langs->trans('ComposeEmail'), '', '', 0, 0, '', '', '', 'mod-convomail page-compose');

// The title says what the page was opened for: a draft to finish, a new email from a template, a reply
$titles = array('draft' => 'ConvomailEditDraft', 'template' => 'ConvomailFromTemplate', 'asnew' => 'ConvomailEditAsNew', 'reply' => 'ConvomailReply', 'replyall' => 'ConvomailReplyAll', 'forward' => 'ConvomailForward');
$title = ($srcmessage && isset($titles[$mode])) ? $titles[$mode] : ($replyevent ? 'ConvomailReply' : 'ComposeEmail');
print load_fiche_titre($langs->trans($title), '', 'email');
if ($unscheduled) {
	print '<div class="info">'.img_picto('', 'fa-clock', 'class="pictofixedwidth"').dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailSendLaterUnscheduled', dol_print_date($unscheduled->date_send, 'dayhour', 'tzuserrel'))).'</div>';
}

if (empty($accounts)) {
	print '<div class="warning">'.$langs->trans('ConvomailNoAccountYet').' ';
	print '<a href="'.dol_buildpath('/convomail/user_accounts.php', 1).'?id='.$user->id.'&action=create&token='.newToken().'">'.$langs->trans('ConvomailNewAccount').'</a></div>';
	llxFooter();
	$db->close();
	exit;
}

$accountoptions = array();
$defaultaccountid = 0;
foreach ($accounts as $acc) {
	$accountoptions[$acc->id] = $acc->choiceLabel();
	if (!$defaultaccountid) {
		$defaultaccountid = $acc->id;	// own default account first, see fetchAllUsableBy()
	}
}

print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" enctype="multipart/form-data">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="send">';
print '<input type="hidden" name="origin" value="'.dol_escape_htmltag($origin).'">';
print '<input type="hidden" name="originid" value="'.((int) $originid).'">';
print '<input type="hidden" name="contactid" value="'.((int) $contactid).'">';
print '<input type="hidden" name="replyto" value="'.((int) $replyto).'">';
print '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($backtopage).'">';
// The draft to replace when saved again and to remove once sent (updated by the script after each Save draft)
print '<input type="hidden" name="draftaccountid" value="'.((int) $draftaccountid).'">';
print '<input type="hidden" name="draftfolder" value="'.dol_escape_htmltag($draftfolder).'">';
print '<input type="hidden" name="draftuid" value="'.((int) $draftuid).'">';
if ($srcmessage) {
	print '<input type="hidden" name="srcaccountid" value="'.((int) $srcaccountid).'">';
	print '<input type="hidden" name="folder" value="'.dol_escape_htmltag($srcfolder).'">';
	print '<input type="hidden" name="uid" value="'.((int) $srcuid).'">';
	print '<input type="hidden" name="mode" value="'.dol_escape_htmltag($mode).'">';
}

print '<table class="border centpercent tableforfieldcreate">';

print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans('MailFrom').'</td><td>';
print $form->selectarray('accountid', $accountoptions, $accountid ?: $defaultaccountid, 0, 0, 0, '', 0, 0, 0, '', 'minwidth300');
print '</td></tr>';

// Address suggestions while typing (ajax/addresses.php, js/convomail-compose.js)
$acattr = ' autocomplete="off" spellcheck="false" data-cm-addresses="'.dol_escape_htmltag(dol_buildpath('/convomail/ajax/addresses.php', 1))
	.'" data-cm-kinds="'.dol_escape_htmltag(json_encode(array('contact' => $langs->transnoentitiesnoconv('Contact'), 'thirdparty' => $langs->transnoentitiesnoconv('ThirdParty'), 'user' => $langs->transnoentitiesnoconv('User'), 'recent' => $langs->transnoentitiesnoconv('ConvomailRecentAddress')))).'"';
print '<tr><td class="fieldrequired">'.$langs->trans('MailTo').'</td><td><input type="text" name="sendto" class="quatrevingtpercent" value="'.dol_escape_htmltag($sendto).'"'.$acattr.'>';
print '<div class="cm-chips" id="cm-projectcontacts" data-url="'.dol_escape_htmltag(dol_buildpath('/convomail/ajax/projectcontacts.php', 1)).'" data-cc-label="'.dol_escape_htmltag($langs->trans('MailCC')).'" title="'.dol_escape_htmltag($langs->trans('ConvomailProjectContactsHelp')).'">';
$chipshown = array();
if ($projectid > 0) {
	foreach (convomail_project_contacts($db, $projectid) as $pc) {
		$chipshown[strtolower($pc['email'])] = 1;
		$addr = $pc['name'] !== '' ? $pc['name'].' <'.$pc['email'].'>' : $pc['email'];
		print '<span class="cm-chip" data-addr="'.dol_escape_htmltag($addr).'" title="'.dol_escape_htmltag($pc['role']).'">'.img_picto('', 'contact', 'class="pictofixedwidth"').dol_escape_htmltag($pc['name'] !== '' ? $pc['name'] : $pc['email']).'<a href="#" data-cc="1">'.dol_escape_htmltag($langs->trans('MailCC')).'</a></span>';
	}
}
print '</div>';
// The third party's address and its contacts, for the third party picked below (ajax/thirdpartycontacts.php when it changes)
print '<div class="cm-chips" id="cm-thirdpartycontacts" data-url="'.dol_escape_htmltag(dol_buildpath('/convomail/ajax/thirdpartycontacts.php', 1)).'" data-cc-label="'.dol_escape_htmltag($langs->trans('MailCC')).'" title="'.dol_escape_htmltag($langs->trans('ConvomailThirdPartyContactsHelp')).'">';
dol_include_once('/convomail/class/convomailtargets.class.php');
if ($socid > 0 && (new ConvomailTargets($db))->fetchVisible('societe', $socid, $user)) {
	preg_match_all('/[^\s<>,;"]+@[^\s<>,;"]+/', strtolower($sendto.','.$sendtocc.','.$sendtobcc), $m);
	$recipients = array_flip($m[0]);
	foreach (convomail_thirdparty_contacts($db, $user, $socid) as $tc) {
		if (isset($chipshown[strtolower($tc['email'])]) || isset($recipients[strtolower($tc['email'])])) {
			continue;	// already among the project's people, or already a recipient (e.g. from its email link)
		}
		$addr = $tc['name'] !== '' ? $tc['name'].' <'.$tc['email'].'>' : $tc['email'];
		print '<span class="cm-chip" data-addr="'.dol_escape_htmltag($addr).'" title="'.dol_escape_htmltag($tc['role'] !== '' ? $tc['role'] : $tc['email']).'">'.img_picto('', 'contact', 'class="pictofixedwidth"').dol_escape_htmltag($tc['name'] !== '' ? $tc['name'] : $tc['email']).'<a href="#" data-cc="1">'.dol_escape_htmltag($langs->trans('MailCC')).'</a></span>';
	}
}
print '</div></td></tr>';
// The user fields list employees only, and say when there are more than shown
$userattr = $acattr.' data-cm-only="user" data-cm-more="'.dol_escape_htmltag($langs->trans('ConvomailMoreUsers')).'"';
if ($withuserdest) {
	print '<tr><td>'.$langs->trans('MailToUsers').'</td><td><input type="text" name="sendtouser" class="quatrevingtpercent" value="'.dol_escape_htmltag($sendtouser).'"'.$userattr.'></td></tr>';
}
print '<tr><td>'.$langs->trans('MailCC').'</td><td><input type="text" name="sendtocc" class="quatrevingtpercent" value="'.dol_escape_htmltag($sendtocc).'"'.$acattr.'></td></tr>';
if ($withuserdest) {
	print '<tr><td>'.$langs->trans('MailToCCUsers').'</td><td><input type="text" name="sendtoccuser" class="quatrevingtpercent" value="'.dol_escape_htmltag($sendtoccuser).'"'.$userattr.'></td></tr>';
}
print '<tr><td>'.$langs->trans('MailCCC').'</td><td><input type="text" name="sendtobcc" class="quatrevingtpercent" value="'.dol_escape_htmltag($sendtobcc).'"'.$acattr.'></td></tr>';
if ($withuserdest) {
	print '<tr><td>'.$langs->trans('ConvomailBccToUsers').'</td><td><input type="text" name="sendtobccuser" class="quatrevingtpercent" value="'.dol_escape_htmltag($sendtobccuser).'"'.$userattr.'></td></tr>';
}

print '<tr><td>'.$langs->trans('ThirdParty').'</td><td>';
print img_picto('', 'company', 'class="pictofixedwidth"').$form->select_company($socid, 'socid', '', 1, 0, 0, array(), 0, 'minwidth300');
print '</td></tr>';

if (isModEnabled('project')) {
	print '<tr><td>'.$langs->trans('Project').'</td><td>';
	print img_picto('', 'project', 'class="pictofixedwidth"');
	print $formproject->select_projects(-1, $projectid, 'projectid', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'minwidth300');
	print '</td></tr>';
}

if ($origin && $originid > 0) {
	$originobject = fetchObjectByElement($originid, $origin);
	if (is_object($originobject) && method_exists($originobject, 'getNomUrl')) {
		print '<tr><td>'.$langs->trans('LinkedObject').'</td><td>'.$originobject->getNomUrl(1).'</td></tr>';
	}
}

// Templates: Dolibarr's email templates (filled in the text), the user's own included, the record's own type first and
// in the email's language when it is known; then those of the From mailbox's Templates folder, added by the script
// when it has some (opened as a new email, with its attachments). A reply keeps its subject.
$templates = convomail_email_templates($db, $user, ConvomailTemplates::typeFor($origintype), ConvomailTemplates::recipientLang($db, $originrecord, $socid));
$keepsubject = ($replyevent || ($srcmessage && !$copymode));
print '<tr id="cm-template-row"'.(empty($templates) ? ' class="hidden"' : '').'><td>'.$langs->trans('EMailTemplates').'</td><td>';
print '<select id="cm-template" class="flat minwidth300" data-url="'.dol_escape_htmltag(dol_buildpath('/convomail/ajax/template.php', 1)).'"';
print ' data-origin="'.dol_escape_htmltag($originrecord ? $origintype : '').'" data-originid="'.($originrecord ? (int) $originrecord->id : 0).'"';
print ' data-plain="'.($editorishtml ? 0 : 1).'" data-keepsubject="'.($keepsubject ? 1 : 0).'"';
print ' data-compose="'.dol_escape_htmltag(dol_buildpath('/convomail/compose.php', 1)).'"';
print ' data-dolibarr-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailDolibarrTemplates')).'"';
print ' data-mailbox-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailMailboxTemplates')).'"';
print ' data-confirm="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailTemplateReplaces')).'">';
print '<option value="">'.dol_escape_htmltag($langs->trans('ConvomailChooseTemplate')).'</option>';
if (!empty($templates)) {
	print '<optgroup label="'.dol_escape_htmltag($langs->trans('ConvomailDolibarrTemplates')).'" data-dolibarr="1">';
	foreach ($templates as $tid => $tlabel) {
		print '<option value="'.((int) $tid).'">'.dol_escape_htmltag($tlabel).'</option>';
	}
	print '</optgroup>';
}
print '</select></td></tr>';

print '<tr><td class="fieldrequired">'.$langs->trans('MailTopic').'</td><td><input type="text" name="subject" class="quatrevingtpercent" value="'.dol_escape_htmltag($subject ?? '').'"></td></tr>';

print '<tr><td>'.$langs->trans('MailFile').'</td><td>';
// The original message's attachments: ticked for a forward, offered unticked for a reply. Then the images of its
// text: a forward keeps those it could put in the quote in place (unticked here, to not send them twice) and ticks
// the others (too large, SVG) so they are not lost; a reply offers them unticked
if ($srcmessage) {
	$keep = ($action == '') ? null : GETPOST('fwdparts', 'array');
	// A draft, a template or a copy is sent as it is: like a forward, its attachments are ticked
	$likeforward = ($mode === 'forward' || $copymode);
	$groupsuffix = $copymode ? 'Copy' : ($mode === 'forward' ? 'Forward' : 'Reply');
	$groups = array(
		array('ConvomailOriginalAttachments'.$groupsuffix, $srcrenderer->attachments(), false),
		array('ConvomailOriginalImages'.$groupsuffix, $srcrenderer->inlineImages(), true),
	);
	foreach ($groups as $group) {
		if (empty($group[1])) {
			continue;
		}
		print '<div class="opacitymedium">'.$langs->trans($group[0]).'</div>';
		foreach ($group[1] as $att) {
			$name = convomail_part_filename($att);
			$intext = $group[2] && in_array(strtolower((string) $att['cid']), $srcrenderer->embeddedCids, true);
			$default = $likeforward && !$intext;
			$checked = ($keep === null) ? $default : in_array((string) $att['id'], $keep, true);
			print '<label class="marginrightonly"><input type="checkbox" name="fwdparts[]" value="'.dol_escape_htmltag($att['id']).'"'.($checked ? ' checked' : '').'> '.img_mime($name, '', 'pictofixedwidth').dol_escape_htmltag($name);
			print (!empty($att['size']) ? ' <span class="opacitymedium">'.dol_print_size((int) $att['size'], 1, 1).'</span>' : '');
			if ($group[2] && $likeforward) {
				print ' <span class="opacitymedium">('.$langs->trans($intext ? 'ConvomailImageKeptInText' : 'ConvomailImageNotInText').')</span>';
			}
			print '</label><br>';
		}
	}
}
// The record's main document (its PDF), ticked when the template joins files, as on the record's own form
if ($maindoc && $originrecord) {
	print '<div class="opacitymedium">'.$langs->trans('ConvomailRecordDocument', dol_escape_htmltag((string) $originrecord->ref)).'</div>';
	print '<label class="marginrightonly"><input type="checkbox" name="maindoc" id="cm-maindoc" value="1"'.($maindocticked ? ' checked' : '').'> '.img_mime($maindoc['name'], '', 'pictofixedwidth').dol_escape_htmltag($maindoc['name']);
	print ' <span class="opacitymedium">'.dol_print_size($maindoc['size'], 1, 1).'</span></label><br>';
}
// Files from the computer: the script turns the bare field into a button and a chip per file (added across picks,
// removable, dropped files too); without it, the browser's own field
$uploadlimit = convomail_upload_limit();
print '<input type="file" name="attachments[]" id="cm-upload" multiple>';
print ' <button type="button" class="button smallpaddingimp" id="cm-upload-btn" hidden>'.img_picto('', 'fa-paperclip', 'class="pictofixedwidth"').$langs->trans('ConvomailAttachFiles').'</button>';
print '<div id="cm-uploads" class="cm-dbfiles" data-max="'.$uploadlimit.'" data-remove="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailRemoveFile')).'"';
print ' data-overlimit="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailUploadOverLimit', $uploadlimit ? dol_print_size($uploadlimit, 1, 1) : '')).'"';
print ' data-drop="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailDropFiles')).'" data-drop-inline="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailDropImagesInline')).'"></div>';
if ($docbrowser) {
	// After a failed send, the files picked before are shown again
	$repicked = array();
	foreach ($dbkeys ?? array() as $k) {
		$f = $docbrowser->resolve($k, $user);
		if ($f) {
			$repicked[] = DocBrowserService::publicItem($f);
		}
	}
	$langs->load('docbrowser@docbrowser');
	print ' <button type="button" class="button smallpaddingimp" id="cm-docbrowser">'.$langs->trans('DocBrowserAddFromDolibarr').'</button>';
	print '<div id="cm-dbfiles" class="cm-dbfiles" data-files="'.dol_escape_htmltag(json_encode($repicked)).'" data-remove="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DocBrowserRemove')).'" data-overlimit="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailDocBrowserOverLimit', price2num(getDolGlobalString('DOCBROWSER_MAX_ATTACH_MB', '10')).' MB')).'"></div>';
	print ActionsDocBrowser::assetTags();
}
print '</td></tr>';

print '<tr><td>'.$langs->trans('ConvomailReceipts').'</td><td>';
print '<label class="marginrightonly"><input type="checkbox" name="read_receipt" value="1"'.($readreceipt ? ' checked' : '').'> '.$langs->trans('ConvomailRequestReadReceipt').'</label>';
print $form->textwithpicto('', $langs->trans('ConvomailRequestReadReceiptHelp'));
if ($trackingavailable) {
	print '<br><label class="marginrightonly"><input type="checkbox" name="track_opens" value="1"'.($trackopens ? ' checked' : '').'> '.$langs->trans('ConvomailTrackOpens').'</label>';
	print $form->textwithpicto('', $langs->trans('ConvomailTrackOpensHelp'));
}
print '</td></tr>';

// AI writing tools of core's AI module (provider and prompts from its setup), on the text above the signature and quote.
// Its rephrase styles and summary lengths exist since Dolibarr 22: no AI tools before
if (isModEnabled('ai') && $editorishtml) {
	require_once DOL_DOCUMENT_ROOT.'/ai/lib/ai.lib.php';
}
if (isModEnabled('ai') && $editorishtml && function_exists('getListForAIRephraseStyle') && function_exists('getListForAISummarize')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formadmin.class.php';
	$langs->load('other');
	if ($quotedhtml === '' && (($srcmessage && !$copymode) || $replyevent)) {
		$quotedhtml = $srcmessage ? $srcrenderer->cleanBody(false, true) : ConvomailRenderer::purify((string) $replyevent->note_private);
	}
	$aiquote = dol_trunc(trim(dol_string_nohtmltag($quotedhtml, 2)), 8000, 'right', 'UTF-8', 1);
	$aiattrs = array(
		'url' => DOL_URL_ROOT.'/ai/ajax/generate_content.php?token='.currentToken(),
		'mode' => (($srcmessage && !$copymode) || $replyevent) ? ($mode === 'forward' ? 'forward' : 'reply') : 'new',
		'intro' => $intro,
		'quote' => $aiquote,
		'wait' => $langs->transnoentitiesnoconv('ConvomailAiWorking'),
		'empty' => $langs->transnoentitiesnoconv('ConvomailAiNothingToChange'),
		'done' => $langs->transnoentitiesnoconv('ConvomailAiDone'),
		'undo' => $langs->transnoentitiesnoconv('ConvomailAiUndo'),
	);
	print '<tr><td colspan="2" class="cm-ai">';
	print '<a href="#" id="cm-ai-toggle" class="cm-ai-toggle classfortooltip" title="'.dol_escape_htmltag($langs->trans('ConvomailAiHelp')).'">'.img_picto('', 'ai', 'class="pictofixedwidth"').$langs->trans('ConvomailAiTools').'</a>';
	print '<div id="cm-ai-panel" class="cm-ai-panel hideobject"';
	foreach ($aiattrs as $k => $v) {
		print ' data-'.$k.'="'.dol_escape_htmltag($v, 0, 1).'"';	// keep line breaks (else they become a literal \n)
	}
	print '>';
	print '<div class="cm-ai-write"><textarea id="cm-ai-prompt" rows="2" class="centpercent" placeholder="'.dol_escape_htmltag($langs->trans($aiattrs['mode'] === 'new' ? 'ConvomailAiPromptNew' : 'ConvomailAiPromptReply')).'"></textarea>';
	print '<button type="button" id="cm-ai-write" class="button smallpaddingimp" disabled>'.$langs->trans('ConvomailAiWrite').'</button></div>';
	print '<div class="cm-ai-change"><span class="opacitymedium">'.$langs->trans('ConvomailAiChangeText').'</span> ';
	$styles = array();
	foreach (getListForAIRephraseStyle() as $k => $label) {
		$styles[$k] = is_string($label) ? $langs->trans($label) : '';
	}
	$lengths = array();
	foreach (getListForAISummarize() as $k => $label) {
		$lengths[$k] = is_string($label) ? $langs->trans($label) : '';
	}
	print $form->selectarray('cm_ai_rephrase', $styles, '', $langs->trans('RephraserByAI').'...', 0, 0, '', 0, 0, 0, '', 'minwidth200 cm-ai-select', 1);
	print ' '.$form->selectarray('cm_ai_summarize', $lengths, '', $langs->trans('SummarizeByAI').'...', 0, 0, '', 0, 0, 0, '', 'minwidth200 cm-ai-select', 1);
	print ' '.(new FormAdmin($db))->select_language('', 'cm_ai_translate', 0, array(), $langs->trans('TranslateByAI').'...', 0, 0, 'minwidth200 cm-ai-select');
	print '</div>';
	print '<div id="cm-ai-status" class="cm-ai-status hideobject"></div>';
	print '</div>';
	print '</td></tr>';
}

print '<tr><td colspan="2">';
$editor = new DolEditor('message', $message, '', 360, 'dolibarr_mailings', 'In', true, true, $editorishtml, 20, '90%');
// The editor's content filter keeps only what its toolbar can make, so it would drop the reply quote (blockquote),
// the line breaks of quoted plain-text mail (white-space) and the signature/quote markers. Core's own extras first.
$allowedcontent = 'a[target];section[contenteditable,id];div{background-color,color,display,float,height,margin,margin-top,margin-bottom,padding,width,border-top-left-radius,border-top-right-radius,box-shadow,white-space,word-wrap}(convomail-signature,convomail-quote);blockquote{margin,margin-left,border-left,padding-left}';
print $editor->Create(1, '', $allowedcontent);
print '</td></tr>';

print '</table>';

// Send and Cancel. Save draft (Drafts folder of the From account) and Save as template (the user's own Dolibarr
// email template) sit in a core dropdown, so a stray click doesn't save: the same markup as dolGetButtonAction's
// grouped actions, opened and placed by core's own handler on .butAction.dropdown-toggle (lib_head.js.php). The
// items post in the background when the script runs (js/convomail-compose.js), so the form and its files stay.
// Send comes first: Enter in a field sends.
print '<div class="center cm-compose-buttons" data-saving="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailSaving')).'">';
print $form->buttonsSaveCancel('Send', '', array(), true);
print '<div class="dropdown inline-block dropdown-holder">';
print '<a class="dropdown-toggle butAction" data-toggle="dropdown" title="'.dol_escape_htmltag($langs->trans('ConvomailSendMore')).'">'.$langs->trans('ConvomailSaveMenu').'</a>';
// butAction anchors, not dropdown-items: core's grouped buttons (Create on an order) render their entries the
// same way, and the theme's .dropdown-content .butAction rules give them the full-size look and hover
print '<div class="dropdown-content">';
// Send later only where Dolibarr's scheduled jobs will send it (ConvomailScheduler::jobState())
$sendlaterok = $scheduler->jobState()['ok'];
if ($sendlaterok) {
	print '<a class="butAction" href="#" data-cmlater="1" title="'.dol_escape_htmltag($langs->trans('ConvomailSendLaterHelp')).'">'.$langs->trans('ConvomailSendLater').'</a>';
}
print '<a class="butAction" href="#" data-cmsave="draft" title="'.dol_escape_htmltag($langs->trans('ConvomailSaveDraftHelp')).'">'.$langs->trans('ConvomailSaveDraft').'</a>';
print '<a class="butAction" href="#" data-cmsave="template" title="'.dol_escape_htmltag($langs->trans('ConvomailSaveTemplateHelp')).'">'.$langs->trans('ConvomailSaveTemplate').'</a>';
print '</div>';
print '</div>';
print $form->buttonsSaveCancel('', 'Cancel', array(), true);
print '<div id="cm-save-status" class="cm-save-status" role="status" aria-live="polite"></div>';
// Undo send, and the checks before sending (an attachment mentioned but missing, many visible recipients): set up in
// Convomail setup, run by js/convomail-compose.js; the texts are plain (the script shows them as text)
$checktexts = array();
foreach (array('UndoSending', 'Undo', 'SendNow', 'Undone', 'CheckAttachment', 'CheckRecipients', 'SendAnyway', 'GoBack', 'NotSentYet') as $k) {
	$checktexts[$k] = $langs->transnoentitiesnoconv('Convomail'.$k, '%s');	// the script puts the number in
}
print '<div id="cm-sendchecks" hidden data-undo="'.convomail_undo_seconds().'" data-checkattach="'.(getDolGlobalString('CONVOMAIL_CHECK_ATTACHMENT', '1') !== '0' ? 1 : 0).'"';
print ' data-visiblemax="'.convomail_visible_recipients_max().'" data-intro="'.dol_escape_htmltag($intro).'" data-texts="'.dol_escape_htmltag(json_encode($checktexts)).'"></div>';
// Send later: a date and time in the user's time zone (tomorrow 08:00 to start with); the email waits in Drafts
$openlater = ($action === 'retry' && GETPOST('sendlater', 'alpha') !== '');	// back with an error: still open
if ($sendlaterok) {
	print '<div id="cm-sendlater" class="cm-sendlater"'.($openlater ? '' : ' hidden').'>';
	print '<label for="cm-sendat">'.$langs->trans('ConvomailSendLaterAt').'</label> ';
	$sendatvalue = GETPOST('sendat', 'alphanohtml');
	if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $sendatvalue)) {
		$sendatvalue = dol_print_date(dol_now() + 86400, '%Y-%m-%d', 'tzuserrel').'T08:00';
	}
	print '<input type="datetime-local" id="cm-sendat" name="sendat"'.($openlater ? '' : ' disabled').' value="'.dol_escape_htmltag($sendatvalue).'" min="'.dol_escape_htmltag(dol_print_date(dol_now() + 120, '%Y-%m-%dT%H:%M', 'tzuserrel')).'"> ';
	print '<input type="submit" class="butAction" name="sendlater" value="'.dol_escape_htmltag($langs->trans('ConvomailSendLaterButton')).'"> ';
	print '<a href="#" class="cm-sendlater-close">'.$langs->trans('Cancel').'</a>';
	print '<div class="opacitymedium small">'.$langs->trans('ConvomailSendLaterNote').'</div>';
	print '</div>';
}
print '</div>';
print '</form>';

llxFooter();
$db->close();
