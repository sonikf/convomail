<?php
/* Copyright (C) 2026 DPG Supply
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    class/convomailcontext.class.php
 * \ingroup convomail
 * \brief   Context panel: the Dolibarr records around an email, shown right of the message (docs/CONTEXT-PANEL.md)
 *
 * The documents the email and its thread are about come from tracking ids in Message-IDs, the agenda events of the
 * thread's messages, references in the subject and the documents linked to those. The third party, contact and
 * project come from project detection and the known addresses. Every record goes through
 * ConvomailTargets::fetchVisible(): a record the user may not open is left out.
 */
dol_include_once('/convomail/class/convomailtargets.class.php');
dol_include_once('/convomail/class/convomailmatcher.class.php');
dol_include_once('/convomail/class/convomailprojectresolver.class.php');

/**
 * Class ConvomailContext
 */
class ConvomailContext
{
	/** Sections of the panel, in their order */
	const SECTIONS = array('conversation', 'thirdparty', 'contact', 'project', 'open');

	/** Document types the panel shows (ConvomailTargets types) */
	const DOCUMENT_TYPES = array('propal', 'commande', 'facture', 'supplier_proposal', 'order_supplier', 'invoice_supplier', 'ticket', 'contrat', 'fichinter');

	/** Documents in "In this conversation" at most */
	const MAX_CONVERSATION = 8;

	/** Cards in the whole panel at most: each one is a fetch and an access check */
	const MAX_CARDS = 25;

	/** Steps up the thread through the link rows */
	const MAX_THREAD_STEPS = 10;

	/** Reasons a document is in the conversation, strongest first (lang key ConvomailContextReason<Name>) */
	const REASONS = array('sent' => 1, 'replied' => 2, 'thread' => 3, 'event' => 4, 'subject' => 5, 'linked' => 6);

	/** @var DoliDB */
	public $db;

	/** @var ConvomailTargets */
	private $targets;

	/** @var int Cards fetched so far */
	private $nbcards = 0;

	/** @var bool A card has the Attach button: html() adds its form once */
	private $fileable = false;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->targets = new ConvomailTargets($db);
	}

	/**
	 * Sections the admin keeps (setup, Context panel tab)
	 *
	 * @return string[]
	 */
	public static function sections()
	{
		$value = getDolGlobalString('CONVOMAIL_CONTEXT_SECTIONS');
		if ($value === '') {
			return self::SECTIONS;
		}
		return array_values(array_intersect(self::SECTIONS, explode(',', $value)));
	}

	/**
	 * Whether cards show amounts (to users who may read the document). A missing constant means on.
	 *
	 * @return bool
	 */
	public static function showAmounts()
	{
		return getDolGlobalString('CONVOMAIL_CONTEXT_AMOUNTS', '1') !== '0';
	}

	/**
	 * Open documents shown per type under "Open for <third party>"
	 *
	 * @return int 0 to 10
	 */
	public static function openLimit()
	{
		$value = getDolGlobalString('CONVOMAIL_CONTEXT_OPEN_LIMIT');
		return $value === '' ? 3 : max(0, min(10, (int) $value));
	}

	/**
	 * Whether the user may read documents of a type (the read right of its list)
	 *
	 * @param  string $type Type
	 * @param  User   $user User
	 * @return bool
	 */
	public static function canRead($type, User $user)
	{
		switch ($type) {
			case 'propal':
				return (bool) $user->hasRight('propal', 'lire');
			case 'commande':
				return (bool) $user->hasRight('commande', 'lire');
			case 'facture':
				return (bool) $user->hasRight('facture', 'lire');
			case 'supplier_proposal':
				return (bool) $user->hasRight('supplier_proposal', 'lire');
			case 'order_supplier':
				return $user->hasRight('fournisseur', 'commande', 'lire') || $user->hasRight('supplier_order', 'lire');
			case 'invoice_supplier':
				return $user->hasRight('fournisseur', 'facture', 'lire') || $user->hasRight('supplier_invoice', 'lire');
			case 'ticket':
				return (bool) $user->hasRight('ticket', 'read');
			case 'contrat':
				return (bool) $user->hasRight('contrat', 'lire');
			case 'fichinter':
				return (bool) $user->hasRight('ficheinter', 'lire');
		}
		return false;
	}

	/**
	 * Everything the panel shows for an email
	 *
	 * @param  User                $user     User
	 * @param  array<string,mixed> $message  Summary of the email (msgid, subject, from, to, cc, reply_to, in_reply_to, references)
	 * @param  string[]            $myemails Addresses of the user's own accounts
	 * @return array{conversation:array<int,array{type:string,id:int,object:CommonObject,reasons:array<int,array{0:string,1:string}>}>,thirdparty:?CommonObject,thirdparty_by:string,others:CommonObject[],contact:?CommonObject,project:?CommonObject,project_suggested:bool,open:array<string,array{count:int,objects:CommonObject[]}>}
	 */
	public function collect(User $user, array $message, array $myemails)
	{
		$sections = self::sections();
		$out = array('conversation' => array(), 'thirdparty' => null, 'thirdparty_by' => '', 'others' => array(), 'contact' => null,
			'project' => null, 'project_suggested' => false, 'open' => array());

		$matcher = new ConvomailMatcher($this->db);
		$others = $this->otherAddresses($message, $myemails);
		$matched = $matcher->mapEmails($others);
		$resolver = new ConvomailProjectResolver($this->db);
		$res = $resolver->resolve($message, $matched, $myemails);

		// Documents of the email and its thread
		$msgid = (string) ($message['msgid'] ?? '');
		$direct = trim((string) ($message['in_reply_to'] ?? ''), " <>");
		$ids = $this->threadIds($message);
		$candidates = array();
		$anchors = array('socid' => 0, 'projectid' => 0);
		$this->fromTrackids($candidates, $anchors, $msgid, $direct, $ids);
		$this->fromEvents($candidates, $anchors, array_merge($msgid !== '' ? array($msgid) : array(), $ids));
		$socid = (int) ($res['socid'] ?? 0);
		$correspondent = $this->correspondent($message, $myemails);
		if ($socid <= 0 && $correspondent !== '' && !empty($matched[$correspondent]['socid'])) {
			$socid = (int) $matched[$correspondent]['socid'];
		}
		$this->fromSubject($candidates, (string) ($message['subject'] ?? ''), $socid > 0 ? $socid : $anchors['socid']);
		$this->fromLinks($candidates);
		$out['conversation'] = $this->fetchCandidates($candidates, $user);

		// Third party: project detection, then the person the email is with, then the conversation's documents, then the domain
		if ($socid > 0) {
			$out['thirdparty_by'] = 'email';
		} else {
			$socid = $anchors['socid'];
			foreach ($out['conversation'] as $card) {
				if ($socid <= 0) {
					$socid = self::recordSocid($card['object']);
				}
			}
			$out['thirdparty_by'] = $socid > 0 ? 'record' : '';
		}
		if ($socid > 0) {
			$out['thirdparty'] = $this->fetchCard('societe', $socid, $user);
		}
		$domain = $correspondent !== '' ? dol_substr((string) strrchr($correspondent, '@'), 1) : '';
		if (!$out['thirdparty'] && $domain !== '' && !ConvomailMatcher::isFreeMailDomain($domain)) {
			$known = $matcher->thirdPartyForDomain($domain, $user);
			if ($known) {
				$out['thirdparty'] = $this->fetchCard('societe', (int) $known['socid'], $user);
				$out['thirdparty_by'] = $out['thirdparty'] ? 'domain' : '';
			}
		}
		$thirdparty = $out['thirdparty'];

		// Other third parties in the email (To, Cc), as links
		$seen = array($thirdparty ? (int) $thirdparty->id : 0 => true);
		foreach ($matched as $m) {
			$other = (int) ($m['socid'] ?? 0);
			if ($other > 0 && !isset($seen[$other]) && count($out['others']) < 5) {
				$seen[$other] = true;
				$o = $this->fetchCard('societe', $other, $user);
				if ($o) {
					$out['others'][] = $o;
				}
			}
		}

		// Contact: the person the email is with
		if (in_array('contact', $sections, true) && $correspondent !== '' && !empty($matched[$correspondent]['contactid'])) {
			$out['contact'] = $this->fetchCard('contact', (int) $matched[$correspondent]['contactid'], $user);
		}

		// Project: project detection, then the conversation's documents (which win over a mere suggestion)
		$projectid = (int) ($res['projectid'] ?? 0);
		$out['project_suggested'] = $projectid > 0 && ($res['strength'] ?? '') === ConvomailProjectResolver::SUGGESTED;
		if ($projectid <= 0 || $out['project_suggested']) {
			$fromrecords = $anchors['projectid'];
			foreach ($out['conversation'] as $card) {
				if ($fromrecords <= 0) {
					$fromrecords = (int) ($card['object']->fk_project ?? 0);
				}
			}
			if ($fromrecords > 0) {
				$projectid = $fromrecords;
				$out['project_suggested'] = false;
			}
		}
		if ($projectid > 0 && isModEnabled('project') && in_array('project', $sections, true)) {
			$out['project'] = $this->fetchCard('project', $projectid, $user);
		}

		// The third party's open documents, without those already shown
		if ($thirdparty && (in_array('open', $sections, true) || in_array('thirdparty', $sections, true))) {
			$shown = array();
			foreach ($out['conversation'] as $card) {
				$shown[$card['type'].$card['id']] = true;
			}
			$out['open'] = $this->openDocuments((int) $thirdparty->id, $user, $shown, in_array('open', $sections, true) ? self::openLimit() : 0);
		}

		return $out;
	}

	/**
	 * Addresses of the email that are not the user's: senders, Reply-To, recipients
	 *
	 * @param  array<string,mixed> $message  Summary
	 * @param  string[]            $myemails Own addresses
	 * @return string[]
	 */
	private function otherAddresses(array $message, array $myemails)
	{
		$out = array();
		foreach (array('from', 'reply_to', 'to', 'cc') as $field) {
			foreach ((array) ($message[$field] ?? array()) as $a) {
				$email = dol_strtolower(trim((string) ($a['email'] ?? '')));
				if ($email !== '' && !in_array($email, $myemails, true)) {
					$out[$email] = $email;
				}
			}
		}
		return array_values($out);
	}

	/**
	 * The person the email is with: the effective sender (Reply-To aware), or the first recipient of mail the user sent
	 *
	 * @param  array<string,mixed> $message  Summary
	 * @param  string[]            $myemails Own addresses
	 * @return string Address in lower case, '' when none
	 */
	private function correspondent(array $message, array $myemails)
	{
		foreach (array_merge(ConvomailMatcher::senders($message), (array) ($message['to'] ?? array()), (array) ($message['cc'] ?? array())) as $a) {
			$email = dol_strtolower(trim((string) ($a['email'] ?? '')));
			if ($email !== '' && !in_array($email, $myemails, true)) {
				return $email;
			}
		}
		return '';
	}

	/**
	 * Message-IDs of the thread above the email: its own In-Reply-To and References, then further up through the link
	 * rows of the messages Convomail sent or filed (its replies carry only their parent in References)
	 *
	 * @param  array<string,mixed> $message Summary
	 * @return string[]
	 */
	public function threadIds(array $message)
	{
		$ids = ConvomailProjectResolver::parentIds($message);
		$seen = array_fill_keys($ids, true);
		$level = $ids;
		for ($step = 0; $step < self::MAX_THREAD_STEPS && !empty($level); $step++) {
			if (count($seen) >= 50) {
				break;
			}
			$sqlin = array();
			foreach ($level as $id) {
				$sqlin[] = "'".$this->db->escape($id)."'";
			}
			$sql = 'SELECT m.in_reply_to FROM '.$this->db->prefix().'convomail_message as m';
			$sql .= ' WHERE m.msgid IN ('.implode(',', $sqlin).") AND m.in_reply_to <> ''";
			$sql .= ' AND m.entity IN ('.getEntity('convomailmessage').')';
			$resql = $this->db->query($sql);
			$level = array();
			while ($resql && ($obj = $this->db->fetch_object($resql))) {
				$parent = trim((string) $obj->in_reply_to, " <>");
				if ($parent !== '' && !isset($seen[$parent])) {
					$seen[$parent] = true;
					$level[] = $parent;
				}
			}
		}
		return array_keys($seen);
	}

	/**
	 * Add a candidate document with a reason
	 *
	 * @param  array<string,array{type:string,id:int,reasons:array<int,array{0:string,1:string}>,rank:int}> $candidates Candidates, by type and id
	 * @param  string                                                                              $type       Type
	 * @param  int                                                                                 $id         Id
	 * @param  string                                                                              $reason     Reason (REASONS key)
	 * @param  string                                                                              $param      Reason parameter (linked: type and id of the source)
	 * @return void
	 */
	private function addCandidate(array &$candidates, $type, $id, $reason, $param = '')
	{
		if (!in_array($type, self::DOCUMENT_TYPES, true) || $id <= 0) {
			return;
		}
		$key = $type.$id;
		if (!isset($candidates[$key])) {
			$candidates[$key] = array('type' => $type, 'id' => (int) $id, 'reasons' => array(), 'rank' => 99);
		}
		foreach ($candidates[$key]['reasons'] as $r) {
			if ($r[0] === $reason) {
				return;
			}
		}
		$candidates[$key]['reasons'][] = array($reason, $param);
		$candidates[$key]['rank'] = min($candidates[$key]['rank'], self::REASONS[$reason]);
	}

	/**
	 * Signal 1: tracking ids core and Convomail put in the Message-ID of what they send (…-dolibarr-pro12@…)
	 *
	 * @param  array<string,array{type:string,id:int,reasons:array<int,array{0:string,1:string}>,rank:int}> $candidates Candidates
	 * @param  array{socid:int,projectid:int}                                                       $anchors    Third party and project found on the way
	 * @param  string                                                                              $msgid      The email's own Message-ID
	 * @param  string                                                                              $direct     The Message-ID it answers
	 * @param  string[]                                                                            $ids        Message-IDs of the thread
	 * @return void
	 */
	private function fromTrackids(array &$candidates, array &$anchors, $msgid, $direct, array $ids)
	{
		$all = array_merge($msgid !== '' ? array($msgid) : array(), $ids);
		foreach ($all as $id) {
			if (!preg_match('/-dolibarr-([a-z]+[0-9]+)@/i', $id, $reg)) {
				continue;
			}
			$target = ConvomailTargets::fromTrackid(dol_strtolower($reg[1]));
			if (!$target) {
				continue;
			}
			if ($target[0] === 'societe' && $anchors['socid'] <= 0) {
				$anchors['socid'] = $target[1];
			} elseif ($target[0] === 'project' && $anchors['projectid'] <= 0) {
				$anchors['projectid'] = $target[1];
			}
			$this->addCandidate($candidates, $target[0], $target[1], $id === $msgid ? 'sent' : ($id === $direct ? 'replied' : 'thread'));
		}
	}

	/**
	 * Signal 2: the record of the agenda event of a message of the thread. Any event code: core's own sends
	 * (AC_PROPAL_SENTBYMAIL…) keep the Message-ID too.
	 *
	 * @param  array<string,array{type:string,id:int,reasons:array<int,array{0:string,1:string}>,rank:int}> $candidates Candidates
	 * @param  array{socid:int,projectid:int}                                                       $anchors    Third party and project found on the way
	 * @param  string[]                                                                            $ids        Message-IDs
	 * @return void
	 */
	private function fromEvents(array &$candidates, array &$anchors, array $ids)
	{
		if (empty($ids)) {
			return;
		}
		$sqlin = array();
		foreach (array_slice($ids, 0, 50) as $id) {
			$sqlin[] = "'".$this->db->escape($id)."'";
		}
		$sql = 'SELECT a.id, a.fk_element, a.elementtype, a.fk_soc, a.fk_project FROM '.$this->db->prefix().'actioncomm as a';
		$sql .= ' WHERE a.email_msgid IN ('.implode(',', $sqlin).')';
		$sql .= ' AND a.entity IN ('.getEntity('agenda').')';
		$sql .= ' ORDER BY a.id DESC';
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			if ($anchors['socid'] <= 0 && (int) $obj->fk_soc > 0) {
				$anchors['socid'] = (int) $obj->fk_soc;
			}
			if ($anchors['projectid'] <= 0 && (int) $obj->fk_project > 0) {
				$anchors['projectid'] = (int) $obj->fk_project;
			}
			$type = ConvomailTargets::fromEventType((string) $obj->elementtype);
			if ($type !== '' && (int) $obj->fk_element > 0) {
				$this->addCandidate($candidates, $type, (int) $obj->fk_element, 'event');
			}
		}
	}

	/**
	 * Signal 3: references in the subject (ours, or the customer's or supplier's)
	 *
	 * @param  array<string,array{type:string,id:int,reasons:array<int,array{0:string,1:string}>,rank:int}> $candidates Candidates
	 * @param  string                                                                              $subject    Subject
	 * @param  int                                                                                 $socid      Third party known so far, to prefer its documents
	 * @return void
	 */
	private function fromSubject(array &$candidates, $subject, $socid)
	{
		if ($subject === '') {
			return;
		}
		foreach ($this->targets->matches($subject, $socid, self::DOCUMENT_TYPES, 0) as $match) {
			$this->addCandidate($candidates, $match[0], $match[1], 'subject');
		}
	}

	/**
	 * Signal 4: documents linked to those found (the order made from the proposal, the invoice of the order), one hop
	 *
	 * @param  array<string,array{type:string,id:int,reasons:array<int,array{0:string,1:string}>,rank:int}> $candidates Candidates
	 * @return void
	 */
	private function fromLinks(array &$candidates)
	{
		if (empty($candidates)) {
			return;
		}
		$byType = array();
		foreach ($candidates as $c) {
			$byType[$c['type']][] = (int) $c['id'];
		}
		$sqlor = array();
		foreach ($byType as $type => $idlist) {
			$sqlids = $this->db->sanitize(implode(',', $idlist));
			$sqlor[] = "(e.sourcetype = '".$this->db->escape($type)."' AND e.fk_source IN (".$sqlids."))";
			$sqlor[] = "(e.targettype = '".$this->db->escape($type)."' AND e.fk_target IN (".$sqlids."))";
		}
		$sql = 'SELECT e.fk_source, e.sourcetype, e.fk_target, e.targettype FROM '.$this->db->prefix().'element_element as e';
		$sql .= ' WHERE '.implode(' OR ', $sqlor).$this->db->plimit(50);
		$resql = $this->db->query($sql);
		$found = array();
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$source = (string) $obj->sourcetype.((int) $obj->fk_source);
			$target = (string) $obj->targettype.((int) $obj->fk_target);
			if (isset($candidates[$source])) {
				$found[] = array((string) $obj->targettype, (int) $obj->fk_target, $source);
			}
			if (isset($candidates[$target])) {
				$found[] = array((string) $obj->sourcetype, (int) $obj->fk_source, $target);
			}
		}
		foreach ($found as $f) {
			$this->addCandidate($candidates, $f[0], $f[1], 'linked', $f[2]);
		}
	}

	/**
	 * The candidates the user may open, strongest first
	 *
	 * @param  array<string,array{type:string,id:int,reasons:array<int,array{0:string,1:string}>,rank:int}> $candidates Candidates
	 * @param  User                                                                                $user       User
	 * @return array<int,array{type:string,id:int,object:CommonObject,reasons:array<int,array{0:string,1:string}>}>
	 */
	private function fetchCandidates(array $candidates, User $user)
	{
		uasort($candidates, array('ConvomailContext', 'compareCandidates'));
		$out = array();
		foreach ($candidates as $c) {
			if (count($out) >= self::MAX_CONVERSATION) {
				break;
			}
			$object = $this->fetchCard($c['type'], $c['id'], $user);
			if ($object) {
				$out[] = array('type' => $c['type'], 'id' => $c['id'], 'object' => $object, 'reasons' => $c['reasons']);
			}
		}
		return $out;
	}

	/**
	 * Order of candidates: strongest reason, then newest record
	 *
	 * @param  array{rank:int,id:int} $a Candidate
	 * @param  array{rank:int,id:int} $b Candidate
	 * @return int
	 */
	public static function compareCandidates($a, $b)
	{
		return $a['rank'] === $b['rank'] ? $b['id'] <=> $a['id'] : $a['rank'] <=> $b['rank'];
	}

	/**
	 * A record the user may open, within the panel's budget of cards
	 *
	 * @param  string $type Type
	 * @param  int    $id   Id
	 * @param  User   $user User
	 * @return CommonObject|null
	 */
	private function fetchCard($type, $id, User $user)
	{
		if ($this->nbcards >= self::MAX_CARDS || $id <= 0) {
			return null;
		}
		$this->nbcards++;
		return $this->targets->fetchVisible($type, $id, $user);
	}

	/**
	 * What counts as open, per type: table, entity element, status column and the open statuses (validated and not
	 * yet closed; an invoice at status 1 is unpaid, paid ones are 2)
	 *
	 * @return array<string,array{0:string,1:string,2:string,3:int[]}>
	 */
	public static function openRules()
	{
		return array(
			'propal' => array('propal', 'propal', 'fk_statut', array(1)),
			'commande' => array('commande', 'commande', 'fk_statut', array(1, 2)),
			'facture' => array('facture', 'invoice', 'fk_statut', array(1)),
			'supplier_proposal' => array('supplier_proposal', 'supplier_proposal', 'fk_statut', array(1)),
			'order_supplier' => array('commande_fournisseur', 'supplier_order', 'fk_statut', array(1, 2, 3, 4)),
			'invoice_supplier' => array('facture_fourn', 'supplier_invoice', 'fk_statut', array(1)),
			'ticket' => array('ticket', 'ticket', 'fk_statut', array(0, 1, 2, 3, 5, 6, 7)),
			'contrat' => array('contrat', 'contract', 'statut', array(1)),
			'fichinter' => array('fichinter', 'intervention', 'fk_statut', array(1)),
		);
	}

	/**
	 * Third party of a document
	 *
	 * @param  CommonObject $object Record
	 * @return int
	 */
	private static function recordSocid($object)
	{
		if ($object instanceof Propal || $object instanceof Commande || $object instanceof Facture || $object instanceof SupplierProposal
			|| $object instanceof CommandeFournisseur || $object instanceof FactureFournisseur || $object instanceof Contrat
			|| $object instanceof Fichinter || $object instanceof Ticket) {
			return (int) $object->socid;
		}
		return 0;
	}

	/**
	 * The third party's open documents: count per type, and the newest of each type not shown already
	 *
	 * @param  int                 $socid Third party
	 * @param  User                $user  User
	 * @param  array<string,bool>  $shown Records already in the panel (type and id)
	 * @param  int                 $limit Documents per type (0: counts only)
	 * @return array<string,array{count:int,objects:CommonObject[]}>
	 */
	private function openDocuments($socid, User $user, array $shown, $limit)
	{
		$out = array();
		$countsql = array();
		$listsql = array();
		foreach (self::openRules() as $type => $rule) {
			if (!isModEnabled(ConvomailTargets::types()[$type]['module']) || !self::canRead($type, $user)) {
				continue;
			}
			$where = ' FROM '.$this->db->prefix().$this->db->sanitize($rule[0]).' as t WHERE t.fk_soc = '.((int) $socid).' AND t.entity IN ('.getEntity($rule[1]).')';
			$where .= ' AND t.'.$this->db->sanitize($rule[2]).' IN ('.$this->db->sanitize(implode(',', array_map('intval', $rule[3]))).')';
			$countsql[] = "SELECT '".$this->db->escape($type)."' as type, COUNT(t.rowid) as nb".$where;
			if ($limit > 0) {
				$listsql[] = "(SELECT '".$this->db->escape($type)."' as type, t.rowid".$where.' ORDER BY t.rowid DESC'.$this->db->plimit($limit + count($shown)).')';
			}
		}
		if (empty($countsql)) {
			return $out;
		}
		$resql = $this->db->query(implode(' UNION ALL ', $countsql));
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			if ((int) $obj->nb > 0) {
				$out[(string) $obj->type] = array('count' => (int) $obj->nb, 'objects' => array());
			}
		}
		if (empty($listsql) || empty($out)) {
			return $out;
		}
		$resql = $this->db->query(implode(' UNION ALL ', $listsql));
		$ids = array();
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$type = (string) $obj->type;
			if (!isset($shown[$type.((int) $obj->rowid)]) && count($ids[$type] ?? array()) < $limit) {
				$ids[$type][] = (int) $obj->rowid;
			}
		}
		foreach ($ids as $type => $idlist) {
			foreach ($idlist as $id) {
				$o = $this->fetchCard($type, $id, $user);
				if ($o) {
					$out[$type]['objects'][] = $o;
				}
			}
		}
		return $out;
	}

	/**
	 * Cards other modules add (hook convomailContextPanel, context convomailcontext), printed as given
	 *
	 * @param  array{conversation:array<int,array{type:string,id:int,object:CommonObject,reasons:array<int,array{0:string,1:string}>}>,thirdparty:?CommonObject,thirdparty_by:string,others:CommonObject[],contact:?CommonObject,project:?CommonObject,project_suggested:bool,open:array<string,array{count:int,objects:CommonObject[]}>} $ctx What collect() found
	 * @param  string              $msgid The email's Message-ID
	 * @return string HTML
	 */
	public function hookCards(array $ctx, $msgid)
	{
		global $hookmanager;

		if (!is_object($hookmanager)) {
			return '';
		}
		$hookmanager->initHooks(array('convomailcontext'));
		$records = array();
		foreach ($ctx['conversation'] as $card) {
			$records[] = array('type' => $card['type'], 'id' => $card['id']);
		}
		$parameters = array(
			'msgid' => $msgid,
			'socid' => $ctx['thirdparty'] ? (int) $ctx['thirdparty']->id : 0,
			'contactid' => $ctx['contact'] ? (int) $ctx['contact']->id : 0,
			'projectid' => $ctx['project'] ? (int) $ctx['project']->id : 0,
			'records' => $records,
		);
		$action = '';
		$reshook = $hookmanager->executeHooks('convomailContextPanel', $parameters, $this, $action);
		return $reshook >= 0 ? (string) $hookmanager->resPrint : '';
	}

	/**
	 * The panel's content
	 *
	 * @param  array{conversation:array<int,array{type:string,id:int,object:CommonObject,reasons:array<int,array{0:string,1:string}>}>,thirdparty:?CommonObject,thirdparty_by:string,others:CommonObject[],contact:?CommonObject,project:?CommonObject,project_suggested:bool,open:array<string,array{count:int,objects:CommonObject[]}>} $ctx What collect() found
	 * @param  string              $hooks Cards from other modules
	 * @return string HTML
	 */
	public function html(array $ctx, $hooks = '')
	{
		global $langs;

		$sections = self::sections();
		$h = '';

		// In this conversation
		if (in_array('conversation', $sections, true) && !empty($ctx['conversation'])) {
			$refs = array();
			foreach ($ctx['conversation'] as $card) {
				$refs[$card['type'].$card['id']] = (string) $card['object']->ref;
			}
			$h .= '<section class="cm-ctx-section"><h3 class="cm-ctx-title">'.$langs->trans('ConvomailContextConversation').'</h3>';
			foreach ($ctx['conversation'] as $card) {
				$h .= $this->documentCard($card['type'], $card['object'], $card['reasons'], $refs);
			}
			$h .= '</section>';
		}

		// Third party
		$thirdparty = $ctx['thirdparty'] instanceof Societe ? $ctx['thirdparty'] : null;
		if ($thirdparty && in_array('thirdparty', $sections, true)) {
			$h .= '<section class="cm-ctx-section"><h3 class="cm-ctx-title">'.$langs->trans('ThirdParty').'</h3>';
			$h .= $this->thirdPartyCard($thirdparty, (string) $ctx['thirdparty_by'], $ctx['open']);
			$h .= '</section>';
		}
		if (!empty($ctx['others']) && in_array('thirdparty', $sections, true)) {
			$links = array();
			foreach ($ctx['others'] as $other) {
				$links[] = self::link('societe', $other);
			}
			$h .= '<div class="cm-ctx-others"><span class="opacitymedium">'.$langs->trans('ConvomailContextAlsoInEmail').'</span> '.implode(', ', $links).'</div>';
		}

		// Contact
		$contact = $ctx['contact'] instanceof Contact ? $ctx['contact'] : null;
		if ($contact && in_array('contact', $sections, true)) {
			$h .= '<section class="cm-ctx-section"><h3 class="cm-ctx-title">'.$langs->trans('Contact').'</h3>';
			$h .= $this->contactCard($contact, $thirdparty);
			$h .= '</section>';
		}

		// Project
		$project = $ctx['project'] instanceof Project ? $ctx['project'] : null;
		if ($project && in_array('project', $sections, true)) {
			$h .= '<section class="cm-ctx-section"><h3 class="cm-ctx-title">'.$langs->trans('Project').'</h3>';
			$h .= $this->projectCard($project, (bool) $ctx['project_suggested']);
			$h .= '</section>';
		}

		// Open documents of the third party
		if ($thirdparty && in_array('open', $sections, true)) {
			$cards = '';
			foreach ($ctx['open'] as $type => $open) {
				foreach ($open['objects'] as $object) {
					$cards .= $this->documentCard($type, $object, array(), array());
				}
			}
			if ($cards !== '') {
				$h .= '<section class="cm-ctx-section"><h3 class="cm-ctx-title">'.$langs->trans('ConvomailContextOpenFor', $thirdparty->name).'</h3>'.$cards.'</section>';
			}
		}

		if ($hooks !== '') {
			$h .= '<section class="cm-ctx-section cm-ctx-hooks">'.$hooks.'</section>';
		}

		if ($h === '') {
			$h = '<div class="cm-ctx-empty opacitymedium">'.$langs->trans('ConvomailContextEmpty').'</div>';
		} elseif ($this->fileable) {
			$h .= self::attachTemplate();
		}
		return $h;
	}

	/**
	 * Card's opening tag; a record the user may add files to carries its type and id, for the Attach button
	 *
	 * @param  string       $type   ConvomailTargets type
	 * @param  CommonObject $object Record
	 * @return string HTML
	 */
	private function cardOpen($type, $object)
	{
		if (!$this->canAttach($type, $object)) {
			return '<div class="cm-ctx-card">';
		}
		return '<div class="cm-ctx-card" data-cm-file-type="'.dol_escape_htmltag($type).'" data-cm-file-id="'.((int) $object->id).'">';
	}

	/**
	 * Paperclip button of a card the user may add files to; css/convomail.css shows it only beside a message with
	 * attachments, js/convomail.js opens the form of attachTemplate() under the card
	 *
	 * @param  string       $type   ConvomailTargets type
	 * @param  CommonObject $object Record
	 * @return string HTML
	 */
	private function attachButton($type, $object)
	{
		global $langs;

		if (!$this->canAttach($type, $object)) {
			return '';
		}
		$this->fileable = true;
		$title = dol_escape_htmltag($langs->transnoentitiesnoconv('ConvomailContextAttachTo', ConvomailTargets::label($type, $object)));
		return '<button type="button" class="cm-btn cm-iconbtn cm-ctx-attach" data-cm-ctx-attach="1" title="'.$title.'" aria-label="'.$title.'">'.img_picto('', 'fa-paperclip').'</button>';
	}

	/**
	 * Whether the Attach button goes on a card: the File attachments tool is on, the user may add files to this
	 * type and it has a documents folder. Only a hint: ajax/record.php checks the record again with fetchWritable().
	 *
	 * @param  string       $type   ConvomailTargets type
	 * @param  CommonObject $object Record
	 * @return bool
	 */
	private function canAttach($type, $object)
	{
		global $user;

		return getDolGlobalInt('CONVOMAIL_TOOL_FILE') && empty($user->socid) && ConvomailTargets::canWrite($type, $user)
			&& ConvomailTargets::uploadDir($type, $object) !== '';
	}

	/**
	 * The form the Attach button opens under a card, once per panel; js/convomail.js adds the message's attachments
	 * and posts it to ajax/record.php (action=file, target=other), as the "From this email" panel does
	 *
	 * @return string HTML
	 */
	private static function attachTemplate()
	{
		global $langs;

		$h = '<template class="cm-ctx-attach-tpl"><form class="cm-ctx-attachform">';
		$h .= '<div class="cm-ctx-title">'.$langs->trans('ConvomailContextAttachFiles').'</div>';
		$h .= '<div class="cm-ctx-attach-files"></div>';
		$h .= '<label class="cm-ctx-attach-logit"><input type="checkbox" name="logit" value="1" checked> '.$langs->trans('ConvomailAlsoLogEmail').'</label>';
		$h .= '<div class="cm-ctx-attach-msgs"></div>';
		$h .= '<div class="cm-ctx-attach-buttons">';
		$h .= '<button type="submit" class="button small smallpaddingimp">'.img_picto('', 'fa-paperclip', 'class="pictofixedwidth"').$langs->trans('ConvomailContextAttachButton').'</button>';
		$h .= '<button type="button" class="button small smallpaddingimp button-cancel" data-cm-ctx-attach-cancel="1">'.$langs->trans('Cancel').'</button>';
		$h .= '</div></form></template>';
		return $h;
	}

	/**
	 * Dolibarr's link to a record, without its tooltip (core binds tooltips when a page loads, not in HTML fetched
	 * later), opening in a new tab
	 *
	 * @param  string       $type   Type
	 * @param  CommonObject $object Record
	 * @return string HTML
	 */
	public static function link($type, $object)
	{
		global $langs;

		$h = '';
		if ($object instanceof Societe) {
			$h = $object->getNomUrl(1, '', 0, 1);
		} elseif ($object instanceof Contact) {
			// The tooltip argument moved between Dolibarr 20 and 23: a link of our own
			$h = '<a href="'.dol_escape_htmltag(ConvomailTargets::cardUrl('contact', (int) $object->id)).'">'.img_picto('', 'contact', 'class="pictofixedwidth"').dol_escape_htmltag($object->getFullName($langs)).'</a>';
		} elseif ($object instanceof Project) {
			$h = $object->getNomUrl(1, '', 0, '', ' - ', 1);
		} elseif ($object instanceof Propal || $object instanceof SupplierProposal) {
			$h = $object->getNomUrl(1, '', '', 1);
		} elseif ($object instanceof Commande) {
			$h = $object->getNomUrl(1, '', 0, 0, 1);
		} elseif ($object instanceof Facture || $object instanceof FactureFournisseur) {
			$h = $object->getNomUrl(1, '', 0, 0, '', 1);
		} elseif ($object instanceof CommandeFournisseur || $object instanceof Ticket || $object instanceof Fichinter) {
			$h = $object->getNomUrl(1, '', 1);
		} elseif ($object instanceof Contrat) {
			$h = $object->getNomUrl(1, 0, 1);
		} else {
			$h = dol_escape_htmltag(ConvomailTargets::label($type, $object));
		}
		return (string) preg_replace('#<a\b(?![^>]*\btarget=)#i', '<a target="_blank" rel="noopener"', (string) $h, 1);
	}

	/**
	 * One line of a card: a label and its value
	 *
	 * @param  string $label Label (translated)
	 * @param  string $value Value (HTML)
	 * @param  string $css   Extra class of the value
	 * @return string HTML
	 */
	private static function line($label, $value, $css = '')
	{
		if (trim(strip_tags($value)) === '') {
			return '';
		}
		return '<div class="cm-ctx-line"><span class="cm-ctx-k">'.$label.'</span><span class="cm-ctx-v'.($css !== '' ? ' '.$css : '').'">'.$value.'</span></div>';
	}

	/**
	 * An amount in the company currency, or '' when the admin hides amounts
	 *
	 * @param  float|string|null $amount Amount
	 * @return string
	 */
	private static function amount($amount)
	{
		global $langs, $conf;

		if (!self::showAmounts() || $amount === null || $amount === '') {
			return '';
		}
		return price((float) $amount, 0, $langs, 1, -1, -1, $conf->currency);
	}

	/**
	 * A date for a card, '' when empty
	 *
	 * @param  int|string|null $date Timestamp
	 * @return string
	 */
	private static function day($date)
	{
		return empty($date) ? '' : dol_print_date((int) $date, 'day', 'tzuserrel');
	}

	/**
	 * Card of a document: link, status, its key figures, and why it is there
	 *
	 * @param  string                                $type    Type
	 * @param  CommonObject                          $object  Record
	 * @param  array<int,array{0:string,1:string}>   $reasons Reasons (conversation section)
	 * @param  array<string,string>                  $refs    Refs of the conversation's documents, by type and id
	 * @return string HTML
	 */
	private function documentCard($type, $object, array $reasons, array $refs)
	{
		global $langs;

		$langs->loadLangs(array('propal', 'orders', 'bills', 'contracts', 'interventions', 'ticket'));
		$lines = '';
		$alreadypaid = -1.0;	// core's "not given"; set for invoices below
		$late = method_exists($object, 'hasDelay') && $object->hasDelay();
		$amount = self::amount($object->total_ht ?? null);
		if ($object instanceof Propal) {
			$lines .= self::line($langs->trans('Date'), self::day($object->date));
			$lines .= self::line($langs->trans('ConvomailContextValidUntil'), self::day($object->fin_validite).($late ? ' '.img_warning($langs->trans('Late')) : ''), $late ? 'cm-ctx-late' : '');
		} elseif ($object instanceof Commande) {
			$lines .= self::line($langs->trans('Date'), self::day($object->date));
			$lines .= self::line($langs->trans('ConvomailContextDelivery'), self::day($object->delivery_date).($late ? ' '.img_warning($langs->trans('Late')) : ''), $late ? 'cm-ctx-late' : '');
			$lines .= self::line($langs->trans('ConvomailContextBilled'), yn((int) $object->billed));
		} elseif ($object instanceof Facture) {
			$lines .= self::line($langs->trans('Date'), self::day($object->date));
			$lines .= self::line($langs->trans('ConvomailContextDue'), self::day($object->date_lim_reglement).($late ? ' '.img_warning($langs->trans('Late')) : ''), $late ? 'cm-ctx-late' : '');
			$alreadypaid = (float) $object->total_ttc - (float) $object->getRemainToPay();
			if ((int) $object->status === Facture::STATUS_VALIDATED && self::showAmounts()) {
				$lines .= self::line($langs->trans('ConvomailContextRemainToPay'), self::amount((float) $object->total_ttc - $alreadypaid));
			}
		} elseif ($object instanceof SupplierProposal) {
			$lines .= self::line($langs->trans('Date'), self::day($object->date_validation ?: $object->date_creation));
		} elseif ($object instanceof CommandeFournisseur) {
			$lines .= self::line($langs->trans('Date'), self::day($object->date_commande ?: $object->date_creation));
			$lines .= self::line($langs->trans('ConvomailContextDelivery'), self::day($object->delivery_date).($late ? ' '.img_warning($langs->trans('Late')) : ''), $late ? 'cm-ctx-late' : '');
		} elseif ($object instanceof FactureFournisseur) {
			$lines .= self::line($langs->trans('Date'), self::day($object->date));
			$lines .= self::line($langs->trans('ConvomailContextDue'), self::day($object->date_echeance).($late ? ' '.img_warning($langs->trans('Late')) : ''), $late ? 'cm-ctx-late' : '');
			$alreadypaid = (float) $object->total_ttc - (float) $object->getRemainToPay();
			if ((int) $object->status === FactureFournisseur::STATUS_VALIDATED && self::showAmounts()) {
				$lines .= self::line($langs->trans('ConvomailContextRemainToPay'), self::amount((float) $object->total_ttc - $alreadypaid));
			}
		} elseif ($object instanceof Ticket) {
			$amount = '';
			if ((string) $object->subject !== '') {
				$lines .= '<div class="cm-ctx-text">'.dol_escape_htmltag((string) $object->subject).'</div>';
			}
			$lines .= self::line($langs->trans('Date'), self::day($object->datec));
			if ((int) $object->fk_user_assign > 0) {
				$lines .= self::line($langs->trans('ConvomailContextAssignedTo'), dol_escape_htmltag($this->userName((int) $object->fk_user_assign)));
			}
		} elseif ($object instanceof Contrat) {
			$amount = '';
			$lines .= self::line($langs->trans('Date'), self::day($object->date_contrat));
		} elseif ($object instanceof Fichinter) {
			$amount = '';
			$lines .= self::line($langs->trans('Date'), self::day($object->datec));
		}
		if ($amount !== '') {
			$lines = self::line($langs->trans('ConvomailContextAmountHT'), $amount).$lines;
		}

		$h = $this->cardOpen($type, $object);
		$h .= '<div class="cm-ctx-card-head"><span class="cm-ctx-ref">'.self::link($type, $object).'</span>';
		// Invoices need the amount paid, as core's lists pass it: without it an unpaid one shows "Started"
		$status = ($object instanceof Facture || $object instanceof FactureFournisseur) ? $object->getLibStatut(5, $alreadypaid) : $object->getLibStatut(5);
		$h .= '<span class="cm-ctx-status">'.$status.$this->attachButton($type, $object).'</span></div>';
		$h .= '<div class="cm-ctx-lines">'.$lines.'</div>';
		if (!empty($reasons)) {
			$h .= '<div class="cm-ctx-reasons">';
			foreach ($reasons as $r) {
				$h .= '<span class="cm-ctx-reason">'.$this->reasonText($r, $refs).'</span>';
			}
			$h .= '</div>';
		}
		$h .= '</div>';
		return $h;
	}

	/**
	 * Why a document is in the conversation
	 *
	 * @param  array{0:string,1:string} $reason Reason and its parameter
	 * @param  array<string,string>     $refs   Refs of the conversation's documents, by type and id
	 * @return string Translated text
	 */
	private function reasonText(array $reason, array $refs)
	{
		global $langs;

		if ($reason[0] === 'linked') {
			// The source's ref only when the user may see the source too
			return isset($refs[$reason[1]]) ? $langs->trans('ConvomailContextReasonLinked', $refs[$reason[1]]) : $langs->trans('ConvomailContextReasonLinkedOther');
		}
		return $langs->trans('ConvomailContextReason'.dol_ucfirst($reason[0]));
	}

	/**
	 * Name of a user (assigned user of a ticket), cached for the request
	 *
	 * @param  int $id User id
	 * @return string
	 */
	private function userName($id)
	{
		global $conf, $langs;

		if (!isset($conf->cache['convomailcontextusers'][$id])) {
			$u = new User($this->db);
			$conf->cache['convomailcontextusers'][$id] = $u->fetch($id) > 0 ? $u->getFullName($langs) : '';
		}
		return (string) $conf->cache['convomailcontextusers'][$id];
	}

	/**
	 * Card of the third party: kind, codes, outstanding invoices, open documents by type
	 *
	 * @param  Societe                                             $thirdparty Third party
	 * @param  string                                              $by         How it was found: email, record, domain
	 * @param  array<string,array{count:int,objects:CommonObject[]}> $open       Open documents
	 * @return string HTML
	 */
	private function thirdPartyCard($thirdparty, $by, array $open)
	{
		global $langs, $user;

		$langs->loadLangs(array('companies', 'bills'));
		$lines = '';
		$kinds = array();
		if (in_array((int) $thirdparty->client, array(1, 3), true)) {
			$kinds[] = $langs->trans('Customer').($thirdparty->code_client ? ' <span class="opacitymedium">'.dol_escape_htmltag($thirdparty->code_client).'</span>' : '');
		}
		if (in_array((int) $thirdparty->client, array(2, 3), true)) {
			$kinds[] = $langs->trans('Prospect');
		}
		if ((int) $thirdparty->fournisseur === 1) {
			$kinds[] = $langs->trans('Supplier').($thirdparty->code_fournisseur ? ' <span class="opacitymedium">'.dol_escape_htmltag($thirdparty->code_fournisseur).'</span>' : '');
		}
		if (!empty($kinds)) {
			$lines .= '<div class="cm-ctx-text">'.implode(' · ', $kinds).'</div>';
		}

		// Outstanding invoices, as the customer and supplier cards show them (incl. tax)
		if (self::showAmounts() && isModEnabled('invoice') && self::canRead('facture', $user) && in_array((int) $thirdparty->client, array(1, 3), true)) {
			$all = $thirdparty->getOutstandingBills('customer');
			if (!empty($all['opened'])) {
				$late = $thirdparty->getOutstandingBills('customer', 1);
				$lines .= self::line($langs->trans('ConvomailContextOutstanding'), self::amount($all['opened']));
				if (!empty($late['opened'])) {
					$lines .= self::line($langs->trans('ConvomailContextOutstandingLate'), self::amount($late['opened']).' '.img_warning($langs->trans('Late')), 'cm-ctx-late');
				}
			}
		}
		if (self::showAmounts() && isModEnabled('supplier_invoice') && self::canRead('invoice_supplier', $user) && (int) $thirdparty->fournisseur === 1) {
			$all = $thirdparty->getOutstandingBills('supplier');
			if (!empty($all['opened'])) {
				$lines .= self::line($langs->trans('ConvomailContextOutstandingSupplier'), self::amount($all['opened']));
			}
		}

		// Open documents by type, each a link to core's list of the third party's documents
		$lists = array(
			'propal' => '/comm/propal/list.php', 'commande' => '/commande/list.php', 'facture' => '/compta/facture/list.php',
			'supplier_proposal' => '/supplier_proposal/list.php', 'order_supplier' => '/fourn/commande/list.php', 'invoice_supplier' => '/fourn/facture/list.php',
			'ticket' => '/ticket/list.php', 'contrat' => '/contrat/list.php', 'fichinter' => '/fichinter/list.php',
		);
		$counts = '';
		foreach ($open as $type => $o) {
			$url = DOL_URL_ROOT.$lists[$type].'?socid='.((int) $thirdparty->id);
			$counts .= '<a class="cm-ctx-count" target="_blank" rel="noopener" href="'.dol_escape_htmltag($url).'" title="'.dol_escape_htmltag($langs->trans('ConvomailContextSeeList')).'">';
			$counts .= $langs->trans('ConvomailContextOpen_'.$type).' <span class="badge">'.((int) $o['count']).'</span></a>';
		}
		if ($counts !== '') {
			$lines .= '<div class="cm-ctx-counts">'.$counts.'</div>';
		}

		$h = $this->cardOpen('societe', $thirdparty);
		$h .= '<div class="cm-ctx-card-head"><span class="cm-ctx-ref">'.self::link('societe', $thirdparty).'</span>'.$this->attachButton('societe', $thirdparty).'</div>';
		$h .= '<div class="cm-ctx-lines">'.$lines.'</div>';
		if ($by === 'domain' || $by === 'record') {
			$h .= '<div class="cm-ctx-reasons"><span class="cm-ctx-reason">'.$langs->trans($by === 'domain' ? 'ConvomailContextByDomain' : 'ConvomailContextByRecord').'</span></div>';
		}
		$h .= '</div>';
		return $h;
	}

	/**
	 * Card of the contact the email is with
	 *
	 * @param  Contact      $contact    Contact
	 * @param  Societe|null $thirdparty Third party of the panel
	 * @return string HTML
	 */
	private function contactCard($contact, $thirdparty)
	{
		global $langs, $user;

		$lines = '';
		if ((string) $contact->poste !== '') {
			$lines .= '<div class="cm-ctx-text">'.dol_escape_htmltag((string) $contact->poste).'</div>';
		}
		foreach (array('phone_pro' => 'PhonePro', 'phone_mobile' => 'PhoneMobile') as $field => $label) {
			if ((string) $contact->$field !== '') {
				$lines .= self::line($langs->trans($label), dol_print_phone((string) $contact->$field, (string) $contact->country_code, (int) $contact->id, (int) $contact->socid, 'AC_TEL', ' ', 'phone'));
			}
		}
		if ((int) $contact->socid > 0 && (!$thirdparty || (int) $thirdparty->id !== (int) $contact->socid)) {
			$tp = $this->targets->fetchVisible('societe', (int) $contact->socid, $user);
			if ($tp) {
				$lines .= self::line($langs->trans('ThirdParty'), self::link('societe', $tp));
			}
		}
		$h = $this->cardOpen('contact', $contact);
		$h .= '<div class="cm-ctx-card-head"><span class="cm-ctx-ref">'.self::link('contact', $contact).'</span>'.$this->attachButton('contact', $contact).'</div>';
		$h .= '<div class="cm-ctx-lines">'.$lines.'</div>';
		$h .= '</div>';
		return $h;
	}

	/**
	 * Card of the project: status, dates, opportunity, budget, open tasks, link to its Emails tab
	 *
	 * @param  Project $project   Project
	 * @param  bool    $suggested Found as a suggestion only (the third party's single open project)
	 * @return string HTML
	 */
	private function projectCard($project, $suggested)
	{
		global $langs;

		$langs->load('projects');
		$lines = '<div class="cm-ctx-text">'.dol_escape_htmltag((string) $project->title).'</div>';
		if (!empty($project->date_start) || !empty($project->date_end)) {
			$lines .= self::line($langs->trans('ConvomailContextDates'), self::day($project->date_start).(!empty($project->date_end) ? ' – '.self::day($project->date_end) : ''));
		}
		if (getDolGlobalString('PROJECT_USE_OPPORTUNITIES') && !empty($project->usage_opportunity)) {
			if ($project->opp_percent !== '' && $project->opp_percent !== null) {
				$lines .= self::line($langs->trans('OpportunityProbability'), dol_escape_htmltag(price((float) $project->opp_percent, 0, $langs, 1, 0)).' %');
			}
			if (self::amount($project->opp_amount) !== '' && (float) $project->opp_amount > 0) {
				$lines .= self::line($langs->trans('OpportunityAmount'), self::amount($project->opp_amount));
			}
		}
		if ((float) $project->budget_amount > 0 && self::showAmounts()) {
			$lines .= self::line($langs->trans('Budget'), self::amount($project->budget_amount));
		}
		$sql = 'SELECT COUNT(t.rowid) as nb FROM '.$this->db->prefix().'projet_task as t WHERE t.fk_projet = '.((int) $project->id).' AND (t.progress IS NULL OR t.progress < 100)';
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if ($obj && (int) $obj->nb > 0) {
			$url = DOL_URL_ROOT.'/projet/tasks.php?id='.((int) $project->id);
			$lines .= self::line($langs->trans('ConvomailContextOpenTasks'), '<a target="_blank" rel="noopener" href="'.dol_escape_htmltag($url).'">'.((int) $obj->nb).'</a>');
		}
		$emails = dol_buildpath('/convomail/project_emails.php', 1).'?id='.((int) $project->id);
		$lines .= '<div class="cm-ctx-text"><a target="_blank" rel="noopener" href="'.dol_escape_htmltag($emails).'">'.img_picto('', 'fa-envelope', 'class="pictofixedwidth"').$langs->trans('ConvomailContextProjectEmails').'</a></div>';

		$h = $this->cardOpen('project', $project);
		$h .= '<div class="cm-ctx-card-head"><span class="cm-ctx-ref">'.self::link('project', $project).'</span><span class="cm-ctx-status">'.$project->getLibStatut(5).$this->attachButton('project', $project).'</span></div>';
		$h .= '<div class="cm-ctx-lines">'.$lines.'</div>';
		if ($suggested) {
			$h .= '<div class="cm-ctx-reasons"><span class="cm-ctx-reason">'.$langs->trans('ConvomailContextSuggested').'</span></div>';
		}
		$h .= '</div>';
		return $h;
	}
}
