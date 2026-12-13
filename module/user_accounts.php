<?php
/* Copyright (C) 2026 DPG Supply
 * Copyright (C) 2026 Nick Fragoulis
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    user_accounts.php
 * \ingroup convomail
 * \brief   "Mail accounts" tab on the user card: add, edit, test and remove the user's mail accounts
 */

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
 * @var Translate $langs
 * @var User $user
 */
'@phan-var-force Conf $conf';
'@phan-var-force DoliDB $db';
'@phan-var-force Translate $langs';
'@phan-var-force User $user';

require_once DOL_DOCUMENT_ROOT.'/core/lib/usergroups.lib.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
dol_include_once('/convomail/class/convomailaccount.class.php');
dol_include_once('/convomail/class/hordemailboxclient.class.php');
dol_include_once('/convomail/class/convomailoauth.class.php');
dol_include_once('/convomail/lib/convomail.lib.php');

$langs->loadLangs(array('convomail@convomail', 'users', 'mails', 'admin'));

$id        = GETPOSTINT('id');
$accountid = GETPOSTINT('accountid');
$action    = GETPOST('action', 'aZ09');
$cancel    = GETPOST('cancel', 'alpha');

if (!isModEnabled('convomail')) {
	accessforbidden();
}

$object = new User($db);
if ($id <= 0 || $object->fetch($id, '', '', 1) <= 0) {
	accessforbidden();
}

// Own accounts need the "read" right; other users' accounts need "admin"
$permown   = ($user->id == $object->id) && $user->hasRight('convomail', 'account', 'read');
$permadmin = $user->hasRight('convomail', 'account', 'admin');
if (!$permown && !$permadmin) {
	accessforbidden();
}

$account = new ConvomailAccount($db);
if ($accountid > 0) {
	if ($account->fetch($accountid) <= 0 || (int) $account->fk_user !== (int) $object->id) {
		accessforbidden();
	}
}

/*
 * Actions
 */

if ($cancel) {
	$action = '';
}

if ($action == 'add') {
	$account = new ConvomailAccount($db);
	$account->fk_user = $object->id;
	convomail_account_from_post($account);
	$errors = convomail_account_check($account);
	if (empty($errors) && $account->create($user) > 0) {
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
		if ($account->isOAuth() && (int) $account->fk_user === (int) $user->id) {
			// Straight on to the provider's consent page
			header('Location: '.dol_buildpath('/convomail/oauth.php', 1).'?action=connect&accountid='.$account->id.'&token='.newToken());
			exit;
		}
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id.'&accountid='.$account->id.'&action=test&token='.newToken());
		exit;
	}
	setEventMessages($account->error, array_merge($errors, $account->errors), 'errors');
	$action = 'create';
}

if ($action == 'update' && $account->id > 0) {
	convomail_account_from_post($account);
	$errors = convomail_account_check($account);
	if (empty($errors) && $account->update($user) > 0) {
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
		exit;
	}
	setEventMessages($account->error, array_merge($errors, $account->errors), 'errors');
	$action = 'edit';
}

if ($action == 'confirm_delete' && GETPOST('confirm', 'alpha') == 'yes' && $account->id > 0) {
	if ($account->delete($user) > 0) {
		setEventMessages($langs->trans('RecordDeleted'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
		exit;
	}
	setEventMessages($account->error, $account->errors, 'errors');
}

if (convomail_filing_actions($action, $account, $user)) {
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
	exit;
}

// Unread indicator of the top bar: what is counted and where (per user)
if ($action == 'save_unread') {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
	dol_include_once('/convomail/class/convomailunread.class.php');
	dol_include_once('/convomail/class/convomailcombined.class.php');
	$mode = GETPOST('unread_mode', 'aZ09');
	$ids = array();
	$combined = array();
	foreach ((new ConvomailUnread($db))->mailboxes($object) as $boxid => $box) {
		if (in_array((string) $boxid, (array) GETPOST('unread_accounts', 'array'), true)) {
			$ids[] = (int) $boxid;
		}
		if (in_array((string) $boxid, (array) GETPOST('combined_accounts', 'array'), true)) {
			$combined[] = (int) $boxid;
		}
	}
	$params = array(
		ConvomailUnread::PARAM_MODE     => in_array($mode, array('off', 'all', 'contacts'), true) ? $mode : 'contacts',
		ConvomailUnread::PARAM_PREVIEW  => GETPOSTINT('unread_preview') ? 'yes' : 'no',
		// "none" when nothing is ticked, so the default (own mailboxes) does not come back
		ConvomailUnread::PARAM_ACCOUNTS => $ids ? implode(',', $ids) : 'none',
		ConvomailCombined::PARAM_ACCOUNTS => $combined ? implode(',', $combined) : 'none',
	);
	if (dol_set_user_param($db, $conf, $object, $params) > 0) {
		ConvomailUnread::clearCache($object);
		ConvomailCombined::clearCache($object);
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id.'#cm-unread-settings');
	exit;
}

// Context panel beside the open email: the user's own choice, or back to the setup default (an admin may set it for a user)
if ($action == 'save_context' && !GETPOST('cancel', 'alpha') && convomail_context_available()) {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
	$choice = GETPOST('context_panel', 'aZ09');
	$result = dol_set_user_param($db, $conf, $object, array('CONVOMAIL_CONTEXT_PANEL' => in_array($choice, array('on', 'off'), true) ? $choice : ''));
	setEventMessages($langs->trans($result > 0 ? 'SetupSaved' : 'Error'), null, $result > 0 ? 'mesgs' : 'errors');
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id.'#cm-context-settings');
	exit;
}

// Send later: the user takes back one of their own scheduled emails (it stays in Drafts)
if ($action == 'cancel_scheduled' && $_SERVER['REQUEST_METHOD'] === 'POST' && (int) $object->id === (int) $user->id) {
	dol_include_once('/convomail/class/convomailscheduler.class.php');
	$done = (new ConvomailScheduler($db))->cancel($user, GETPOSTINT('scheduledid'));
	setEventMessages($langs->trans($done ? 'ConvomailSendLaterCancelled' : 'Error'), null, $done ? 'mesgs' : 'errors');
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id.'#cm-scheduled');
	exit;
}

if (($action == 'test' || $action == 'detectsent') && $account->id > 0) {
	convomail_account_test($account, $user, $action == 'test');
	$action = '';
}

/*
 * View
 */

$form = new Form($db);

$title = $langs->trans('User').' - '.$langs->trans('MailAccounts');
llxHeader(convomail_assets(array('/convomail/css/convomail.css')), $title, '', '', 0, 0, '', '', '', 'mod-convomail page-user_accounts');

$head = user_prepare_head($object);
print dol_get_fiche_head($head, 'convomail', $langs->trans('User'), -1, 'user');

$linkback = '';
if ($user->hasRight('user', 'user', 'read') || $user->admin) {
	$linkback = '<a href="'.DOL_URL_ROOT.'/user/list.php?restore_lastsearch_values=1">'.$langs->trans('BackToList').'</a>';
}
dol_banner_tab($object, 'id', $linkback, $user->hasRight('user', 'user', 'read') || $user->admin);

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div>';
print dol_get_fiche_end();

if ($action == 'delete' && $account->id > 0) {
	print $form->formconfirm($_SERVER['PHP_SELF'].'?id='.$object->id.'&accountid='.$account->id, $langs->trans('ConvomailDeleteAccount'), $langs->trans('ConvomailConfirmDeleteAccount', $account->email), 'confirm_delete', '', 0, 1);
}

if ($action == 'create' || ($action == 'edit' && $account->id > 0)) {
	$iscreate = ($action == 'create');
	if ($iscreate && empty($account->imap_port)) {
		$account->imap_port = 993;
		$account->imap_encryption = 'ssl';
		$account->smtp_port = 587;
		$account->smtp_encryption = 'tls';
		$account->status = ConvomailAccount::STATUS_ENABLED;
		$account->email = $object->email;
		$account->login = $object->email;
		$account->label = $object->getFullName($langs);
	}

	print load_fiche_titre($iscreate ? $langs->trans('ConvomailNewAccount') : $langs->trans('ConvomailEditAccount'), '', 'email');

	print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'?id='.$object->id.($iscreate ? '' : '&accountid='.$account->id).'" autocomplete="off">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="'.($iscreate ? 'add' : 'update').'">';

	convomail_account_form_fields($account, $iscreate, $form);

	print $form->buttonsSaveCancel($iscreate ? 'Create' : 'Save');
	print '</form>';

	print convomail_account_form_script($iscreate);
} else {
	$list = $account->fetchAllForUser($object->id);
	$listerror = '';
	if (!is_array($list)) {
		$listerror = $account->error;
		$list = array();
	}

	$newbutton = dolGetButtonTitle($langs->trans('ConvomailNewAccount'), '', 'fa fa-plus-circle', $_SERVER['PHP_SELF'].'?id='.$object->id.'&action=create&token='.newToken());
	print load_fiche_titre($langs->trans('MailAccounts'), $newbutton, 'email');

	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td>'.$langs->trans('Email').'</td>';
	print '<td>'.$langs->trans('ConvomailImapHost').'</td>';
	print '<td>'.$langs->trans('ConvomailSmtpHost').'</td>';
	print '<td>'.$langs->trans('ConvomailAuthType').'</td>';
	print '<td>'.$langs->trans('ConvomailSentFolder').'</td>';
	print '<td>'.convomail_filing_title($form).'</td>';
	print '<td class="center">'.$langs->trans('Default').'</td>';
	print '<td class="center">'.$langs->trans('Status').'</td>';
	print '<td></td>';
	print '</tr>';

	if ($listerror !== '') {
		print '<tr class="oddeven"><td colspan="9"><div class="error">'.$langs->trans('ConvomailAccountsLoadError', dol_escape_htmltag($listerror)).'</div></td></tr>';
	} elseif (empty($list)) {
		print '<tr class="oddeven"><td colspan="9"><span class="opacitymedium">'.$langs->trans('ConvomailNoAccount').'</span></td></tr>';
	}
	$oauth = new ConvomailOAuth($db);
	$providers = ConvomailOAuth::providers();
	$oauthurl = dol_buildpath('/convomail/oauth.php', 1);
	foreach ($list as $acc) {
		$baseurl = $_SERVER['PHP_SELF'].'?id='.$object->id.'&accountid='.$acc->id.'&token='.newToken();
		$isowner = ((int) $acc->fk_user === (int) $user->id);
		print '<tr class="oddeven">';
		print '<td>'.dol_escape_htmltag($acc->label ? $acc->label.' <'.$acc->email.'>' : $acc->email).'</td>';
		print '<td>'.dol_escape_htmltag($acc->imap_host.':'.$acc->imap_port).'</td>';
		print '<td>'.dol_escape_htmltag($acc->smtp_host.':'.$acc->smtp_port).'</td>';
		print '<td class="nowraponall">';
		if ($acc->isOAuth()) {
			$code = ConvomailOAuth::providerOfApp((string) $acc->oauth_app);
			print dol_escape_htmltag($providers[$code]['label'] ?? (string) $acc->oauth_app).'<br>';
			$st = $oauth->status($acc);
			if (!$st['connected']) {
				print dolGetStatus($langs->trans('ConvomailOAuthStatusNone'), '', '', 'status8', 2);
			} elseif (!$st['refreshable'] && $st['expires'] && $st['expires'] < dol_now()) {
				print dolGetStatus($langs->trans('ConvomailOAuthStatusExpired'), '', '', 'status8', 2);
			} else {
				print dolGetStatus($langs->trans('ConvomailOAuthStatusOk'), '', '', 'status4', 2);
			}
			if ($isowner) {
				print ' <a class="button smallpaddingimp" href="'.dol_escape_htmltag($oauthurl.'?action=connect&accountid='.$acc->id.'&token='.newToken()).'">'.$langs->trans($st['connected'] ? 'ConvomailOAuthReconnectButton' : 'ConvomailOAuthConnectButton', $providers[$code]['label'] ?? '').'</a>';
			}
			if ($st['connected']) {
				print '<form method="POST" action="'.dol_escape_htmltag($oauthurl).'" class="inline-block">';
				print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="disconnect"><input type="hidden" name="accountid" value="'.((int) $acc->id).'">';
				print ' <button type="submit" class="button smallpaddingimp buttonDelete">'.$langs->trans('ConvomailOAuthDisconnectButton').'</button></form>';
			}
		} else {
			print $langs->trans('Password');
		}
		print '</td>';
		print '<td>'.dol_escape_htmltag($acc->sent_folder).'</td>';
		print '<td class="nowraponall">'.convomail_filing_cell($acc, $user, $_SERVER['PHP_SELF'].'?id='.$object->id).'</td>';
		print '<td class="center">'.($acc->is_default ? img_picto($langs->trans('Default'), 'on') : '').'</td>';
		print '<td class="center">'.$acc->getLibStatut(5).'</td>';
		print '<td class="right nowraponall">';
		print '<a class="editfielda marginrightonly" href="'.dol_escape_htmltag($baseurl.'&action=test').'">'.img_picto($langs->trans('ConvomailTestConnection'), 'technic', 'class="pictofixedwidth"').$langs->trans('ConvomailTestConnection').'</a> ';
		print '<a class="editfielda marginrightonly" href="'.dol_escape_htmltag($baseurl.'&action=detectsent').'">'.$langs->trans('ConvomailDetectSentFolder').'</a> ';
		print '<a class="editfielda marginrightonly" href="'.dol_escape_htmltag($baseurl.'&action=edit').'">'.img_edit().'</a>';
		print '<a class="marginleftonly" href="'.dol_escape_htmltag($baseurl.'&action=delete').'">'.img_delete().'</a>';
		print '</td>';
		print '</tr>';
	}
	print '</table>';
	print '</div>';
	print convomail_filing_explanation();

	// Send later: the user's own emails waiting in Drafts for their time, and those that could not be sent
	if ((int) $object->id === (int) $user->id) {
		dol_include_once('/convomail/class/convomailscheduler.class.php');
		$scheduler = new ConvomailScheduler($db);
		$scheduled = $scheduler->listForUser($user);
		if ($scheduled) {
			print '<div id="cm-scheduled">';
			print load_fiche_titre($langs->trans('ConvomailScheduledTitle'), '', 'fa-clock');
			// Emails still waiting while nothing will send them (jobs turned off, or the server stopped running them)
			$jobstate = $scheduler->jobState();
			$waiting = array_filter($scheduled, static function ($r) {
				return (int) $r->status === ConvomailScheduler::STATUS_WAITING;
			});
			if (!$jobstate['ok'] && $waiting) {
				print '<div class="warning">'.$langs->trans('ConvomailScheduledStuck').' '.$langs->trans($jobstate['reason']).'</div>';
			}
			print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
			print '<tr class="liste_titre"><td>'.$langs->trans('ConvomailSendLaterAt').'</td><td>'.$langs->trans('MailFrom').'</td><td>'.$langs->trans('MailTopic').'</td><td>'.$langs->trans('MailTo').'</td><td>'.$langs->trans('Status').'</td><td></td></tr>';
			foreach ($scheduled as $row) {
				$failed = ((int) $row->status === ConvomailScheduler::STATUS_FAILED);
				$late = $scheduler->isLate($row);
				$draftlink = dol_buildpath('/convomail/compose.php', 1).'?'.http_build_query(array('mode' => 'draft', 'accountid' => (int) $row->fk_account, 'srcaccountid' => (int) $row->fk_account, 'folder' => $row->draft_folder, 'uid' => (int) $row->draft_uid));
				print '<tr class="oddeven">';
				print '<td class="nowraponall">'.dol_print_date($row->date_send, 'dayhour', 'tzuserrel').'</td>';
				print '<td>'.dol_escape_htmltag($row->account_email).'</td>';
				print '<td>'.dol_escape_htmltag($row->subject).'</td>';
				print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag($row->recipients).'">'.dol_escape_htmltag($row->recipients).'</td>';
				print '<td>'.($failed ? '<span class="error" title="'.dol_escape_htmltag((string) $row->error).'">'.$langs->trans('ConvomailScheduledFailed').'</span><div class="small opacitymedium">'.dol_escape_htmltag(dol_trunc((string) $row->error, 120)).'</div>'
					: ($late ? '<span class="warning" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailScheduledLateHelp')).'">'.$langs->trans('ConvomailScheduledLate').'</span>'
					: $langs->trans((int) $row->status === ConvomailScheduler::STATUS_SENDING ? 'ConvomailScheduledSending' : 'ConvomailScheduledWaiting'))).'</td>';
				print '<td class="right nowraponall">';
				print '<a class="editfielda marginrightonly" href="'.dol_escape_htmltag($draftlink).'" title="'.dol_escape_htmltag($langs->trans('ConvomailScheduledOpenHelp')).'">'.img_edit().'</a>';
				if ((int) $row->status !== ConvomailScheduler::STATUS_SENDING) {
					print '<form method="POST" class="inline-block" action="'.dol_escape_htmltag($_SERVER['PHP_SELF'].'?id='.$object->id).'">';
					print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="cancel_scheduled"><input type="hidden" name="scheduledid" value="'.((int) $row->rowid).'">';
					print '<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans($failed ? 'ConvomailScheduledDismiss' : 'ConvomailScheduledCancel')).'">';
					print '</form>';
				}
				print '</td></tr>';
			}
			print '</table></div>';
			print '<div class="opacitymedium small">'.$langs->trans('ConvomailScheduledNote').'</div>';
			print '</div>';
		}
	}

	// Unread indicator of the top bar
	dol_include_once('/convomail/class/convomailunread.class.php');
	$boxes = (new ConvomailUnread($db))->mailboxes($object);
	$mode = ConvomailUnread::mode($object);
	print '<div id="cm-unread-settings">';
	print load_fiche_titre($langs->trans('ConvomailUnreadSettingsTitle'), '', 'fa-envelope');
	if (!ConvomailUnread::enabled()) {
		print '<div class="opacitymedium">'.$langs->trans('ConvomailUnreadDisabledByAdmin').'</div>';
	}
	print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF'].'?id='.$object->id).'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save_unread">';
	print '<table class="noborder centpercent">';
	print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans('ConvomailUnreadShow').'</td><td>';
	foreach (array('contacts' => 'ConvomailUnreadModeContacts', 'all' => 'ConvomailUnreadModeAll', 'off' => 'ConvomailUnreadModeOff') as $value => $label) {
		print '<label class="marginrightonly nowraponall"><input type="radio" name="unread_mode" value="'.$value.'"'.($mode === $value ? ' checked' : '').'> '.$langs->trans($label).'</label> ';
	}
	print '</td></tr>';
	print '<tr class="oddeven"><td>'.$langs->trans('ConvomailUnreadPreview').'</td><td>';
	print '<label><input type="checkbox" name="unread_preview" value="1"'.(ConvomailUnread::preview($object) ? ' checked' : '').'> '.$langs->trans('ConvomailUnreadPreviewHelp').'</label>';
	print '</td></tr>';
	print '<tr class="oddeven"><td class="tdtop">'.$langs->trans('ConvomailUnreadMailboxes').'</td><td>';
	if (empty($boxes)) {
		print '<span class="opacitymedium">'.$langs->trans('ConvomailNoAccount').'</span>';
	}
	foreach ($boxes as $boxid => $box) {
		$acc = $box['account'];
		print '<label class="nowraponall"><input type="checkbox" name="unread_accounts[]" value="'.((int) $boxid).'"'.($box['counted'] ? ' checked' : '').'> ';
		print dol_escape_htmltag($acc->label ? $acc->label.' — '.$acc->email : $acc->email);
		print $box['own'] ? '' : ' <span class="opacitymedium">('.$langs->trans('ConvomailSharedMailbox').')</span>';
		print '</label><br>';
	}
	print '<span class="opacitymedium">'.$langs->trans('ConvomailUnreadMailboxesHelp').'</span>';
	print '</td></tr>';
	// Combined Inbox: the mailboxes merged into one list (mailbox.php?view=combined)
	dol_include_once('/convomail/class/convomailcombined.class.php');
	print '<tr class="oddeven"><td class="tdtop">'.$langs->trans('ConvomailCombinedMailboxes').'</td><td>';
	foreach ((new ConvomailCombined($db))->choices($object) as $boxid => $box) {
		$acc = $box['account'];
		print '<label class="nowraponall"><input type="checkbox" name="combined_accounts[]" value="'.((int) $boxid).'"'.($box['counted'] ? ' checked' : '').'> ';
		print dol_escape_htmltag($acc->label ? $acc->label.' — '.$acc->email : $acc->email);
		print $box['own'] ? '' : ' <span class="opacitymedium">('.$langs->trans('ConvomailSharedMailbox').')</span>';
		print '</label><br>';
	}
	print '<span class="opacitymedium">'.$langs->trans('ConvomailCombinedMailboxesHelp').'</span>';
	print '</td></tr>';
	print '</table>';
	print '<div class="center margintoponly">'.$form->buttonsSaveCancel('Save', '', array(), true).'</div>';
	print '</form>';
	print '</div>';

	// Email links of other sites and apps: the browser's own choice (registerProtocolHandler), so for the user himself only
	if ((int) $object->id === (int) $user->id && $user->hasRight('convomail', 'message', 'send')) {
		print '<div id="cm-mailto-handler">';
		print load_fiche_titre($langs->trans('ConvomailMailtoHandlerTitle'), '', 'fa-at');
		print '<p>'.$langs->trans('ConvomailMailtoHandlerDesc').'</p>';
		print '<button type="button" class="button smallpaddingimp" id="cm-mailto-register" data-url="'.dol_escape_htmltag(dol_buildpath('/convomail/compose.php', 1).'?mailto=%s').'">'.$langs->trans('ConvomailMailtoHandlerButton').'</button>';
		print ' <span id="cm-mailto-result" class="opacitymedium" data-done="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailMailtoHandlerAsked')).'" data-unavailable="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailMailtoHandlerUnavailable')).'"></span>';
		print '<script nonce="'.getNonce().'">(function () {
			var btn = document.getElementById("cm-mailto-register"), out = document.getElementById("cm-mailto-result");
			btn.addEventListener("click", function () {
				try {
					navigator.registerProtocolHandler("mailto", btn.getAttribute("data-url"));
					out.textContent = out.getAttribute("data-done");
				} catch (e) {
					out.textContent = out.getAttribute("data-unavailable");
				}
			});
			if (!navigator.registerProtocolHandler || !window.isSecureContext) {
				btn.disabled = true;
				out.textContent = out.getAttribute("data-unavailable");
			}
		})();</script>';
		print '</div>';
	}

	// Context panel beside the open email (offered by the admin in Convomail setup)
	if (convomail_context_available()) {
		$choice = convomail_context_choice($object);
		$default = $langs->trans(getDolGlobalInt('CONVOMAIL_CONTEXT_PANEL_DEFAULT') ? 'ConvomailContextDefaultShown' : 'ConvomailContextDefaultHidden');
		print '<div id="cm-context-settings">';
		print load_fiche_titre($langs->trans('ConvomailContextPanel'), '', 'fa-columns');
		print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF'].'?id='.$object->id).'">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save_context">';
		print '<table class="noborder centpercent">';
		print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans('ConvomailContextPanelShow').'</td><td>';
		foreach (array('' => $langs->trans('ConvomailContextChoiceDefault', $default), 'on' => $langs->trans('ConvomailContextChoiceOn'), 'off' => $langs->trans('ConvomailContextChoiceOff')) as $value => $label) {
			print '<label class="marginrightonly nowraponall"><input type="radio" name="context_panel" value="'.$value.'"'.($choice === $value ? ' checked' : '').'> '.$label.'</label> ';
		}
		print '<br><span class="opacitymedium">'.$langs->trans('ConvomailContextPanelHelp').'</span>';
		print '</td></tr>';
		print '</table>';
		print '<div class="center margintoponly">'.$form->buttonsSaveCancel('Save', '', array(), true).'</div>';
		print '</form>';
		print '</div>';
	}
}

llxFooter();
$db->close();
