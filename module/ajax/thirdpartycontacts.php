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
 * \file    ajax/thirdpartycontacts.php
 * \ingroup convomail
 * \brief   A third party's address and its contacts, to suggest as recipients (compose chips). JSON.
 *
 * GET parameters: socid
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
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
 * @var DoliDB $db
 * @var User $user
 */
'@phan-var-force DoliDB $db';
'@phan-var-force User $user';

dol_include_once('/convomail/lib/convomail.lib.php');
dol_include_once('/convomail/class/convomailtargets.class.php');
$langs->load('companies');	// role label of the third party's own address

top_httphead('application/json');

$socid = GETPOSTINT('socid');
if (!isModEnabled('convomail') || !$user->hasRight('convomail', 'message', 'send')) {
	http_response_code(403);
	print json_encode(array());
	exit;
}
// Same check as opening the third party's card: module right, sales representative restriction, external users
if ($socid <= 0 || !(new ConvomailTargets($db))->fetchVisible('societe', $socid, $user)) {
	http_response_code(403);
	print json_encode(array());
	exit;
}

print json_encode(convomail_thirdparty_contacts($db, $user, $socid));
$db->close();
