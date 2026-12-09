<?php
// Dev fixture for the context panel: the thread and event cases of seed_mail.py, after records.php and once the
// mail account exists. In the Dolibarr container: php /tmp/context_links.php <proposal id> <invoice id>
//   - a link row for a reply "we sent" (msgid ctx-ourreply-1@convomail.test) answering the proposal's email;
//   - an agenda event filed on the invoice, for the email ctx-invoice-mail-1@convomail.test.
define('NOSESSION', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);
$_SERVER['REQUEST_METHOD'] = 'GET';
require '/var/www/html/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';

$propalid = (int) ($argv[1] ?? 0);
$invoiceid = (int) ($argv[2] ?? 0);
$user = new User($db);
$user->fetch(1);
$resql = $db->query("SELECT rowid FROM ".$db->prefix()."convomail_account ORDER BY rowid LIMIT 1");
$accountid = ($obj = $db->fetch_object($resql)) ? (int) $obj->rowid : 0;
if ($propalid <= 0 || $invoiceid <= 0 || $accountid <= 0) {
	print "Usage: php links.php <proposal id> <invoice id> (and a mail account first)\n";
	exit(1);
}

$db->query("DELETE FROM ".$db->prefix()."convomail_message WHERE msgid = 'ctx-ourreply-1@convomail.test'");
$sql = "INSERT INTO ".$db->prefix()."convomail_message (entity, fk_account, folder, uid, msgid, in_reply_to, direction, fk_actioncomm, date_message, date_creation)";
$sql .= " VALUES (".((int) $conf->entity).", ".$accountid.", 'Sent', 0, 'ctx-ourreply-1@convomail.test', '1765200000.1.swiftmailer-dolibarr-pro".$propalid."@ctxtest', 1, 0, '".$db->idate(dol_now())."', '".$db->idate(dol_now())."')";
print "link row: ".($db->query($sql) ? 'ok' : $db->lasterror())."\n";

$ev = new ActionComm($db);
$ev->type_code = 'AC_OTH_AUTO';
$ev->code = 'AC_EMAIL_IN';
$ev->label = 'Remittance question';
$ev->datep = dol_now();
$ev->userownerid = 1;
$ev->percentage = -1;
$ev->fk_element = $invoiceid;
$ev->elementtype = 'invoice';
$ev->email_msgid = 'ctx-invoice-mail-1@convomail.test';
print "event: ".$ev->create($user)." ".$ev->error."\n";
