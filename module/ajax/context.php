<?php
/* Copyright (C) 2026 DPG Supply
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    ajax/context.php
 * \ingroup convomail
 * \brief   Context panel of a message (fragment): the Dolibarr records around it (docs/CONTEXT-PANEL.md)
 *
 * GET parameters: accountid, folder, uid
 * POST action=setpanel, show=on|off (token): the user's choice to show the panel; JSON {ok}
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

$res = 0;
if (file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res && file_exists("../../../../main.inc.php")) {
	$res = @include "../../../../main.inc.php";
}
if (!$res) {
	http_response_code(500);
	exit;
}

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

dol_include_once('/convomail/class/convomailview.class.php');
dol_include_once('/convomail/class/convomailcontext.class.php');
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';

$action    = GETPOST('action', 'aZ09');
$accountid = GETPOSTINT('accountid');
$folder    = GETPOST('folder', 'restricthtml');
$uid       = GETPOSTINT('uid');

if (!isModEnabled('convomail') || !$user->hasRight('convomail', 'account', 'read') || !empty($user->socid) || !convomail_context_available()) {
	httponly_accessforbidden('Forbidden', 403);
}

/*
 * Actions
 */

// Show or hide the panel, remembered for the user (×, the toolbar button)
if ($action === 'setpanel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$show = GETPOST('show', 'aZ09');
	$result = dol_set_user_param($db, $conf, $user, array('CONVOMAIL_CONTEXT_PANEL' => $show === 'on' ? 'on' : 'off'));
	convomail_json(array('ok' => $result > 0));
}

/*
 * View
 */

$account = convomail_get_usable_account($db, $user, $accountid);
if (!$account || $uid <= 0 || $folder === '') {
	httponly_accessforbidden('Forbidden', 403);
}

$langs->loadLangs(array('convomail@convomail', 'companies', 'projects'));
top_httphead('text/html');

$myemails = ConvomailView::myEmails($db, $user, $account);
convomail_release_session();

// The envelope and threading headers only: no text, not marked read again
$client = ConvomailMailboxCommon::newClient($account);
$envelopes = $client->envelopes($folder, array($uid));
$client->close();
if (empty($envelopes[$uid])) {
	http_response_code(404);
	print '<div class="cm-ctx-empty opacitymedium">'.dol_escape_htmltag($langs->trans('ConvomailMessageNotFound')).'</div>';
	$db->close();
	exit;
}
$message = $envelopes[$uid];
$message['msgid'] = ConvomailView::msgid($account, $folder, $uid, $message);

$context = new ConvomailContext($db);
$found = $context->collect($user, $message, $myemails);
print $context->html($found, $context->hookCards($found, (string) $message['msgid']));
$db->close();
