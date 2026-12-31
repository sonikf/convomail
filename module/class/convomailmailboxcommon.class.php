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
 * \file    class/convomailmailboxcommon.class.php
 * \ingroup convomail
 * \brief   What every IMAP client (Horde, Webklex) does the same way: folder roles and tree, caches, sorting, previews
 */

/**
 * Class ConvomailMailboxCommon
 */
class ConvomailMailboxCommon
{
	/** Mail server clients a site may pick with the hidden setting CONVOMAIL_IMAP_CLIENT (Horde when not set) */
	const CLIENTS = array('horde', 'webklex');

	/**
	 * Mail server client this site uses: 'horde' (default) or 'webklex' (core's bundled library)
	 *
	 * @return string
	 */
	public static function clientName()
	{
		$name = getDolGlobalString('CONVOMAIL_IMAP_CLIENT', 'horde');
		return in_array($name, self::CLIENTS, true) ? $name : 'horde';
	}

	/**
	 * New mail server client for an account, of the kind chosen by clientName()
	 *
	 * @param  ConvomailAccount        $account Account
	 * @return ConvomailMailboxClient
	 */
	public static function newClient($account)
	{
		if (self::clientName() === 'webklex') {
			dol_include_once('/convomail/class/webklexmailboxclient.class.php');
			return new ConvomailWebklexMailboxClient($account);
		}
		dol_include_once('/convomail/class/hordemailboxclient.class.php');
		return new ConvomailHordeMailboxClient($account);
	}

	/** Seconds a search result is reused while the folder has not changed */
	const SEARCH_CACHE_TTL = 600;

	/** Orders of the message list: newest arrival first (default), oldest, correspondent, subject, size */
	const SORTS = array('date_desc', 'date_asc', 'from_asc', 'from_desc', 'to_asc', 'to_desc', 'subject_asc', 'subject_desc', 'size_desc', 'size_asc');

	/** Folder names tried when the server does not flag a \Sent folder */
	const SENT_FALLBACK_NAMES = array('Sent', 'INBOX.Sent', 'Sent Items', 'Sent Messages', '[Gmail]/Sent Mail', 'INBOX/Sent');

	/**
	 * Folders in tree order: standard folders first (mail-client order), then the others by name, each followed by
	 * its subfolders. Hierarchy is read after the personal namespace prefix: on servers that keep every folder under
	 * "INBOX.", "INBOX.Clients" is a top-level folder, as mail apps show it. A standard folder (Sent, Trash...) is
	 * always top level. A subfolder whose parent isn't listed (not subscribed, or not a real folder such as
	 * "[Gmail]") goes under its nearest listed ancestor, showing the parts in between.
	 *
	 * Adds to each folder: parent (name, '' at the top), depth, children (count), display (shown name) and path
	 * (all parts, for menus).
	 *
	 * @param  array<string,array<string,mixed>>          $folders Folders by name
	 * @param  array{prefix:string,delimiter:string}|false $ns      Personal namespace
	 * @return array<int,array<string,mixed>>
	 */
	public static function tree(array $folders, $ns)
	{
		$prefix = ($ns && $ns['prefix'] !== '') ? $ns['prefix'] : '';
		foreach ($folders as $name => $f) {
			$d = $f['delimiter'];
			$inns = ($prefix !== '' && stripos($name, $prefix) === 0);
			$rel = $inns ? substr($name, strlen($prefix)) : $name;
			$parts = ($d !== '') ? explode($d, $rel) : array($rel);
			$parent = '';
			$shown = array(end($parts));
			if ($f['role'] === '') {
				for ($k = count($parts) - 1; $k >= 1; $k--) {
					$candidate = ($inns ? $prefix : '').implode($d, array_slice($parts, 0, $k));
					if (isset($folders[$candidate]) && $candidate !== $name) {
						$parent = $candidate;
						break;
					}
					array_unshift($shown, $parts[$k - 1]);	// a level that isn't listed: shown in the name
				}
			}
			$folders[$name]['parent'] = $parent;
			$folders[$name]['display'] = implode(' › ', $shown);
			$folders[$name]['path'] = implode(' › ', $parts);
		}
		$kids = array();
		foreach ($folders as $name => $f) {
			$kids[$f['parent']][] = $name;
			if ($f['parent'] !== '') {
				$folders[$f['parent']]['children']++;
			}
		}
		$order = array('inbox' => 0, 'drafts' => 1, 'templates' => 2, 'sent' => 3, 'archive' => 4, 'junk' => 5, 'trash' => 6, '' => 9);
		$sortkids = function (array $names) use ($folders, $order) {
			usort($names, function ($a, $b) use ($folders, $order) {
				$c = $order[$folders[$a]['role']] <=> $order[$folders[$b]['role']];
				return $c !== 0 ? $c : strcasecmp($folders[$a]['display'], $folders[$b]['display']);
			});
			return $names;
		};
		$out = array();
		$walk = function ($parent, $depth) use (&$walk, &$out, &$folders, $kids, $sortkids) {
			foreach ($sortkids($kids[$parent] ?? array()) as $name) {
				$folders[$name]['depth'] = $depth;
				$out[] = $folders[$name];
				$walk($name, $depth + 1);
			}
		};
		$walk('', 0);
		return $out;
	}

	/**
	 * Role of a folder from its SPECIAL-USE attributes, else from common names
	 *
	 * @param  string   $name       Folder name
	 * @param  string[] $attributes Lower-cased attributes
	 * @return string
	 */
	public static function role($name, array $attributes)
	{
		if (strcasecmp($name, 'INBOX') === 0) {
			return 'inbox';
		}
		$byattribute = array(
			'sent'    => '\\sent',
			'drafts'  => '\\drafts',
			'junk'    => '\\junk',
			'trash'   => '\\trash',
			'archive' => '\\archive',
		);
		foreach ($byattribute as $role => $attribute) {
			if (in_array($attribute, $attributes, true)) {
				return $role;
			}
		}
		$base = strtolower(preg_replace('/^(INBOX[.\/]|\[Gmail\]\/)/i', '', $name));
		$bynames = array(
			'sent'    => array('sent', 'sent items', 'sent messages', 'sent mail'),
			'drafts'  => array('drafts', 'draft'),
			'templates' => array('templates', 'template'),	// no SPECIAL-USE flag; the name Thunderbird gives it
			'junk'    => array('junk', 'spam', 'junk e-mail', 'junk email'),
			'trash'   => array('trash', 'deleted items', 'deleted messages', 'bin'),
			'archive' => array('archive', 'archives', 'all mail'),
		);
		foreach ($bynames as $role => $names) {
			if (in_array($base, $names, true)) {
				return $role;
			}
		}
		return '';
	}

	/**
	 * Most messages a list (folder or search result) may have to be sorted on correspondent, subject or size.
	 * The first such sort of a folder fetches every envelope: about 2 s of CPU per 20,000 messages, more on
	 * shared hosting. Hidden setting CONVOMAIL_SORT_MAX_MESSAGES, default 50,000.
	 *
	 * @return int
	 */
	public static function sortMaxMessages()
	{
		return getDolGlobalInt('CONVOMAIL_SORT_MAX_MESSAGES', 50000);
	}

	/**
	 * File keeping one search result of the current user, '' if there is nowhere to keep it.
	 * Old results are removed now and then.
	 *
	 * @param  array<int,mixed> $key Values identifying the search and the folder state
	 * @return string
	 */
	public static function searchCacheFile(array $key)
	{
		global $conf, $user;

		if (empty($conf->convomail->dir_output) || !is_object($user)) {
			return '';
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		$dir = $conf->convomail->dir_output.'/temp/search';
		if (!is_dir($dir) && dol_mkdir($dir) < 0) {
			return '';
		}
		if (mt_rand(1, 20) === 1) {
			foreach ((array) glob($dir.'/*.json') as $old) {
				if (dol_now() - (int) @filemtime($old) > self::SEARCH_CACHE_TTL) {
					dol_delete_file($old, 1, 1, 1, null, false, 0);
				}
			}
		}
		return $dir.'/'.((int) $user->id).'-'.md5(json_encode($key)).'.json';
	}

	/**
	 * What a folder cache file keeps under a key (arrival times, sort keys), by UID; empty when the file is missing,
	 * damaged, or from before the folder's UIDVALIDITY changed
	 *
	 * @param  string $file     Cache file ('' for none)
	 * @param  string $validity Current UIDVALIDITY of the folder
	 * @param  string $key      arrival or keys
	 * @return array<mixed>
	 */
	public static function readFolderCache($file, $validity, $key)
	{
		if ($file === '' || !is_readable($file)) {
			return array();
		}
		$cached = json_decode((string) @file_get_contents($file), true);
		if (!is_array($cached) || !is_scalar($cached['uidvalidity'] ?? null) || !is_array($cached[$key] ?? null)) {
			return array();
		}
		return (string) $cached['uidvalidity'] === $validity ? $cached[$key] : array();
	}

	/**
	 * File keeping what is known of a folder of a mailbox (shared by its users): arrival times or sort keys,
	 * '' if there is nowhere to keep them
	 *
	 * @param  int    $accountid Mailbox account
	 * @param  string $folder    Folder
	 * @param  string $kind      arrival or sort
	 * @return string
	 */
	public static function folderCacheFile($accountid, $folder, $kind)
	{
		global $conf;

		if (empty($conf->convomail->dir_output) || empty($accountid)) {
			return '';
		}
		$dir = $conf->convomail->dir_output.'/temp/arrival';
		if (!is_dir($dir) && dol_mkdir($dir) < 0) {
			return '';
		}
		return $dir.'/'.((int) $accountid).'-'.md5($folder).($kind === 'sort' ? '.sort' : '').'.json';
	}

	/**
	 * UIDs (newest first) in the order of a sort on keys: sender, first recipient, subject, size. Ties keep the newest
	 * first, empty values go last whatever the direction.
	 *
	 * @param  int[]                                         $uids UIDs, newest first
	 * @param  array<int,array{0:string,1:string,2:string,3:int}> $keys Keys by UID
	 * @param  string                                        $sort One of self::SORTS other than date_*
	 * @return int[]
	 */
	public static function orderByKeys(array $uids, array $keys, $sort)
	{
		/** @var Translate|null $langs */
		global $langs;
		list($field, $dir) = explode('_', $sort);
		$col = array('from' => 0, 'to' => 1, 'subject' => 2, 'size' => 3)[$field];
		$collator = ($col !== 3 && class_exists('Collator')) ? new Collator(is_object($langs) ? $langs->defaultlang : 'en_US') : null;
		// One native sort on collation keys (byte order = the language's order), then the newest first for ties:
		// a PHP comparison callback costs several times more on a big folder, at every page load
		$values = array();
		$rank = array();
		$sorted = array();
		$empty = array();
		foreach ($uids as $i => $uid) {
			$value = $keys[$uid][$col];
			if ($col !== 3) {
				$value = (string) $value;
				// Empty last whatever the direction
				if ($value === '') {
					$empty[] = $uid;
					continue;
				}
				$sortkey = $collator ? $collator->getSortKey($value) : false;
				$value = is_string($sortkey) ? $sortkey : $value;
			}
			$values[] = $value;
			$rank[] = $i;
			$sorted[] = $uid;
		}
		array_multisort($values, ($dir === 'desc' ? SORT_DESC : SORT_ASC), ($col === 3 ? SORT_NUMERIC : SORT_STRING), $rank, SORT_ASC, SORT_NUMERIC, $sorted);
		return array_merge($sorted, $empty);
	}

	/**
	 * Text as a sort key: valid UTF-8, lower case, trimmed
	 *
	 * @param  string $text Text
	 * @return string
	 */
	public static function sortText($text)
	{
		if (!mb_check_encoding($text, 'UTF-8')) {
			$text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
		}
		return trim(mb_strtolower($text, 'UTF-8'));
	}

	/**
	 * Raw value of a header in a header block
	 *
	 * @param  string      $rawheaders Header block
	 * @param  string      $name       Header name
	 * @return string|null             Unfolded value, null when absent
	 */
	public static function rawHeader($rawheaders, $name)
	{
		if (preg_match('/^'.preg_quote($name, '/').':[ \t]*(.*(?:\r?\n[ \t]+.*)*)/mi', $rawheaders, $m)) {
			return trim((string) preg_replace('/\r?\n[ \t]+/', ' ', $m[1]));
		}
		return null;
	}

	/**
	 * Preview text of a message: tags and quoted lines dropped, whitespace squeezed, 160 characters
	 *
	 * @param  string $text UTF-8 text of the first text part (or its start)
	 * @param  bool   $html The part is HTML
	 * @return string
	 */
	public static function snippetText($text, $html)
	{
		if ($html) {
			$text = preg_replace('#<(style|script|head)[^>]*>.*?</\1>#is', ' ', $text);
			$text = html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</p>#i', "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		// Drop quoted lines and "On ... wrote:" lines, then squeeze whitespace
		$lines = array();
		foreach (preg_split('/\r?\n/', $text) as $line) {
			$line = trim($line);
			if ($line === '' || $line[0] === '>' || preg_match('/wrote:$/i', $line)) {
				continue;
			}
			$lines[] = $line;
		}
		return dol_trunc(trim(preg_replace('/\s+/u', ' ', implode(' ', $lines))), 160, 'right', 'UTF-8', 1);
	}

	/**
	 * Sort key of a subject: without Re: / Fwd: (and their translations), lower case
	 *
	 * @param  string $subject Subject
	 * @return string
	 */
	public static function subjectSortKey($subject)
	{
		return (string) preg_replace('/^\s*((re|fwd?|aw|wg|tr|sv|ΑΠ|ΣΧΕΤ|ΠΡΘ)\s*(\[\d+\])?\s*:\s*)+/iu', '', self::sortText($subject));
	}
	/**
	 * Addresses of a header as written (RFC 5322): quoted names, comments, groups. Names stay as written (encoded
	 * words not decoded); comments are dropped; a group gives its members.
	 *
	 * @param  string                                     $raw Header value, unfolded
	 * @return array<int,array{name:string,email:string}>      Email in lower case
	 */
	public static function parseAddressList($raw)
	{
		$out = array();
		$len = strlen($raw);
		$phrase = array();	// words of the display name, or of the address when there are no angle brackets
		$angle = null;
		$i = 0;
		while ($i < $len) {
			$c = $raw[$i];
			if ($c === '"') {
				$word = '';
				$i++;
				while ($i < $len && $raw[$i] !== '"') {
					if ($raw[$i] === '\\' && $i + 1 < $len) {
						$i++;
					}
					$word .= $raw[$i];
					$i++;
				}
				$i++;
				$phrase[] = $word;
			} elseif ($c === '(') {
				$depth = 1;
				$i++;
				while ($i < $len && $depth > 0) {
					if ($raw[$i] === '\\') {
						$i++;
					} elseif ($raw[$i] === '(') {
						$depth++;
					} elseif ($raw[$i] === ')') {
						$depth--;
					}
					$i++;
				}
			} elseif ($c === '<') {
				$end = strpos($raw, '>', $i);
				$angle = substr($raw, $i + 1, ($end === false ? $len : $end) - $i - 1);
				$angle = preg_replace('/^(@[^:]*:)/', '', $angle);	// old source route
				$i = ($end === false) ? $len : $end + 1;
			} elseif ($c === ',' || $c === ';') {
				self::flushAddress($phrase, $angle, $out);
				$i++;
			} elseif ($c === ':') {
				$phrase = array();	// group name: its members follow
				$i++;
			} elseif ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n") {
				$i++;
			} else {
				$start = $i;
				while ($i < $len && strpos(" \t\r\n\"(<,;:", $raw[$i]) === false) {
					$i++;
				}
				$phrase[] = substr($raw, $start, $i - $start);
			}
		}
		self::flushAddress($phrase, $angle, $out);
		return $out;
	}

	/**
	 * End of one address in parseAddressList(): add it to the list, then start the next
	 *
	 * @param  string[]                              $phrase Words read (display name, or the address without brackets)
	 * @param  string|null                           $angle  Address between angle brackets, null when none
	 * @param-out null                               $angle
	 * @param  array<int,array{name:string,email:string}> $out    Addresses so far
	 * @return void
	 */
	private static function flushAddress(array &$phrase, &$angle, array &$out)
	{
		if ($angle !== null) {
			$out[] = array('name' => trim(implode(' ', $phrase)), 'email' => strtolower(trim($angle)));
		} elseif ($phrase) {
			$addr = implode('', $phrase);
			if (strpos($addr, '@') !== false) {
				$out[] = array('name' => '', 'email' => strtolower($addr));
			}
		}
		$phrase = array();
		$angle = null;
	}
}
