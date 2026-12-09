<?php
// Dev fixture for the context panel (docs/CONTEXT-PANEL.md): run after ../fixtures.php, in the Dolibarr container:
//   php /tmp/context_records.php
// Enables proposals, orders, invoices and tickets; creates for Acme Hospital a validated proposal, the order made
// from it (linked), a late unpaid invoice and an open ticket. Prints the ids and refs seed_mail.py needs.
define('NOSESSION', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);
$_SERVER['REQUEST_METHOD'] = 'GET';
require '/var/www/html/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

$user = new User($db);
$user->fetch(1);

foreach (array('modPropale' => 'propal', 'modCommande' => 'order', 'modFacture' => 'invoice', 'modTicket' => 'ticket', 'modProjet' => 'project') as $mod => $name) {
	if (!isModEnabled($name)) {
		$r = activateModule($mod);
		print "activate $mod: ".json_encode($r['errors'] ?? array())."\n";
	}
}
if (!getDolGlobalString('MAIN_INFO_SOCIETE_COUNTRY')) {
	dolibarr_set_const($db, 'MAIN_INFO_SOCIETE_COUNTRY', '1:FR:France', 'chaine', 0, '', $conf->entity);
}
$user->loadRights('', 1);
$user->fetch(1);
$user->loadRights();

require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/ticket/class/ticket.class.php';

$resql = $db->query("SELECT rowid FROM ".$db->prefix()."societe WHERE nom = 'Acme Hospital' ORDER BY rowid LIMIT 1");
$socid = (int) $db->fetch_object($resql)->rowid;
$resql = $db->query("SELECT rowid FROM ".$db->prefix()."projet WHERE ref = 'PJ-OXY-001' LIMIT 1");
$projectid = ($obj = $db->fetch_object($resql)) ? (int) $obj->rowid : 0;

$propal = new Propal($db);
$propal->socid = $socid;
$propal->fk_project = $projectid;
$propal->date = dol_now();
$propal->duree_validite = 30;
$propal->create($user);
$propal->addline('Oxygen meters', 420, 10, 0);
$propal->valid($user);
$propal->fetch($propal->id);
print "propal=".$propal->id." ref=".$propal->ref."\n";

$order = new Commande($db);
$order->socid = $socid;
$order->date = dol_now();
$order->origin = 'propal';
$order->origin_id = $propal->id;
$order->linked_objects = array('propal' => $propal->id);
$order->create($user);
$order->addline('Oxygen meters', 420, 10, 0);
$order->valid($user);
$order->fetch($order->id);
print "order=".$order->id." ref=".$order->ref."\n";

$invoice = new Facture($db);
$invoice->socid = $socid;
$invoice->type = Facture::TYPE_STANDARD;
$invoice->date = dol_now() - 60 * 86400;
$invoice->cond_reglement_id = 1;
$invoice->create($user);
$invoice->addline('Installation', 1250, 1, 0);
$invoice->validate($user);
$invoice->fetch($invoice->id);
print "invoice=".$invoice->id." ref=".$invoice->ref."\n";

$ticket = new Ticket($db);
$ticket->ref = $ticket->getDefaultRef();
$ticket->track_id = generate_random_id(16);
$ticket->subject = 'Meter 4 shows no reading';
$ticket->message = 'Reported by phone';
$ticket->fk_soc = $socid;
$ticket->type_code = 'COM';
$ticket->category_code = 'OTHER';
$ticket->severity_code = 'NORMAL';
$ticket->fk_user_assign = 1;
$ticket->create($user);
print "ticket=".$ticket->id." ref=".$ticket->ref."\n";
