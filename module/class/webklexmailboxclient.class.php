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
 * \file    class/webklexmailboxclient.class.php
 * \ingroup convomail
 * \brief   IMAP implementation of ConvomailMailboxClient over core's bundled Webklex php-imap (includes/webklex)
 *
 * The same behaviour as ConvomailHordeMailboxClient, for comparison and for sites where Horde is not wanted.
 * Webklex gives the connection; commands go through ConvomailWebklexProtocol so that only headers, structure and
 * single parts are fetched, as with Horde.
 */
dol_include_once('/convomail/class/mailboxclientinterface.class.php');
dol_include_once('/convomail/class/convomailmailboxcommon.class.php');
dol_include_once('/convomail/class/convomailcharset.class.php');

/**
 * Class ConvomailWebklexMailboxClient
 */
class ConvomailWebklexMailboxClient implements ConvomailMailboxClient
{
	/** @var ConvomailAccount */
	private $account;

	/** @var ConvomailWebklexProtocol|null */
	private $imap = null;

	/** @var string */
	private $error = '';

	/** @var int Seconds to wait for the server; set before the first call (see setTimeout()) */
	private $timeout = 15;

	/**
	 * @param ConvomailAccount $account Account to connect with
	 */
	public function __construct(ConvomailAccount $account)
	{
		$this->account = $account;
		self::loadLibrary();
	}

	/**
	 * Core's Webklex autoloader, then the command layer on top of it
	 *
	 * @return bool
	 */
	public static function loadLibrary()
	{
		if (!class_exists('\Webklex\PHPIMAP\Connection\Protocols\ImapProtocol', false)) {
			$autoload = DOL_DOCUMENT_ROOT.'/includes/webklex/php-imap/vendor/autoload.php';
			if (!is_readable($autoload)) {
				return false;
			}
			require_once $autoload;
		}
		dol_include_once('/convomail/class/convomailwebklexprotocol.class.php');
		return class_exists('ConvomailWebklexProtocol', false);
	}

	/**
	 * Wait longer for the server, for slow operations such as a search in message text.
	 * Takes effect only before the connection is opened.
	 *
	 * @param  int  $seconds Seconds
	 * @return void
	 */
	public function setTimeout($seconds)
	{
		$this->timeout = max(5, (int) $seconds);
	}

	/**
	 * Open and log in, once
	 *
	 * @return ConvomailWebklexProtocol
	 * @throws Exception
	 */
	private function connect()
	{
		if ($this->imap && $this->imap->connected()) {
			return $this->imap;
		}
		if (!self::loadLibrary()) {
			throw new Exception('Webklex php-imap not found in includes/webklex');
		}
		// Checked again at every connection, not only when the account was saved: the name may point elsewhere since
		$host = strtolower(trim((string) $this->account->imap_host));
		if (!ConvomailAccount::isHostAllowed($host)) {
			global $langs;
			$langs->load('convomail@convomail');
			throw new Exception($langs->transnoentitiesnoconv('ConvomailErrorHostNotAllowed', $host));
		}
		$encryption = in_array($this->account->imap_encryption, array('ssl', 'tls'), true) ? $this->account->imap_encryption : false;
		$imap = new ConvomailWebklexProtocol(true, $encryption);
		$imap->setConnectionTimeout($this->timeout);
		try {
			$imap->connect($this->account->imap_host, (int) $this->account->imap_port);
		} catch (Exception $e) {
			$previous = $e->getPrevious();
			throw new Exception('Connection to '.$this->account->imap_host.' failed: '.($previous ? $previous->getMessage() : $e->getMessage()));
		}
		if (getDolGlobalInt('CONVOMAIL_DEBUG_MODE') && class_exists('ConvomailHordeMailboxClient')) {
			$file = ConvomailHordeMailboxClient::traceFile();
			if ($file !== '') {
				$imap->trace = fopen($file, 'a') ?: null;
				// A PHP fatal error (time or memory limit, type error) ends the page without passing through fail(): the
				// trace says which one and where
				$trace = $file;
				register_shutdown_function(function () use ($trace) {
					$error = error_get_last();
					if ($error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
						@file_put_contents($trace, 'FATAL: '.$error['message'].' ('.basename($error['file']).':'.$error['line'].")\n", FILE_APPEND);
					}
				});
			}
		}
		$imap->command('CAPABILITY');
		if ($this->account->isOAuth()) {
			dol_include_once('/convomail/class/convomailoauth.class.php');
			$oauth = new ConvomailOAuth($this->account->db);
			$token = $oauth->accessToken($this->account);
			if ($token === '') {
				throw new Exception($oauth->error);
			}
			$answer = $imap->xoauth2((string) $this->account->login, $token);
		} else {
			$answer = $imap->command('LOGIN', array(array('q', (string) $this->account->login), array('q', (string) $this->account->getPassword())));
		}
		if ($answer['status'] !== 'OK') {
			throw new Exception('Login failed: '.$answer['text']);
		}
		// Capabilities change after login
		if ($answer['code'] === '' || stripos($answer['code'], 'CAPABILITY') !== 0) {
			$imap->command('CAPABILITY');
		}
		$this->imap = $imap;
		return $imap;
	}

	/**
	 * Run a command; NO is an error
	 *
	 * @param  string                                     $command Command
	 * @param  array<int,string|array{0:string,1:string}> $args    Arguments (see ConvomailWebklexProtocol::command())
	 * @return array{status:string,text:string,code:string,untagged:array<int,array<int|string,mixed>>}
	 * @throws Exception
	 */
	private function run($command, array $args = array())
	{
		$answer = $this->connect()->command($command, $args);
		if ($answer['status'] !== 'OK') {
			throw new Exception($command.': '.$answer['text']);
		}
		return $answer;
	}

	/**
	 * Quoted folder name argument
	 *
	 * @param  string                $name UTF-8 name
	 * @return array{0:string,1:string}
	 */
	private static function box($name)
	{
		return array('q', ConvomailWebklexProtocol::encodeName($name));
	}

	/**
	 * Whether the server has a capability
	 *
	 * @param  string $cap Capability
	 * @return bool
	 */
	private function has($cap)
	{
		return in_array(strtoupper($cap), $this->connect()->capabilities, true);
	}

	/**
	 * Folders matching a pattern, with their attributes (lower case) and delimiter
	 *
	 * @param  string $pattern    LIST pattern
	 * @param  bool   $subscribed Subscribed ones (that still exist) instead of all
	 * @return array<string,array{attributes:string[],delimiter:string}>
	 * @throws Exception
	 */
	private function listBoxes($pattern, $subscribed = false)
	{
		$extended = $this->has('LIST-EXTENDED');
		if ($subscribed) {
			$answer = $extended ? $this->run('LIST', array('(SUBSCRIBED)', '""', self::box($pattern))) : $this->run('LSUB', array('""', self::box($pattern)));
		} elseif ($extended && $this->has('SPECIAL-USE')) {
			$answer = $this->run('LIST', array('""', self::box($pattern), 'RETURN (SPECIAL-USE)'));
		} else {
			$answer = $this->run('LIST', array('""', self::box($pattern)));
		}
		$out = array();
		foreach ($answer['untagged'] as $u) {
			$type = strtoupper((string) ($u[0] ?? ''));
			if (($type !== 'LIST' && $type !== 'LSUB') || !isset($u[3])) {
				continue;
			}
			$attributes = array_map('strtolower', is_array($u[1]) ? array_map('strval', $u[1]) : array());
			if ($subscribed && in_array('\\nonexistent', $attributes, true)) {
				continue;
			}
			$out[ConvomailWebklexProtocol::decodeName((string) $u[3])] = array('attributes' => $attributes, 'delimiter' => (string) $u[2]);
		}
		return $out;
	}

	/**
	 * STATUS of folders
	 *
	 * @param  string[]                         $names Folders
	 * @param  string                           $items Items, for example 'MESSAGES UNSEEN'
	 * @return array<string,array<string,int|string>> Lower-case keys by folder; a folder that fails is left out
	 * @throws Exception
	 */
	private function statusOf(array $names, $items)
	{
		$out = array();
		foreach ($names as $name) {
			$answer = $this->connect()->command('STATUS', array(self::box($name), '('.$items.')'));
			if ($answer['status'] !== 'OK') {
				continue;
			}
			foreach ($answer['untagged'] as $u) {
				if (strtoupper((string) ($u[0] ?? '')) === 'STATUS' && isset($u[2]) && is_array($u[2])) {
					$values = array();
					$n = count($u[2]);
					for ($i = 0; $i + 1 < $n; $i += 2) {
						$values[strtolower((string) $u[2][$i])] = $u[2][$i + 1];
					}
					$out[$name] = $values;
				}
			}
		}
		return $out;
	}

	/**
	 * Subscribed folders other than INBOX: empty when the server keeps no subscriptions
	 *
	 * @return string[]
	 */
	private function subscribedNames()
	{
		try {
			$names = array_keys($this->listBoxes('*', true));
		} catch (Exception $e) {
			return array();
		}
		return array_values(array_filter(array_map('strval', $names), function ($name) {
			return strcasecmp($name, 'INBOX') !== 0;
		}));
	}

	/**
	 * Log in, then log out.
	 *
	 * @return bool
	 */
	public function testConnection()
	{
		try {
			$this->connect();
			$this->close();
			return true;
		} catch (Throwable $e) {
			$this->fail($e);
			$this->imap = null;
			return false;
		}
	}

	/**
	 * @return string
	 */
	public function findSentFolder()
	{
		try {
			$list = $this->listBoxes('*');
			foreach ($list as $name => $info) {
				if (in_array('\\sent', $info['attributes'], true)) {
					return (string) $name;
				}
			}
			$names = array_map('strval', array_keys($list));
			foreach (ConvomailMailboxCommon::SENT_FALLBACK_NAMES as $candidate) {
				foreach ($names as $name) {
					if (strcasecmp($name, $candidate) === 0) {
						return $name;
					}
				}
			}
			return '';
		} catch (Throwable $e) {
			$this->fail($e);
			return '';
		}
	}

	/**
	 * @param  string $name Folder name
	 * @return bool
	 */
	public function createFolder($name)
	{
		try {
			if (empty($this->listBoxes($name))) {
				$this->run('CREATE', array(self::box($name)));
			}
			// Subscribed only when the server keeps subscriptions (see ConvomailHordeMailboxClient::createFolder())
			if (!empty($this->subscribedNames())) {
				$answer = $this->connect()->command('SUBSCRIBE', array(self::box($name)));
				if ($answer['status'] !== 'OK') {
					dol_syslog('Convomail: could not subscribe to '.$name.': '.$answer['text'], LOG_WARNING);
				}
			}
			return true;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @return array{prefix:string,delimiter:string}|false
	 */
	public function folderNamespace()
	{
		try {
			if ($this->has('NAMESPACE')) {
				foreach ($this->run('NAMESPACE')['untagged'] as $u) {
					// * NAMESPACE (("prefix" "delim")) other shared
					if (strtoupper((string) ($u[0] ?? '')) === 'NAMESPACE' && isset($u[1][0]) && is_array($u[1][0])) {
						return array('prefix' => ConvomailWebklexProtocol::decodeName((string) $u[1][0][0]), 'delimiter' => (string) ($u[1][0][1] ?? '/'));
					}
				}
			}
			$list = $this->listBoxes('INBOX');
			$info = reset($list) ?: array();
			return array('prefix' => '', 'delimiter' => !empty($info['delimiter']) ? (string) $info['delimiter'] : '/');
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string $name Folder name
	 * @return array{messages:int,children:int}|false
	 */
	public function folderStatus($name)
	{
		try {
			$status = $this->statusOf(array($name), 'MESSAGES');
			if (!isset($status[$name])) {
				throw new Exception('STATUS '.$name.' failed');
			}
			$list = $this->listBoxes($name);
			$info = reset($list) ?: array();
			$delimiter = !empty($info['delimiter']) ? (string) $info['delimiter'] : '';
			$children = $delimiter === '' ? array() : $this->listBoxes($name.$delimiter.'*');
			return array('messages' => (int) ($status[$name]['messages'] ?? 0), 'children' => count($children));
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * What arrived in a folder since a UID, and the unread counts of other folders (see the interface)
	 *
	 * @param  string   $folder   Folder shown
	 * @param  int      $sinceUid Highest UID the page knows; -1 when unknown
	 * @param  string[] $others   Other folders whose unread count is shown
	 * @return array{uidvalidity:string,uidnext:int,messages:int,new:int,newest:int,unseen:array<string,int>}|false
	 */
	public function pollFolder($folder, $sinceUid, array $others)
	{
		try {
			$names = array_values(array_unique(array_merge(array($folder), $others)));
			$status = $this->statusOf($names, 'MESSAGES UNSEEN UIDNEXT UIDVALIDITY');
			if (!isset($status[$folder])) {
				throw new Exception('STATUS '.$folder.' failed');
			}
			$cur = $status[$folder];
			$uidnext = (int) ($cur['uidnext'] ?? 0);
			$result = array(
				'uidvalidity' => (string) ($cur['uidvalidity'] ?? ''),
				'uidnext'     => $uidnext,
				'messages'    => (int) ($cur['messages'] ?? 0),
				'new'         => 0,
				'newest'      => max(0, $uidnext - 1),
				'unseen'      => array(),
			);
			foreach ($status as $name => $counts) {
				$result['unseen'][(string) $name] = (int) ($counts['unseen'] ?? 0);
			}
			if ($sinceUid >= 0 && $uidnext > $sinceUid + 1) {
				$fromuid = max($sinceUid + 1, $uidnext - 1000);
				$this->connect()->selectFolder($folder);
				$found = array_filter($this->searchAnswer($this->run('UID SEARCH', array('UID', $fromuid.':'.($uidnext - 1)))), function ($uid) use ($sinceUid) {
					return $uid > $sinceUid;
				});
				$result['new'] = count($found) + ($fromuid > $sinceUid + 1 ? $fromuid - $sinceUid - 1 : 0);
				$result['newest'] = $found ? max($found) : $result['newest'];
			}
			return $result;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * UIDs of a SEARCH (or ESEARCH) answer
	 *
	 * @param  array{untagged:array<int,array<int|string,mixed>>} $answer Answer
	 * @return int[]
	 */
	private function searchAnswer(array $answer)
	{
		$uids = array();
		foreach ($answer['untagged'] as $u) {
			if (strtoupper((string) ($u[0] ?? '')) === 'SEARCH') {
				foreach (array_slice($u, 1) as $v) {
					if (is_scalar($v) && ctype_digit((string) $v)) {
						$uids[] = (int) $v;
					}
				}
			}
		}
		return $uids;
	}

	/**
	 * @param  string $from Current name
	 * @param  string $to   New name
	 * @return bool
	 */
	public function renameFolder($from, $to)
	{
		try {
			$list = $this->listBoxes($from);
			$info = reset($list) ?: array();
			$delimiter = !empty($info['delimiter']) ? (string) $info['delimiter'] : '';
			$subscribed = $this->subscribedNames();
			$imap = $this->connect();
			if ($imap->selected === $from) {
				$imap->command('UNSELECT');
				$imap->selected = '';
			}
			$this->run('RENAME', array(self::box($from), self::box($to)));
			foreach ($subscribed as $old) {
				if ($old !== $from && ($delimiter === '' || strpos($old, $from.$delimiter) !== 0)) {
					continue;
				}
				$new = $to.substr($old, strlen($from));
				$a = $imap->command('SUBSCRIBE', array(self::box($new)));
				$b = $imap->command('UNSUBSCRIBE', array(self::box($old)));
				if ($a['status'] !== 'OK' || $b['status'] !== 'OK') {
					dol_syslog('Convomail: subscription not moved from '.$old.' to '.$new, LOG_WARNING);
				}
			}
			return true;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string $name Folder name
	 * @return bool
	 */
	public function deleteFolder($name)
	{
		try {
			$imap = $this->connect();
			$imap->command('UNSUBSCRIBE', array(self::box($name)));	// not subscribed: nothing to undo
			if ($imap->selected === $name) {
				$imap->command('UNSELECT');
				$imap->selected = '';
			}
			$this->run('DELETE', array(self::box($name)));
			return true;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string   $rawMime Full message
	 * @param  string   $folder  Target folder
	 * @param  string[] $flags   IMAP flags
	 * @return int               UID, 0 if the server does not return it, <0 if KO
	 */
	public function append($rawMime, $folder, array $flags = array())
	{
		try {
			$args = array(self::box($folder));
			if (!empty($flags)) {
				$args[] = '('.implode(' ', $flags).')';
			}
			$args[] = array('l', $rawMime);
			$answer = $this->run('APPEND', $args);
			return preg_match('/^APPENDUID \d+ (\d+)/i', $answer['code'], $m) ? (int) $m[1] : 0;
		} catch (Throwable $e) {
			$this->fail($e);
			return -1;
		}
	}

	/**
	 * @return array<int,array<string,mixed>>|false
	 */
	public function listFolders()
	{
		try {
			$list = $this->listBoxes('*');
			$subscribed = $this->subscribedNames();
			$folders = array();
			foreach ($list as $name => $info) {
				$name = (string) $name;
				$attributes = $info['attributes'];
				if (in_array('\\noselect', $attributes, true) || in_array('\\nonexistent', $attributes, true)) {
					continue;
				}
				if (!empty($subscribed) && !in_array($name, $subscribed, true) && strcasecmp($name, 'INBOX') !== 0 && $name !== (string) $this->account->sent_folder) {
					continue;
				}
				$delimiter = $info['delimiter'] !== '' ? $info['delimiter'] : '/';
				$folders[$name] = array(
					'name'      => $name,
					'label'     => (strpos($name, $delimiter) !== false) ? substr($name, strrpos($name, $delimiter) + 1) : $name,
					'role'      => ConvomailMailboxCommon::role($name, $attributes),
					'messages'  => 0,
					'unseen'    => 0,
					'delimiter' => $delimiter,
					'parent'    => '',
					'depth'     => 0,
					'children'  => 0,
					'display'   => '',
					'path'      => '',
				);
			}
			foreach ($this->statusOf(array_keys($folders), 'MESSAGES UNSEEN') as $name => $counts) {
				$folders[$name]['messages'] = (int) ($counts['messages'] ?? 0);
				$folders[$name]['unseen'] = (int) ($counts['unseen'] ?? 0);
			}
			return ConvomailMailboxCommon::tree($folders, $this->folderNamespace());
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string $folder Folder
	 * @param  int    $uid    UID
	 * @param  bool   $seen   Read or unread
	 * @return bool
	 */
	public function setSeen($folder, $uid, $seen)
	{
		return $this->setFlag($folder, array((int) $uid), '\\Seen', $seen);
	}

	/**
	 * @param  string $folder Source folder
	 * @param  int[]  $uids   UIDs
	 * @param  string $dest   Destination folder
	 * @return bool
	 */
	public function moveMessages($folder, array $uids, $dest)
	{
		$uids = array_values(array_filter(array_map('intval', $uids)));
		if (empty($uids) || $dest === '' || $dest === $folder) {
			return !empty($uids);
		}
		try {
			$imap = $this->connect();
			$imap->selectFolder($folder);
			$set = ConvomailWebklexProtocol::uidSet($uids);
			if ($this->has('MOVE')) {
				$this->run('UID MOVE', array($set, self::box($dest)));
			} else {
				$this->run('UID COPY', array($set, self::box($dest)));
				$this->expungeUids($set);
			}
			return true;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * Mark deleted and expunge these UIDs only (UID EXPUNGE, UIDPLUS); without UIDPLUS, the other messages marked
	 * deleted are unmarked for the time of the EXPUNGE, as Horde does
	 *
	 * @param  string $set UID set
	 * @return void
	 * @throws Exception
	 */
	private function expungeUids($set)
	{
		$this->run('UID STORE', array($set, '+FLAGS.SILENT', '(\\Deleted)'));
		if ($this->has('UIDPLUS')) {
			$this->run('UID EXPUNGE', array($set));
			return;
		}
		$others = array_diff($this->searchAnswer($this->run('UID SEARCH', array('DELETED'))), $this->expandSet($set));
		if ($others) {
			$this->run('UID STORE', array(ConvomailWebklexProtocol::uidSet($others), '-FLAGS.SILENT', '(\\Deleted)'));
		}
		$this->run('EXPUNGE');
		if ($others) {
			$this->run('UID STORE', array(ConvomailWebklexProtocol::uidSet($others), '+FLAGS.SILENT', '(\\Deleted)'));
		}
	}

	/**
	 * UIDs of a set written as 3:5,9
	 *
	 * @param  string $set Set
	 * @return int[]
	 */
	private function expandSet($set)
	{
		$out = array();
		foreach (explode(',', $set) as $range) {
			$ends = explode(':', $range);
			$out = array_merge($out, range((int) $ends[0], (int) ($ends[1] ?? $ends[0])));
		}
		return $out;
	}

	/**
	 * @param  string $folder Folder
	 * @param  int[]  $uids   UIDs
	 * @param  string $flag   IMAP flag
	 * @param  bool   $on     Set or clear
	 * @return bool
	 */
	public function setFlag($folder, array $uids, $flag, $on)
	{
		$uids = array_values(array_filter(array_map('intval', $uids)));
		if (empty($uids)) {
			return false;
		}
		try {
			$this->connect()->selectFolder($folder);
			$this->run('UID STORE', array(ConvomailWebklexProtocol::uidSet($uids), ($on ? '+' : '-').'FLAGS.SILENT', '('.$flag.')'));
			return true;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * $Junk / $NotJunk keywords, as ConvomailHordeMailboxClient::setJunkKeywords()
	 *
	 * @param  string $folder Folder
	 * @param  int[]  $uids   UIDs
	 * @param  bool   $junk   Spam or not
	 * @return void
	 */
	public function setJunkKeywords($folder, array $uids, $junk)
	{
		$uids = array_values(array_filter(array_map('intval', $uids)));
		if (empty($uids)) {
			return;
		}
		try {
			if ($this->has('X-GM-EXT-1')) {
				return;
			}
			$imap = $this->connect();
			$imap->selectFolder($folder);
			if (!in_array('\\*', $imap->selectinfo['permanentflags'] ?? array(), true)) {
				return;
			}
			$set = ConvomailWebklexProtocol::uidSet($uids);
			$this->run('UID STORE', array($set, '+FLAGS.SILENT', '('.($junk ? '$Junk' : '$NotJunk').')'));
			$this->run('UID STORE', array($set, '-FLAGS.SILENT', '('.($junk ? '$NotJunk' : '$Junk').')'));
		} catch (Exception $e) {
			// The move still happens without them
		}
	}

	/**
	 * @param  string $folder Folder
	 * @param  int[]  $uids   UIDs
	 * @return bool
	 */
	public function deleteMessages($folder, array $uids)
	{
		$uids = array_values(array_filter(array_map('intval', $uids)));
		if (empty($uids)) {
			return false;
		}
		try {
			$this->connect()->selectFolder($folder);
			$this->expungeUids(ConvomailWebklexProtocol::uidSet($uids));
			return true;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string $role       Role
	 * @param  string $createName Name to create when missing
	 * @return string
	 */
	public function findFolderByRole($role, $createName = '')
	{
		$folders = $this->listFolders();
		if ($folders !== false) {
			foreach ($folders as $f) {
				if ($f['role'] === $role) {
					return $f['name'];
				}
			}
		}
		if ($createName !== '' && $this->createFolder($createName)) {
			return $createName;
		}
		return '';
	}

	/** @var string[] Headers fetched raw with the envelope (as ConvomailHordeMailboxClient::RAW_HEADERS) */
	const RAW_HEADERS = array('References', 'In-Reply-To', 'Subject', 'From', 'To', 'Cc', 'Reply-To');

	/**
	 * Fetch items of some messages, by UID
	 *
	 * @param  string                            $folder Folder
	 * @param  int[]                             $uids   UIDs
	 * @param  string                            $items  Items, for example '(FLAGS ENVELOPE)'
	 * @return array<int,array<string,mixed>>            Items by upper-case name (BODY[...] keys as the server wrote them)
	 * @throws Exception
	 */
	private function fetch($folder, array $uids, $items)
	{
		$out = array();
		if (empty($uids)) {
			return $out;
		}
		$this->connect()->selectFolder($folder);
		foreach (array_chunk($uids, 2000) as $chunk) {
			$answer = $this->run('UID FETCH', array(ConvomailWebklexProtocol::uidSet($chunk), $items));
			foreach ($answer['untagged'] as $u) {
				if (!isset($u[1], $u[2]) || !is_string($u[1]) || strtoupper($u[1]) !== 'FETCH' || !is_array($u[2])) {
					continue;
				}
				$data = array();
				$n = count($u[2]);
				for ($i = 0; $i + 1 < $n; $i += 2) {
					$key = strtoupper((string) $u[2][$i]);
					$key = preg_replace('/^BODY\.PEEK/', 'BODY', $key);
					$data[$key] = $u[2][$i + 1];
				}
				if (isset($data['UID'])) {
					$out[(int) $data['UID']] = $data;
				}
			}
		}
		return $out;
	}

	/**
	 * UIDs matching search criteria (UID SEARCH, CHARSET UTF-8)
	 *
	 * @param  string                                     $folder   Folder
	 * @param  array<int,string|array{0:string,1:string}> $criteria Criteria (see ConvomailWebklexProtocol::command())
	 * @return int[]
	 * @throws Exception
	 */
	private function search($folder, array $criteria)
	{
		$this->connect()->selectFolder($folder);
		return $this->searchAnswer($this->run('UID SEARCH', array_merge(array('CHARSET', 'UTF-8'), $criteria)));
	}

	/**
	 * Date as IMAP search wants it: 2-Nov-2026
	 *
	 * @param  int    $time Timestamp
	 * @return string
	 */
	private static function searchDate($time)
	{
		return gmdate('j-M-Y', $time);
	}

	/**
	 * Part tree of a BODYSTRUCTURE, numbered as ConvomailHordeMailboxClient numbers them: '1' for a single part,
	 * '0' for a top multipart and 1, 2, 1.1... for its parts; a message/rfc822 part holds its body as id.1, id.2...
	 *
	 * @param  mixed                                $bs     BODYSTRUCTURE list
	 * @param  string                               $id     Id of this part
	 * @param  array<int,array<string,mixed>>       $flat   Parts in tree order (as Horde's contentTypeMap())
	 * @return void
	 */
	private static function structure($bs, $id, array &$flat)
	{
		if (!is_array($bs)) {
			return;
		}
		if (isset($bs[0]) && is_array($bs[0])) {
			// Multipart: parts, then subtype and parameters
			$n = 0;
			$children = array();
			foreach ($bs as $item) {
				if (is_array($item) && isset($item[0]) && (is_array($item[0]) || is_string($item[0])) && count($item) > 2 && !self::isParamList($item)) {
					$children[] = $item;
				} else {
					break;
				}
			}
			$rest = array_slice($bs, count($children));
			$subtype = strtolower((string) ($rest[0] ?? 'mixed'));
			$disposition = (isset($rest[2]) && is_array($rest[2])) ? $rest[2] : null;
			$flat[] = array('id' => $id, 'type' => 'multipart/'.$subtype, 'params' => self::params($rest[1] ?? null),
				'disposition' => $disposition ? strtolower((string) $disposition[0]) : '', 'dparams' => self::params($disposition[1] ?? null),
				'cid' => '', 'encoding' => '', 'size' => 0);
			$prefix = ($id === '0') ? '' : (preg_replace('/\.0$/', '', $id).'.');
			foreach ($children as $child) {
				$n++;
				$childid = $prefix.$n;
				if (is_array($child[0])) {
					$childid .= '.0';	// a multipart inside a multipart: its parts are childid.1...
					self::structure($child, $prefix.$n.'.0', $flat);
					continue;
				}
				self::structure($child, $childid, $flat);
			}
			return;
		}
		$type = strtolower((string) $bs[0].'/'.(string) $bs[1]);
		$params = self::params($bs[2] ?? null);
		$ext = 7;	// fields after size
		$part = array('id' => $id, 'type' => $type, 'params' => $params, 'cid' => trim((string) ($bs[3] ?? ''), ' <>'),
			'encoding' => strtolower((string) ($bs[5] ?? '')), 'size' => (int) ($bs[6] ?? 0), 'disposition' => '', 'dparams' => array());
		if ($type === 'message/rfc822') {
			$ext = 10;	// envelope, body structure, lines
		} elseif (strpos($type, 'text/') === 0) {
			$ext = 8;	// lines
		}
		$disposition = $bs[$ext + 1] ?? null;
		if (is_array($disposition)) {
			$part['disposition'] = strtolower((string) ($disposition[0] ?? ''));
			$part['dparams'] = self::params($disposition[1] ?? null);
		}
		$flat[] = $part;
		if ($type === 'message/rfc822' && isset($bs[8]) && is_array($bs[8])) {
			if (isset($bs[8][0]) && is_array($bs[8][0])) {
				self::structure($bs[8], $id.'.0', $flat);
			} else {
				self::structure($bs[8], $id.'.1', $flat);
			}
		}
	}

	/**
	 * Whether a list is a parameter list ("name" "value" ...) rather than a body part
	 *
	 * @param  array<int,mixed> $item List
	 * @return bool
	 */
	private static function isParamList(array $item)
	{
		foreach ($item as $v) {
			if (!is_string($v)) {
				return false;
			}
		}
		return count($item) % 2 === 0 && !in_array(strtolower((string) ($item[0] ?? '')), array('text', 'image', 'application', 'audio', 'video', 'message', 'multipart', 'font', 'model'), true);
	}

	/**
	 * Parameters of a part, lower-case names, RFC 2231 continuations and charsets put together
	 *
	 * @param  mixed                 $list ("name" "value" ...) or NIL
	 * @return array<string,string>        Values in UTF-8
	 */
	private static function params($list)
	{
		$out = array();
		if (!is_array($list)) {
			return $out;
		}
		$pieces = array();
		$n = count($list);
		for ($i = 0; $i + 1 < $n; $i += 2) {
			$name = strtolower((string) $list[$i]);
			$value = (string) $list[$i + 1];
			if (preg_match('/^([^*]+)\*(?:(\d+)\*?|)$/', $name, $m) && strpos($name, '*') !== false) {
				$encoded = substr($name, -1) === '*';
				$pieces[$m[1]][(int) ($m[2] ?? 0)] = array($value, $encoded);
				continue;
			}
			$out[$name] = ConvomailCharset::decodeHeader($value);
		}
		foreach ($pieces as $name => $parts) {
			ksort($parts);
			$charset = '';
			$bytes = '';
			foreach ($parts as $k => $piece) {
				list($value, $encoded) = $piece;
				if ($encoded && $k === array_key_first($parts) && preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $m)) {
					$charset = $m[1];
					$value = $m[2];
				}
				$bytes .= $encoded ? rawurldecode($value) : $value;
			}
			$out[$name] = ConvomailCharset::toUtf8($bytes, strtolower($charset));
		}
		return $out;
	}

	/**
	 * File name of a part: the disposition's filename, else the type's name
	 *
	 * @param  array<string,mixed> $part Part
	 * @return string
	 */
	private static function partName(array $part)
	{
		return (string) ($part['dparams']['filename'] ?? ($part['params']['name'] ?? ''));
	}

	/**
	 * Charset of a part: its parameter, us-ascii for a text part without one
	 *
	 * @param  array<string,mixed> $part Part
	 * @return string
	 */
	private static function partCharset(array $part)
	{
		$charset = strtolower((string) ($part['params']['charset'] ?? ''));
		return ($charset === '' && strpos($part['type'], 'text/') === 0) ? 'us-ascii' : $charset;
	}

	/**
	 * Size of a part once decoded (base64 is 3/4 of its size), as Horde estimates it
	 *
	 * @param  array<string,mixed> $part Part
	 * @return int
	 */
	private static function partSize(array $part)
	{
		return $part['encoding'] === 'base64' ? (int) round($part['size'] * 0.75) : (int) $part['size'];
	}

	/**
	 * First displayable text part: text/plain preferred, else text/html
	 *
	 * @param  array<int,array<string,mixed>> $flat Parts
	 * @return array<string,mixed>|null
	 */
	private static function firstTextPart(array $flat)
	{
		$html = null;
		foreach ($flat as $part) {
			if ($part['disposition'] === 'attachment') {
				continue;
			}
			if ($part['type'] === 'text/plain') {
				return $part;
			}
			if ($part['type'] === 'text/html' && $html === null) {
				$html = $part;
			}
		}
		return $html;
	}

	/**
	 * Addresses of an envelope list, names taken from the raw header (decoded in the body's charset), else from the
	 * envelope
	 *
	 * @param  mixed                                      $list        Envelope address list
	 * @param  string                                     $rawheaders  Raw header block
	 * @param  string                                     $name        Header name
	 * @param  string                                     $bodycharset Charset of the body
	 * @return array<int,array{name:string,email:string}>
	 */
	private static function addresses($list, $rawheaders, $name, $bodycharset)
	{
		$out = array();
		if (!is_array($list)) {
			return $out;
		}
		$names = array();
		$raw = ConvomailMailboxCommon::rawHeader($rawheaders, $name);
		if ($raw !== null && $raw !== '') {
			foreach (ConvomailMailboxCommon::parseAddressList($raw) as $a) {
				if ($a['name'] !== '') {
					$names[$a['email']] = ConvomailCharset::decodeHeader($a['name'], $bodycharset);
				}
			}
		}
		foreach ($list as $a) {
			if (!is_array($a) || $a[3] === null) {
				continue;	// group start or end
			}
			$email = strtolower((string) $a[2].'@'.(string) $a[3]);
			$out[] = array('name' => $names[$email] ?? ConvomailCharset::decodeHeader((string) $a[0], $bodycharset), 'email' => $email);
		}
		return $out;
	}

	/**
	 * Header block fetched with the message (BODY[HEADER.FIELDS (...)] or BODY[HEADER])
	 *
	 * @param  array<string,mixed> $data Fetch items
	 * @return string
	 */
	private static function rawHeaders(array $data)
	{
		foreach ($data as $key => $value) {
			if (strpos($key, 'BODY[HEADER') === 0 && is_string($value)) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Summary fields shared by listMessages() and fetchMessage() (see ConvomailHordeMailboxClient::summary())
	 *
	 * @param  int                       $uid  UID
	 * @param  array<string,mixed>       $data Fetch items: FLAGS, RFC822.SIZE, ENVELOPE, BODYSTRUCTURE, raw headers
	 * @param  array<int,array<string,mixed>> $flat Parts (structure())
	 * @return array<string,mixed>
	 */
	private static function summary($uid, array $data, array $flat)
	{
		$env = is_array($data['ENVELOPE'] ?? null) ? $data['ENVELOPE'] : array_fill(0, 10, null);
		$flags = array_map('strtolower', array_map('strval', is_array($data['FLAGS'] ?? null) ? $data['FLAGS'] : array()));
		$date = time();	// no Date header: now, as Horde
		if (!empty($env[0])) {
			$clean = trim((string) preg_replace('/\([^)]*\)/', '', (string) $env[0]));
			try {
				$date = (new DateTime($clean))->getTimestamp();
			} catch (Exception $e) {
				$date = 0;
			}
		}
		$hasattachments = false;
		foreach ($flat as $part) {
			if ($part['disposition'] === 'attachment' || (self::partName($part) !== '' && strpos($part['type'], 'multipart/') !== 0 && $part['disposition'] !== 'inline')) {
				$hasattachments = true;
				break;
			}
		}
		$rawheaders = self::rawHeaders($data);
		$text = self::firstTextPart($flat);
		$bodycharset = $text ? self::partCharset($text) : '';
		$raw = ConvomailMailboxCommon::rawHeader($rawheaders, 'Subject');
		$subject = ConvomailCharset::decodeHeader($raw !== null ? $raw : (string) $env[1], $bodycharset);
		$references = (string) ConvomailMailboxCommon::rawHeader($rawheaders, 'References');
		$references = trim((string) preg_replace('/\s+/', ' ', $references));
		$inreplyto = trim((string) $env[8], " <>");
		if ($inreplyto === '' && preg_match('/^In-Reply-To:[ \t]*<?([^>\s]+)>?/mi', $rawheaders, $m)) {
			$inreplyto = $m[1];
		}
		return array(
			'uid'             => (int) $uid,
			'references'      => $references,
			'snippet'         => '',
			'msgid'           => trim((string) $env[9], " <>"),
			'subject'         => $subject,
			'date'            => $date,
			'from'            => self::addresses($env[2], $rawheaders, 'From', $bodycharset),
			'to'              => self::addresses($env[5], $rawheaders, 'To', $bodycharset),
			'cc'              => self::addresses($env[6], $rawheaders, 'Cc', $bodycharset),
			'reply_to'        => self::addresses($env[4], $rawheaders, 'Reply-To', $bodycharset),
			'in_reply_to'     => $inreplyto,
			'seen'            => in_array('\\seen', $flags, true),
			'answered'        => in_array('\\answered', $flags, true),
			'flagged'         => in_array('\\flagged', $flags, true),
			'forwarded'       => in_array('$forwarded', $flags, true),
			'size'            => (int) ($data['RFC822.SIZE'] ?? 0),
			'has_attachments' => $hasattachments,
		);
	}

	/**
	 * Fetch items of a page of messages: what summary() needs
	 *
	 * @return string
	 */
	private static function summaryItems()
	{
		return '(UID FLAGS RFC822.SIZE ENVELOPE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS ('.implode(' ', self::RAW_HEADERS).')])';
	}

	/**
	 * Parts of a fetched message
	 *
	 * @param  array<string,mixed>            $data Fetch items with BODYSTRUCTURE
	 * @return array<int,array<string,mixed>>
	 */
	private static function parts(array $data)
	{
		$flat = array();
		if (isset($data['BODYSTRUCTURE']) && is_array($data['BODYSTRUCTURE'])) {
			self::structure($data['BODYSTRUCTURE'], (isset($data['BODYSTRUCTURE'][0]) && is_array($data['BODYSTRUCTURE'][0])) ? '0' : '1', $flat);
		}
		return $flat;
	}

	/**
	 * Summaries with snippets of some messages, in the order of $uids
	 *
	 * @param  string                         $folder Folder
	 * @param  int[]                          $uids   UIDs
	 * @return array<int,array<string,mixed>>
	 * @throws Exception
	 */
	private function summaries($folder, array $uids)
	{
		$messages = array();
		$fetched = $this->fetch($folder, $uids, self::summaryItems());
		$textparts = array();
		$raws = array();
		foreach ($uids as $uid) {
			if (!isset($fetched[$uid])) {
				continue;
			}
			$flat = self::parts($fetched[$uid]);
			$messages[] = self::summary($uid, $fetched[$uid], $flat);
			$raws[$uid] = self::rawHeaders($fetched[$uid]);
			$text = self::firstTextPart($flat);
			if ($text) {
				$textparts[$uid] = $text;
			}
		}
		$bodycharsets = array();
		$snippets = $this->snippets($folder, $textparts, $bodycharsets);
		foreach ($messages as $i => $m) {
			$messages[$i]['snippet'] = $snippets[$m['uid']] ?? '';
			$bodysubject = empty($bodycharsets[$m['uid']]) ? null : self::subjectInBodyCharset($raws[$m['uid']], $bodycharsets[$m['uid']]);
			if ($bodysubject !== null) {
				$messages[$i]['subject'] = $bodysubject;
			}
		}
		return $messages;
	}

	/**
	 * Subject decoded again in the charset detected from the body (see ConvomailHordeMailboxClient)
	 *
	 * @param  string      $rawheaders  Header block
	 * @param  string      $bodycharset Detected charset
	 * @return string|null
	 */
	private static function subjectInBodyCharset($rawheaders, $bodycharset)
	{
		if ($bodycharset === '' || in_array($bodycharset, array('windows-1252', 'iso-8859-1'), true)) {
			return null;
		}
		$raw = ConvomailMailboxCommon::rawHeader($rawheaders, 'Subject');
		if ($raw === null || !preg_match('/[\x80-\xFF]|=\?(?:iso-?8859-1|latin1|windows-1252|cp1252|us-ascii)\?/i', $raw)) {
			return null;
		}
		return ConvomailCharset::decodeHeader($raw, $bodycharset);
	}

	/**
	 * Short previews: the first 1200 bytes of each message's first text part
	 *
	 * @param  string                            $folder       Folder
	 * @param  array<int,array<string,mixed>>    $textparts    uid => text part
	 * @param  array<int,string>                 $bodycharsets Set to uid => charset detected from an undeclared body
	 * @return array<int,string>
	 */
	private function snippets($folder, array $textparts, &$bodycharsets = array())
	{
		$bodycharsets = array();
		$byid = array();
		foreach ($textparts as $uid => $part) {
			$byid[$part['id']][] = $uid;
		}
		$out = array();
		try {
			foreach ($byid as $partid => $uids) {
				$fetched = $this->fetch($folder, $uids, '(UID BODY.PEEK['.$partid.']<0.1200>)');
				foreach ($uids as $uid) {
					$raw = '';
					foreach (($fetched[$uid] ?? array()) as $key => $value) {
						if (strpos($key, 'BODY[') === 0 && is_string($value)) {
							$raw = $value;
						}
					}
					$part = $textparts[$uid];
					$raw = substr($raw, 0, 1200);
					if ($part['encoding'] === 'base64') {
						$raw = preg_replace('/[^A-Za-z0-9+\/=]/', '', $raw);
						$raw = (string) base64_decode(substr($raw, 0, intdiv(strlen($raw), 4) * 4));
					} elseif ($part['encoding'] === 'quoted-printable') {
						$raw = quoted_printable_decode($raw);
					}
					$charset = self::partCharset($part);
					$undeclared = ConvomailCharset::undeclared($raw, $charset);
					if ($undeclared !== '') {
						$bodycharsets[$uid] = $undeclared;
					}
					$out[$uid] = ConvomailMailboxCommon::snippetText(ConvomailCharset::toUtf8($raw, $charset), $part['type'] === 'text/html');
				}
			}
		} catch (Throwable $e) {
			// Previews are optional
		}
		return $out;
	}

	/**
	 * UIDs newest first by arrival (INTERNALDATE), times kept per folder (see ConvomailHordeMailboxClient::newestFirst())
	 *
	 * @param  string              $folder Folder
	 * @param  int[]               $uids   UIDs
	 * @param  bool                $whole  $uids is the whole folder
	 * @param  array<int,int>|null $times  Set to the arrival time by UID
	 * @param-out array<int,int>   $times
	 * @return int[]
	 * @throws Exception
	 */
	private function newestFirst($folder, array $uids, $whole = false, &$times = null)
	{
		$uids = array_values(array_unique(array_map('intval', $uids)));
		$times = array();
		if (empty($uids)) {
			return $uids;
		}
		$validity = $this->uidValidity($folder);
		$file = ConvomailMailboxCommon::folderCacheFile((int) $this->account->id, $folder, 'arrival');
		$known = ConvomailMailboxCommon::readFolderCache($file, $validity, 'arrival');
		$missing = array_values(array_filter($uids, function ($uid) use ($known) {
			return !isset($known[$uid]);
		}));
		if ($missing) {
			foreach (array_chunk($missing, 5000) as $chunk) {
				$fetched = $this->fetch($folder, $chunk, '(UID INTERNALDATE)');
				foreach ($chunk as $uid) {
					$time = 0;
					if (isset($fetched[$uid]['INTERNALDATE'])) {
						$dt = DateTime::createFromFormat('d-M-Y H:i:s O', trim((string) $fetched[$uid]['INTERNALDATE']));
						$time = $dt ? $dt->getTimestamp() : 0;
					}
					$known[$uid] = max(0, $time);
				}
			}
		}
		foreach ($uids as $uid) {
			$times[$uid] = (int) $known[$uid];
		}
		if ($file !== '' && ($missing || ($whole && count($known) > count($uids)))) {
			if (@file_put_contents($file, json_encode(array('uidvalidity' => $validity, 'arrival' => $whole ? $times : $known))) !== false) {
				dolChmod($file);
			}
		}
		usort($uids, function ($a, $b) use ($times) {
			return array($times[$b], $b) <=> array($times[$a], $a);
		});
		return $uids;
	}

	/**
	 * UIDVALIDITY of a folder
	 *
	 * @param  string $folder Folder
	 * @return string
	 * @throws Exception
	 */
	private function uidValidity($folder)
	{
		$status = $this->statusOf(array($folder), 'UIDVALIDITY');
		return (string) ($status[$folder]['uidvalidity'] ?? '');
	}

	/**
	 * UIDs in another order than newest first (see ConvomailHordeMailboxClient::sortUids())
	 *
	 * @param  string $folder Folder
	 * @param  int[]  $uids   UIDs, newest first
	 * @param  string $sort   Order
	 * @param  bool   $whole  $uids is the whole folder
	 * @return int[]
	 * @throws Exception
	 */
	private function sortUids($folder, array $uids, $sort, $whole)
	{
		if ($sort === 'date_asc') {
			return array_reverse($this->newestFirst($folder, $uids));
		}
		$uids = $this->newestFirst($folder, $uids);
		if (empty($uids)) {
			return $uids;
		}
		$validity = $this->uidValidity($folder);
		$file = ConvomailMailboxCommon::folderCacheFile((int) $this->account->id, $folder, 'sort');
		$known = ConvomailMailboxCommon::readFolderCache($file, $validity, 'keys');
		$missing = array_values(array_filter($uids, function ($uid) use ($known) {
			return !isset($known[$uid]);
		}));
		$unsaved = 0;
		foreach (array_chunk($missing, 2000) as $chunk) {
			$fetched = $this->fetch($folder, $chunk, '(UID ENVELOPE RFC822.SIZE)');
			foreach ($chunk as $uid) {
				$env = $fetched[$uid]['ENVELOPE'] ?? null;
				$known[$uid] = is_array($env) ? array(self::sortPerson($env[2]), self::sortPerson($env[5]),
					ConvomailMailboxCommon::subjectSortKey(ConvomailCharset::decodeHeader((string) $env[1])), (int) ($fetched[$uid]['RFC822.SIZE'] ?? 0)) : array('', '', '', 0);
			}
			$unsaved += count($chunk);
			if ($unsaved >= 10000 && $file !== '') {
				$unsaved = 0;
				if (@file_put_contents($file, json_encode(array('uidvalidity' => $validity, 'keys' => $known))) !== false) {
					dolChmod($file);
				}
			}
		}
		$keys = array();
		foreach ($uids as $uid) {
			$k = $known[$uid] ?? null;
			$k = is_array($k) ? $k : array();
			$keys[$uid] = array(is_string($k[0] ?? null) ? $k[0] : '', is_string($k[1] ?? null) ? $k[1] : '', is_string($k[2] ?? null) ? $k[2] : '', is_numeric($k[3] ?? null) ? (int) $k[3] : 0);
		}
		if ($file !== '' && ($missing || ($whole && count($known) > count($uids)))) {
			if (@file_put_contents($file, json_encode(array('uidvalidity' => $validity, 'keys' => $whole ? $keys : $known))) !== false) {
				dolChmod($file);
			}
		}
		return ConvomailMailboxCommon::orderByKeys($uids, $keys, $sort);
	}

	/**
	 * Sort key of the first address of an envelope list: its name, else the address
	 *
	 * @param  mixed  $list Envelope address list
	 * @return string
	 */
	private static function sortPerson($list)
	{
		foreach ((is_array($list) ? $list : array()) as $a) {
			if (!is_array($a) || $a[3] === null) {
				continue;
			}
			$name = trim(ConvomailCharset::decodeHeader((string) $a[0]), " \t\"'");
			return ConvomailMailboxCommon::sortText($name !== '' ? $name : (string) $a[2].'@'.(string) $a[3]);
		}
		return '';
	}

	/**
	 * UIDs matching a search, newest first, kept a few minutes (see ConvomailHordeMailboxClient::searchUids())
	 *
	 * @param  string $folder     Folder
	 * @param  string $searchText Search text
	 * @param  bool   $searchBody Also the message text
	 * @return int[]
	 * @throws Exception
	 */
	private function searchUids($folder, $searchText, $searchBody)
	{
		$status = $this->statusOf(array($folder), 'UIDNEXT UIDVALIDITY MESSAGES');
		$st = $status[$folder] ?? array();
		$cachefile = ConvomailMailboxCommon::searchCacheFile(array((int) $this->account->id, $folder, dol_strtolower($searchText), $searchBody ? 1 : 0,
			$st['uidvalidity'] ?? '', $st['uidnext'] ?? '', $st['messages'] ?? ''));
		if ($cachefile !== '' && is_readable($cachefile) && (dol_now() - (int) filemtime($cachefile)) < ConvomailMailboxCommon::SEARCH_CACHE_TTL) {
			$cached = json_decode((string) file_get_contents($cachefile), true);
			if (is_array($cached)) {
				return array_map('intval', $cached);
			}
		}
		dol_include_once('/convomail/class/convomailsearch.class.php');
		$parsed = ConvomailSearch::parse($searchText);
		$filter = array();
		if ($parsed['from'] !== '') {
			$filter = array_merge($filter, array('FROM', array('q', $parsed['from'])));
		}
		if ($parsed['subject'] !== '') {
			$filter = array_merge($filter, array('SUBJECT', array('q', $parsed['subject'])));
		}
		if ($parsed['since'] !== '') {
			$filter = array_merge($filter, array('SENTSINCE', self::searchDate((int) strtotime($parsed['since'].' UTC'))));
		}
		if ($parsed['until'] !== '') {
			$filter = array_merge($filter, array('SENTBEFORE', self::searchDate((int) strtotime($parsed['until'].' UTC +1 day'))));
		}
		$words = array_slice(array_values(array_filter(preg_split('/\s+/u', $parsed['words']))), 0, 6);
		$criteria = array();
		foreach ($words as $word) {
			if ($searchBody) {
				$criteria = array_merge($criteria, array('TEXT', array('q', $word)));
			} else {
				$criteria = array_merge($criteria, array('OR', 'FROM', array('q', $word), 'OR', 'TO', array('q', $word), 'OR', 'CC', array('q', $word), 'SUBJECT', array('q', $word)));
			}
		}
		$criteria = array_merge($criteria, $filter);
		if (empty($criteria)) {
			$criteria = array('ALL');
		}
		try {
			$uids = $this->search($folder, $criteria);
		} catch (Exception $e) {
			if ($searchBody || empty($words) || !$this->imap || !$this->imap->connected()) {
				throw $e;
			}
			// Servers that refuse OR: one simple search per header and word, then the filters on their own
			$result = null;
			foreach ($words as $word) {
				$matches = array();
				foreach (array('FROM', 'TO', 'CC', 'SUBJECT') as $header) {
					foreach ($this->search($folder, array($header, array('q', $word))) as $uid) {
						$matches[$uid] = true;
					}
				}
				$result = ($result === null) ? $matches : array_intersect_key($result, $matches);
				if (empty($result)) {
					break;
				}
			}
			$uids = array_keys((array) $result);
			if ($filter && $uids) {
				$uids = array_values(array_intersect($uids, $this->search($folder, $filter)));
			}
		}
		$uids = $this->newestFirst($folder, $uids);
		if ($cachefile !== '' && @file_put_contents($cachefile, json_encode($uids)) !== false) {
			dolChmod($cachefile);
		}
		return $uids;
	}

	/**
	 * Most messages a list may have to be sorted on correspondent, subject or size
	 *
	 * @return int
	 */
	public static function sortMaxMessages()
	{
		return ConvomailMailboxCommon::sortMaxMessages();
	}

	/**
	 * @param  string $folder     Folder
	 * @param  int    $offset     Offset
	 * @param  int    $limit      Page size
	 * @param  string $searchText Search text
	 * @param  bool   $searchBody Also search the message text
	 * @param  string $sort       Order
	 * @return array<string,mixed>|false
	 */
	public function listMessages($folder, $offset, $limit, $searchText = '', $searchBody = false, $sort = '')
	{
		try {
			$searchText = trim($searchText);
			if ($searchText === '') {
				$uids = $this->newestFirst($folder, $this->search($folder, array('ALL')), true);
			} else {
				$uids = $this->searchUids($folder, $searchText, $searchBody);
			}
			$unsorted = false;
			if ($sort !== '' && $sort !== 'date_desc' && in_array($sort, ConvomailMailboxCommon::SORTS, true)) {
				if ($sort !== 'date_asc' && count($uids) > ConvomailMailboxCommon::sortMaxMessages()) {
					$unsorted = true;
				} else {
					$uids = $this->sortUids($folder, $uids, $sort, $searchText === '');
				}
			}
			$total = count($uids);
			$pageuids = array_slice($uids, max(0, (int) $offset), max(1, (int) $limit));
			$maxuid = ($searchText === '') ? ($uids ? max($uids) : 0) : -1;
			return array('total' => $total, 'maxuid' => $maxuid, 'unsorted' => $unsorted, 'messages' => $this->summaries($folder, $pageuids));
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * UIDs of a folder newest first, all or matching a search, with arrival times (Combined Inbox)
	 *
	 * @param  string $folder     Folder
	 * @param  string $searchText Search text
	 * @param  bool   $searchBody Also the message text
	 * @return array{uids:int[],arrival:array<int,int>,maxuid:int}|false
	 */
	public function folderUids($folder, $searchText = '', $searchBody = false)
	{
		try {
			$searchText = trim($searchText);
			if ($searchText === '') {
				$uids = $this->newestFirst($folder, $this->search($folder, array('ALL')), true, $times);
			} else {
				$uids = $this->newestFirst($folder, $this->searchUids($folder, $searchText, $searchBody), false, $times);
			}
			return array('uids' => $uids, 'arrival' => $times, 'maxuid' => ($searchText === '') ? ($uids ? max($uids) : 0) : -1);
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * Summaries without text of some messages, each with its arrival time (Combined Inbox)
	 *
	 * @param  string                               $folder Folder
	 * @param  int[]                                $uids   UIDs
	 * @return array<int,array<string,mixed>>|false
	 */
	public function envelopes($folder, array $uids)
	{
		$out = array();
		if (empty($uids)) {
			return $out;
		}
		try {
			$fetched = $this->fetch($folder, $uids, preg_replace('/^\(UID /', '(UID INTERNALDATE ', self::summaryItems()));
			foreach ($uids as $uid) {
				if (!isset($fetched[$uid])) {
					continue;
				}
				$m = self::summary($uid, $fetched[$uid], self::parts($fetched[$uid]));
				$dt = DateTime::createFromFormat('d-M-Y H:i:s O', trim((string) ($fetched[$uid]['INTERNALDATE'] ?? '')));
				$m['arrival'] = $dt ? $dt->getTimestamp() : 0;
				if ($m['arrival'] <= 0) {
					$m['arrival'] = (int) $m['date'];
				}
				$out[(int) $uid] = $m;
			}
			return $out;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string $folder Folder
	 * @param  int    $limit  Summaries at most
	 * @return array{unseen:int,messages:array<int,array<string,mixed>>}|false
	 */
	public function unreadMessages($folder, $limit = 200)
	{
		try {
			$status = $this->statusOf(array($folder), 'UNSEEN');
			$unseen = (int) ($status[$folder]['unseen'] ?? 0);
			if ($unseen === 0) {
				return array('unseen' => 0, 'messages' => array());
			}
			$uids = array_slice($this->newestFirst($folder, $this->search($folder, array('UNSEEN'))), 0, max(1, (int) $limit));
			$fetched = $this->fetch($folder, $uids, '(UID FLAGS ENVELOPE)');
			$messages = array();
			foreach ($uids as $uid) {
				if (isset($fetched[$uid])) {
					$messages[] = self::summary($uid, $fetched[$uid], array());
				}
			}
			return array('unseen' => $unseen, 'messages' => $messages);
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string   $folder    Folder
	 * @param  string[] $ids       Message-IDs to find
	 * @param  int      $before    Sent before (0 = no limit)
	 * @param  string[] $answering Message-IDs whose replies to find
	 * @param  int      $since     Sent after (0 = no limit)
	 * @return array<int,array<string,mixed>>|false
	 */
	public function findRelated($folder, array $ids, $before, array $answering, $since)
	{
		try {
			$searches = array();
			foreach ($ids as $id) {
				$searches[] = array('Message-ID', $id, $before, 'SENTBEFORE');
			}
			foreach ($answering as $id) {
				$searches[] = array('In-Reply-To', $id, $since, 'SENTSINCE');
				$searches[] = array('References', $id, $since, 'SENTSINCE');
			}
			$uids = array();
			foreach ($searches as $s) {
				list($header, $id, $date, $range) = $s;
				$criteria = array('HEADER', $header, array('q', (string) $id));
				if ($date > 0) {
					$criteria = array_merge($criteria, array($range, self::searchDate($range === 'SENTBEFORE' ? $date + 86400 : $date - 86400)));
				}
				foreach ($this->search($folder, $criteria) as $uid) {
					$uids[$uid] = true;
				}
			}
			$uids = array_keys($uids);
			sort($uids, SORT_NUMERIC);
			return $this->summaries($folder, $uids);
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string $folder   Folder
	 * @param  int    $uid      UID
	 * @param  bool   $markSeen Set \Seen
	 * @return array<string,mixed>|false
	 */
	public function fetchMessage($folder, $uid, $markSeen = true)
	{
		try {
			$uid = (int) $uid;
			$fetched = $this->fetch($folder, array($uid), '(UID FLAGS RFC822.SIZE ENVELOPE BODYSTRUCTURE BODY.PEEK[HEADER])');
			if (!isset($fetched[$uid]['BODYSTRUCTURE'])) {
				$this->error = 'Message not found';
				return false;
			}
			$data = $fetched[$uid];
			$flat = self::parts($data);
			$message = self::summary($uid, $data, $flat);
			$rawheaders = self::rawHeaders($data);
			$text = self::firstTextPart($flat);
			$bodycharset = $text ? self::partCharset($text) : '';

			// An 8-bit subject with an unlabelled 8-bit body: the start of the body says which charset both are in
			$raw = ConvomailMailboxCommon::rawHeader($rawheaders, 'Subject');
			if ($raw !== null && $text && ConvomailCharset::headerNeedsDecoding($raw)) {
				$bodycharsets = array();
				$this->snippets($folder, array($uid => $text), $bodycharsets);
				$bodysubject = empty($bodycharsets[$uid]) ? null : self::subjectInBodyCharset($rawheaders, $bodycharsets[$uid]);
				if ($bodysubject !== null) {
					$message['subject'] = $bodysubject;
				}
			}

			$message['bcc'] = self::addresses($data['ENVELOPE'][7] ?? null, $rawheaders, 'Bcc', $bodycharset);
			$message['draft_context'] = (string) ConvomailMailboxCommon::rawHeader($rawheaders, 'X-Convomail-Draft');
			// Mailing list unsubscribe (RFC 2369, RFC 8058), unfolded
			foreach (array('list_unsubscribe' => 'List-Unsubscribe', 'list_unsubscribe_post' => 'List-Unsubscribe-Post') as $key => $name) {
				$message[$key] = preg_match('/^'.$name.':[ \t]*(.*(?:\r?\n[ \t]+.*)*)/mi', $rawheaders, $m) ? trim((string) preg_replace('/\s+/', ' ', $m[1])) : '';
			}
			$message['parts'] = array();
			foreach ($flat as $part) {
				if (strpos($part['type'], 'multipart/') === 0) {
					continue;
				}
				$message['parts'][] = array(
					'id'          => (string) $part['id'],
					'type'        => $part['type'],
					'charset'     => self::partCharset($part),
					'name'        => self::partName($part),
					'disposition' => $part['disposition'],
					'cid'         => $part['cid'],
					'size'        => self::partSize($part),
				);
			}
			if ($markSeen && !$message['seen']) {
				$this->setSeen($folder, $uid, true);
				$message['seen'] = true;
			}
			return $message;
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * @param  string $folder Folder
	 * @param  int    $uid    UID
	 * @param  string $partId Part id
	 * @return array{data:string,type:string,charset:string,name:string}|false
	 */
	public function fetchPart($folder, $uid, $partId)
	{
		if (!preg_match('/^[0-9]+(\.[0-9]+)*$/', (string) $partId)) {
			$this->error = 'Bad part id';
			return false;
		}
		try {
			$uid = (int) $uid;
			$fetched = $this->fetch($folder, array($uid), '(UID BODYSTRUCTURE BODY.PEEK['.$partId.'])');
			$data = $fetched[$uid] ?? array();
			$part = null;
			foreach (self::parts($data) as $p) {
				if ($p['id'] === (string) $partId) {
					$part = $p;
				}
			}
			if (!$part) {
				$this->error = 'Part not found';
				return false;
			}
			$raw = (string) ($data['BODY['.$partId.']'] ?? '');
			if ($part['encoding'] === 'base64') {
				$raw = (string) base64_decode($raw);
			} elseif ($part['encoding'] === 'quoted-printable') {
				$raw = quoted_printable_decode($raw);
			}
			return array('data' => $raw, 'type' => $part['type'], 'charset' => self::partCharset($part), 'name' => self::partName($part));
		} catch (Throwable $e) {
			$this->fail($e);
			return false;
		}
	}

	/**
	 * Debug lines on the order of a folder (see ConvomailHordeMailboxClient::sortDiagnostics())
	 *
	 * @param  string   $folder Folder
	 * @param  int      $count  Messages shown
	 * @return string[]
	 */
	public function sortDiagnostics($folder, $count = 10)
	{
		$lines = array();
		try {
			$caps = array();
			foreach (array('SORT', 'ESORT', 'ESEARCH', 'CONTEXT') as $cap) {
				$caps[] = $cap.'='.($this->has($cap) ? 'yes' : 'no');
			}
			$lines[] = 'Server: '.implode(' ', $caps).' (Webklex client)';
			$used = array_slice($this->newestFirst($folder, $this->search($folder, array('ALL')), true, $times), 0, $count);
			$lines[] = 'Module order (newest arrival first): '.implode(',', $used);
			foreach ($this->fetch($folder, $used, '(UID ENVELOPE INTERNALDATE)') as $uid => $data) {
				$lines[] = sprintf('  uid %d  date %s  arrived %s', $uid, (string) ($data['ENVELOPE'][0] ?? ''), (string) ($data['INTERNALDATE'] ?? ''));
			}
		} catch (Exception $e) {
			$lines[] = 'ERROR: '.$e->getMessage();
		}
		return $lines;
	}

	/**
	 * Keep and log an error: a server answer the client could not read also ends here (not only IMAP errors), so
	 * the page shows "not found" or an error and the log says why
	 *
	 * @param  Throwable $e Error
	 * @return void
	 */
	private function fail(Throwable $e)
	{
		$this->error = $e->getMessage();
		$line = get_class($e).': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')';
		dol_syslog(__CLASS__.' '.$line, ($e instanceof Exception) ? LOG_WARNING : LOG_ERR);
		if ($this->imap && $this->imap->trace) {
			fwrite($this->imap->trace, 'ERROR: '.$line."\n");
		}
	}

	/**
	 * @return string
	 */
	public function getError()
	{
		return $this->error;
	}

	/**
	 * @return void
	 */
	public function close()
	{
		if ($this->imap) {
			$this->imap->close();
			$this->imap = null;
		}
	}
}
