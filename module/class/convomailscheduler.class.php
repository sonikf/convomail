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
 * \file    class/convomailscheduler.class.php
 * \ingroup convomail
 * \brief   Send later: emails waiting in the Drafts folder until their time (llx_convomail_scheduled)
 *
 * The compose page saves the email as a draft (ConvomailTransport::store()) and schedule() records when to send it.
 * The scheduled job runDue() opens each due draft the way the compose page opens a draft, sends it as the user who
 * scheduled it with the same transport, logs it on the agenda and deletes the draft. Opening the draft in compose,
 * or saving or sending it from there, cancels the schedule: the draft may change, and the copy in Drafts is the
 * email that goes.
 */

dol_include_once('/convomail/lib/convomail.lib.php');
dol_include_once('/convomail/class/convomailaccount.class.php');
dol_include_once('/convomail/class/hordemailboxclient.class.php');
dol_include_once('/convomail/class/convomailrenderer.class.php');
dol_include_once('/convomail/class/convomailtransport.class.php');
dol_include_once('/convomail/class/convomaillogger.class.php');
dol_include_once('/convomail/class/convomailmatcher.class.php');
dol_include_once('/convomail/class/convomailtracker.class.php');

/**
 * Class ConvomailScheduler
 */
class ConvomailScheduler
{
	const STATUS_WAITING = 0;
	const STATUS_SENDING = 2;
	const STATUS_SENT = 1;
	const STATUS_FAILED = -1;
	const STATUS_CANCELLED = 9;

	/** Emails sent per run of the scheduled job: the rest wait for the next run */
	const MAX_PER_RUN = 20;

	/** An email marked sending for longer than this belongs to a run that died: it is marked not sent, never retried */
	const STALE_SECONDS = 900;

	/** Slack after the job's interval before it counts as not running (servers often run Dolibarr's jobs hourly) */
	const LATE_SECONDS = 3600;

	/** Label of the scheduled job (modConvomail) */
	const JOB_LABEL = 'ConvomailCronSendScheduled';

	/** @var array{ok:bool,reason:string,interval:int}|null jobState() of this request */
	private static $jobState = null;

	/** @var DoliDB */
	public $db;

	/** @var string Error */
	public $error = '';

	/** @var string[] Errors (core's scheduled jobs read them when a run fails) */
	public $errors = array();

	/** @var int Entity of the scheduled job (core sets it before a run) */
	public $entity;

	/** @var string Output of the scheduled job */
	public $output = '';

	/**
	 * @param DoliDB $db Database
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Record an email of the Drafts folder to send at a time
	 *
	 * @param  User             $user       User who schedules (the email is sent as this user)
	 * @param  ConvomailAccount $account    Account it is sent from
	 * @param  string           $folder     Drafts folder
	 * @param  int              $uid        UID of the draft
	 * @param  string           $msgid      Message-ID of the draft, without brackets
	 * @param  int              $when       Timestamp
	 * @param  string           $subject    Subject, for the list
	 * @param  string           $recipients Recipients, for the list
	 * @return int                          Id, <0 if KO
	 */
	public function schedule(User $user, ConvomailAccount $account, $folder, $uid, $msgid, $when, $subject, $recipients)
	{
		$sql = 'INSERT INTO '.$this->db->prefix().'convomail_scheduled (entity, fk_account, fk_user, draft_folder, draft_uid, draft_msgid, subject, recipients, date_send, status, date_creation, tms)';
		$sql .= ' VALUES ('.((int) $account->entity).', '.((int) $account->id).', '.((int) $user->id).", '".$this->db->escape($folder)."', ".((int) $uid);
		$sql .= ", '".$this->db->escape(dol_trunc($msgid, 250, 'right', 'UTF-8', 1))."', '".$this->db->escape(dol_trunc($subject, 250, 'right', 'UTF-8', 1))."'";
		$sql .= ", '".$this->db->escape(dol_trunc($recipients, 500, 'right', 'UTF-8', 1))."', '".$this->db->idate($when)."', ".self::STATUS_WAITING.", '".$this->db->idate(dol_now())."', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return (int) $this->db->last_insert_id($this->db->prefix().'convomail_scheduled');
	}

	/**
	 * The user's waiting schedule of a draft
	 *
	 * @param  User   $user      User who scheduled it
	 * @param  int    $accountid Account
	 * @param  string $folder    Folder
	 * @param  int    $uid       UID
	 * @return ?object           Row (rowid, date_send as timestamp)
	 */
	public function forDraft(User $user, $accountid, $folder, $uid)
	{
		if ($accountid <= 0 || $uid <= 0 || $folder === '') {
			return null;
		}
		$sql = 'SELECT rowid, date_send FROM '.$this->db->prefix().'convomail_scheduled';
		$sql .= ' WHERE fk_user = '.((int) $user->id).' AND fk_account = '.((int) $accountid).' AND draft_uid = '.((int) $uid)." AND draft_folder = '".$this->db->escape($folder)."'";
		$sql .= ' AND status = '.self::STATUS_WAITING.$this->db->plimit(1);
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if (!$obj) {
			return null;
		}
		$obj->date_send = $this->db->jdate($obj->date_send);
		return $obj;
	}

	/**
	 * Cancel the user's waiting schedule of a draft (it was opened, saved again or sent from the compose page). Only the
	 * user's own: the account, folder and uid come from the form.
	 *
	 * @param  User   $user      User who scheduled it
	 * @param  int    $accountid Account
	 * @param  string $folder    Folder
	 * @param  int    $uid       UID
	 * @return int               Schedules cancelled
	 */
	public function cancelForDraft(User $user, $accountid, $folder, $uid)
	{
		if ($accountid <= 0 || $uid <= 0 || $folder === '') {
			return 0;
		}
		$sql = 'UPDATE '.$this->db->prefix().'convomail_scheduled SET tms = \''.$this->db->idate(dol_now()).'\', status = '.self::STATUS_CANCELLED;
		$sql .= ' WHERE fk_user = '.((int) $user->id).' AND fk_account = '.((int) $accountid).' AND draft_uid = '.((int) $uid)." AND draft_folder = '".$this->db->escape($folder)."'";
		$sql .= ' AND status = '.self::STATUS_WAITING;
		$resql = $this->db->query($sql);
		return $resql ? (int) $this->db->affected_rows($resql) : 0;
	}

	/**
	 * Cancel one schedule of the user (the draft stays in Drafts)
	 *
	 * @param  User $user User
	 * @param  int  $id   Schedule
	 * @return bool
	 */
	public function cancel(User $user, $id)
	{
		$sql = 'UPDATE '.$this->db->prefix().'convomail_scheduled SET tms = \''.$this->db->idate(dol_now()).'\', status = '.self::STATUS_CANCELLED;
		$sql .= ' WHERE rowid = '.((int) $id).' AND fk_user = '.((int) $user->id).' AND status IN ('.self::STATUS_WAITING.', '.self::STATUS_FAILED.')';
		$resql = $this->db->query($sql);
		return $resql && $this->db->affected_rows($resql) > 0;
	}

	/**
	 * The user's scheduled emails still to send, and those that failed
	 *
	 * @param  User $user User
	 * @return array<int,object> Rows (date_send as timestamp)
	 */
	public function listForUser(User $user)
	{
		$out = array();
		$sql = 'SELECT s.rowid, s.fk_account, s.draft_folder, s.draft_uid, s.subject, s.recipients, s.date_send, s.status, s.error, a.email as account_email';
		$sql .= ' FROM '.$this->db->prefix().'convomail_scheduled as s';
		$sql .= ' INNER JOIN '.$this->db->prefix().'convomail_account as a ON a.rowid = s.fk_account';
		$sql .= ' WHERE s.fk_user = '.((int) $user->id).' AND s.status IN ('.self::STATUS_WAITING.', '.self::STATUS_SENDING.', '.self::STATUS_FAILED.')';
		$sql .= ' ORDER BY s.date_send ASC'.$this->db->plimit(100);
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$obj->date_send = $this->db->jdate($obj->date_send);
			$out[] = $obj;
		}
		return $out;
	}

	/**
	 * Whether scheduled emails can go: the Scheduled jobs module is on, this module's job is enabled, and the server
	 * runs Dolibarr's jobs (the job ran, or was created, within its interval plus LATE_SECONDS). Send later is offered
	 * only then, so an email can't wait forever with nobody told.
	 *
	 * @return array{ok:bool,reason:string,interval:int} reason: lang key of why not; interval: the job's, in seconds
	 */
	public function jobState()
	{
		global $conf;

		if (self::$jobState !== null) {
			return self::$jobState;
		}
		$state = array('ok' => false, 'reason' => 'ConvomailSendLaterNoCron', 'interval' => 0);
		if (isModEnabled('cron')) {
			$state['reason'] = 'ConvomailSendLaterJobOff';
			$sql = 'SELECT status, frequency, unitfrequency, datelastrun, datec FROM '.$this->db->prefix().'cronjob';
			$sql .= " WHERE label = '".$this->db->escape(self::JOB_LABEL)."' AND entity IN (0, ".((int) $conf->entity).')';
			$sql .= ' ORDER BY status DESC'.$this->db->plimit(1);
			$resql = $this->db->query($sql);
			$obj = $resql ? $this->db->fetch_object($resql) : null;
			if ($obj && (int) $obj->status === 1) {
				$state['interval'] = max(60, (int) $obj->frequency * (int) $obj->unitfrequency);
				$last = $this->db->jdate($obj->datelastrun ?: $obj->datec);
				if ($last && dol_now() - (int) $last <= $state['interval'] + self::LATE_SECONDS) {
					$state['ok'] = true;
					$state['reason'] = '';
				} else {
					$state['reason'] = 'ConvomailSendLaterNotRunning';
				}
			}
		}
		self::$jobState = $state;
		return $state;
	}

	/**
	 * Whether a waiting email is overdue: past its time by more than the job's interval plus LATE_SECONDS
	 *
	 * @param  object $row Row of listForUser()
	 * @return bool
	 */
	public function isLate($row)
	{
		$state = $this->jobState();
		return (int) $row->status === self::STATUS_WAITING && dol_now() - (int) $row->date_send > max($state['interval'], 300) + self::LATE_SECONDS;
	}

	/**
	 * The user's emails that were not sent and that they have not been told about yet; they are then marked told.
	 * Shown once on the pages the user works in (convomail_scheduled_notices()); the Mail accounts tab keeps
	 * listing them until removed.
	 *
	 * @param  User $user User
	 * @return array<int,object> Rows (rowid, subject, error)
	 */
	public function takeUnnotified(User $user)
	{
		$out = array();
		$sql = 'SELECT rowid, subject, error FROM '.$this->db->prefix().'convomail_scheduled';
		$sql .= ' WHERE fk_user = '.((int) $user->id).' AND status = '.self::STATUS_FAILED.' AND notified = 0';
		$sql .= ' ORDER BY date_send ASC'.$this->db->plimit(20);
		$resql = $this->db->query($sql);
		$ids = array();
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$out[] = $obj;
			$ids[] = (int) $obj->rowid;
		}
		if ($ids) {
			$this->db->query('UPDATE '.$this->db->prefix().'convomail_scheduled SET notified = 1 WHERE rowid IN ('.$this->db->sanitize(implode(',', $ids)).')');
		}
		return $out;
	}

	/**
	 * Scheduled job: send the emails whose time has come
	 *
	 * @return int 0 if OK, <0 if some failed (see $this->output)
	 */
	public function runDue()
	{
		global $conf, $langs;

		$langs->loadLangs(array('main', 'mails', 'convomail@convomail'));
		$now = dol_now();
		// A run that died while sending leaves its emails "sending". It may have died after the mail server took the
		// email, and the draft is deleted only after that: sending again could send it twice. So the user is told and
		// decides (the draft is still in Drafts), rather than the job guessing.
		$interrupted = $this->db->query('UPDATE '.$this->db->prefix().'convomail_scheduled SET tms = \''.$this->db->idate(dol_now()).'\', status = '.self::STATUS_FAILED
			.", error = '".$this->db->escape($langs->transnoentitiesnoconv('ConvomailScheduledInterrupted'))."', notified = 0"
			.' WHERE entity = '.((int) $conf->entity).' AND status = '.self::STATUS_SENDING." AND tms < '".$this->db->idate($now - self::STALE_SECONDS)."'");
		// Counted as not sent, so the job reports an error; read now, before the next query replaces the count
		$failed = $interrupted ? (int) $this->db->affected_rows($interrupted) : 0;

		$sql = 'SELECT rowid FROM '.$this->db->prefix().'convomail_scheduled';
		// This company's emails only: on a multi-company install each company's job sends its own, with its settings
		$sql .= ' WHERE entity = '.((int) $conf->entity).' AND status = '.self::STATUS_WAITING." AND date_send <= '".$this->db->idate($now)."'";
		$sql .= ' ORDER BY date_send ASC'.$this->db->plimit(self::MAX_PER_RUN);
		$resql = $this->db->query($sql);
		$ids = array();
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}
		$sent = 0;
		foreach ($ids as $id) {
			// Taken by this run only: another run started meanwhile finds it no longer waiting
			$taken = $this->db->query('UPDATE '.$this->db->prefix().'convomail_scheduled SET tms = \''.$this->db->idate(dol_now()).'\', status = '.self::STATUS_SENDING.' WHERE rowid = '.((int) $id).' AND status = '.self::STATUS_WAITING);
			if (!$taken || $this->db->affected_rows($taken) < 1) {
				continue;
			}
			$eventid = $this->sendOne($id);
			if ($eventid >= 0) {
				$sent++;
				$this->db->query('UPDATE '.$this->db->prefix().'convomail_scheduled SET tms = \''.$this->db->idate(dol_now()).'\', status = '.self::STATUS_SENT.', error = NULL, fk_actioncomm = '.($eventid > 0 ? (int) $eventid : 'NULL').' WHERE rowid = '.((int) $id));
			} else {
				$failed++;
				dol_syslog(__METHOD__.' scheduled email '.$id.': '.$this->error, LOG_WARNING);
				$this->db->query('UPDATE '.$this->db->prefix().'convomail_scheduled SET tms = \''.$this->db->idate(dol_now()).'\', status = '.self::STATUS_FAILED.", error = '".$this->db->escape(dol_trunc($this->error, 2000))."', notified = 0 WHERE rowid = ".((int) $id));
			}
		}
		$this->output = $langs->transnoentitiesnoconv('ConvomailScheduledRun', $sent, $failed);
		// What core shows next to the output when the run fails; each row keeps its own reason
		$this->error = $failed ? $langs->transnoentitiesnoconv('ConvomailScheduledRunError') : '';
		return $failed ? -1 : 0;
	}

	/**
	 * Send one scheduled email: its draft, as the user who scheduled it
	 *
	 * @param  int $id Schedule
	 * @return int     Event id (0 if sent but not logged), <0 if not sent (see $this->error)
	 */
	private function sendOne($id)
	{
		global $conf, $langs, $user;

		$this->error = '';
		$resql = $this->db->query('SELECT fk_account, fk_user, draft_folder, draft_uid, draft_msgid FROM '.$this->db->prefix().'convomail_scheduled WHERE rowid = '.((int) $id));
		$row = $resql ? $this->db->fetch_object($resql) : null;
		if (!$row) {
			$this->error = 'Not found';
			return -1;
		}

		// Sent as the user who scheduled it, with their rights at sending time
		$sender = new User($this->db);
		if ($sender->fetch((int) $row->fk_user) <= 0 || empty($sender->status)) {
			$this->error = $langs->transnoentitiesnoconv('ConvomailScheduledNoUser');
			return -1;
		}
		$sender->loadRights();
		$account = new ConvomailAccount($this->db);
		if ($account->fetch((int) $row->fk_account) <= 0 || !$account->canSend($sender) || (int) $account->status !== ConvomailAccount::STATUS_ENABLED
			|| !$sender->hasRight('convomail', 'message', 'send')) {
			$this->error = $langs->transnoentitiesnoconv('ConvomailErrorChooseAccount');
			return -1;
		}

		$client = new ConvomailHordeMailboxClient($account);
		$folder = (string) $row->draft_folder;
		$uid = (int) $row->draft_uid;
		$message = $client->fetchMessage($folder, $uid, false);
		// The draft must still be the one scheduled (a mail app may have replaced it)
		if (!is_array($message) || trim((string) $message['msgid'], '<>') !== (string) $row->draft_msgid) {
			$this->error = $langs->transnoentitiesnoconv('ConvomailScheduledDraftGone', $folder);
			$client->close();
			return -1;
		}

		$context = array();
		if (is_string($message['draft_context'] ?? null) && $message['draft_context'] !== '') {
			parse_str($message['draft_context'], $parsed);
			foreach (array('socid', 'projectid', 'originid', 'contactid', 'receipt', 'track') as $k) {
				$context[$k] = is_numeric($parsed[$k] ?? null) ? (int) $parsed[$k] : 0;
			}
			$context['origin'] = (string) preg_replace('/[^a-z0-9_]/i', '', is_string($parsed['origin'] ?? null) ? $parsed['origin'] : '');
			$context['inreplyto'] = trim((string) preg_replace('/[^\x21-\x7E]/', '', is_string($parsed['inreplyto'] ?? null) ? $parsed['inreplyto'] : ''), '<>');
		}

		// The draft as the compose page opens it: its text with its images, its attachments
		$attachmentbase = dol_buildpath('/convomail/attachment.php', 2).'?accountid='.((int) $account->id).'&folder='.urlencode($folder).'&uid='.$uid;
		$renderer = new ConvomailRenderer($client, $folder, $uid, $message, $attachmentbase);
		$body = $renderer->cleanBody(false, true, true);
		$to = convomail_message_addresses($message, 'to');
		$cc = convomail_message_addresses($message, 'cc');
		$bcc = convomail_message_addresses($message, 'bcc');
		$subject = convomail_message_text($message, 'subject');

		$dir = $conf->convomail->dir_temp.'/'.((int) $sender->id).'-scheduled-'.((int) $id).'-'.mt_rand(1000, 9999);
		$files = array();
		$parts = $renderer->attachments();
		foreach ($renderer->inlineImages() as $img) {
			if (!in_array(strtolower((string) $img['cid']), $renderer->embeddedCids, true)) {
				$parts[] = $img;	// an image too large to stay in the text goes as an attachment, as in compose
			}
		}
		foreach ($parts as $part) {
			$content = $client->fetchPart($folder, $uid, (string) $part['id']);
			$name = dol_sanitizeFileName(convomail_part_filename($part));
			if ($content === false) {
				$this->error = $langs->transnoentitiesnoconv('ErrorFailedToSaveFile').': '.$name;
				break;
			}
			dol_mkdir($dir);
			file_put_contents($dir.'/'.$name, $content['data']);
			dolChmod($dir.'/'.$name);
			if (!convomail_virus_free($dir.'/'.$name, $name)) {
				$this->error = $langs->transnoentitiesnoconv('ErrorFileIsInfectedWithAVirus').': '.$name;
				break;
			}
			$files[] = array('path' => $dir.'/'.$name, 'mime' => $part['type'] ?: dol_mimetype($name), 'name' => $name);
		}
		if ($this->error !== '') {
			$client->close();
			dol_delete_dir_recursive($dir);
			return -1;
		}

		$socid = (int) ($context['socid'] ?? 0);
		$projectid = (int) ($context['projectid'] ?? 0);
		$matcher = new ConvomailMatcher($this->db);
		$recipients = array_merge(ConvomailMatcher::parseAddresses($to), ConvomailMatcher::parseAddresses($cc), ConvomailMatcher::parseAddresses($bcc));
		$match = $matcher->matchRecipients($recipients);
		if ($socid <= 0 && $match['socid'] > 0) {
			$socid = (int) $match['socid'];
		}
		$contactids = array_keys($match['contacts']);
		if (!empty($context['contactid']) && !in_array($context['contactid'], $contactids)) {
			$contactids[] = $context['contactid'];
		}
		$origin = (string) ($context['origin'] ?? '');
		$originid = (int) ($context['originid'] ?? 0);
		$inreplyto = (string) ($context['inreplyto'] ?? '');
		$readreceipt = !empty($context['receipt']) ? 1 : 0;
		$trackkey = (!empty($context['track']) && ConvomailTracker::isEnabled()) ? ConvomailTracker::newKey() : '';
		$trackid = ConvomailTransport::buildTrackId(array('projectid' => $projectid, 'origin' => $origin, 'originid' => $originid, 'socid' => $socid,
			'contactid' => !empty($contactids) ? $contactids[0] : 0));

		// The transport and the agenda see the sender as the current user (Sent copy, triggers, event author)
		$eventid = 0;
		$saveduser = $user;
		$user = $sender;
		try {
			$transport = new ConvomailTransport($this->db);
			$result = $transport->send($account, array(
				'to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'subject' => $subject, 'body' => $body, 'files' => $files, 'trackid' => $trackid,
				'in_reply_to' => $inreplyto, 'upload_dir_tmp' => $dir, 'read_receipt' => $readreceipt, 'track_key' => $trackkey,
			), $sender);
			if ($result < 0) {
				$this->error = trim($transport->error.' '.implode(' ', $transport->errors));
				$client->close();
				dol_delete_dir_recursive($dir);
				return -1;
			}
			$logger = new ConvomailLogger($this->db);
			$eventid = $logger->logSent($sender, $account, array(
				'msgid' => $transport->msgid, 'in_reply_to' => $inreplyto, 'subject' => $subject, 'body' => convomail_strip_data_images($body),
				'to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'socid' => $socid, 'contactids' => $contactids, 'userids' => array(),
				'projectid' => $projectid, 'origin' => $origin, 'originid' => $originid, 'files' => $files,
				'sent_folder' => $transport->sentFolder, 'sent_uid' => $transport->sentUid, 'read_receipt' => $readreceipt, 'track_key' => $trackkey,
			));
		} finally {
			$user = $saveduser;
		}
		$client->close();
		dol_delete_dir_recursive($dir);
		ConvomailTransport::deleteDraft($account, $folder, $uid);
		return $eventid > 0 ? (int) $eventid : 0;
	}
}
