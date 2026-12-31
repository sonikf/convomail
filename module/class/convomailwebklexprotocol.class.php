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
 * \file    class/convomailwebklexprotocol.class.php
 * \ingroup convomail
 * \brief   IMAP commands over the connection of core's bundled Webklex php-imap (includes/webklex)
 *
 * Webklex opens the socket (SSL, STARTTLS, certificate check, proxy, timeout). Commands are written and answers
 * read here, so that answers come back typed (NIL as null, literals read by byte count, not line by line) and
 * non-ASCII text (folder names, search words) goes as a literal: Webklex 2.7.2 sends it as a quoted string, which
 * RFC 3501 limits to 7-bit.
 */

/**
 * Class ConvomailWebklexProtocol
 */
class ConvomailWebklexProtocol extends \Webklex\PHPIMAP\Connection\Protocols\ImapProtocol
{
	/** @var string[] Server capabilities, upper case */
	public $capabilities = array();

	/** @var string Folder selected, '' when none */
	public $selected = '';

	/** @var array<string,mixed> Answer codes of the last SELECT: uidvalidity, uidnext, exists, permanentflags */
	public $selectinfo = array();

	/** @var int Tag counter */
	private $tagcount = 0;

	/** @var resource|null Trace file: commands and answers, credentials masked */
	public $trace = null;

	/**
	 * Run a command and read its whole answer
	 *
	 * @param  string                                    $command Command name, for example 'UID FETCH'
	 * @param  array<int,string|array{0:string,1:string}> $args   Arguments: a string goes as is (atom, set, list), array('q', $text) is
	 *                                                            quoted (or sent as a literal when not 7-bit), array('l', $data) is a literal
	 * @return array{status:string,text:string,code:string,untagged:array<int,array<int,mixed>>}
	 * @throws Exception                                           Connection lost or the server says BAD
	 */
	public function command($command, array $args = array())
	{
		$tag = 'C'.(++$this->tagcount);
		$plus = in_array('LITERAL+', $this->capabilities, true);
		$line = $tag.' '.$command;
		$shown = $line;
		foreach ($args as $arg) {
			if (!is_array($arg)) {
				$line .= ' '.$arg;
				$shown .= ' '.$arg;
				continue;
			}
			if ($arg[0] === 'q' && preg_match('/^[\x20-\x7e]*$/', $arg[1]) && strlen($arg[1]) < 1024) {
				$quoted = '"'.str_replace(array('\\', '"'), array('\\\\', '\\"'), $arg[1]).'"';
				$line .= ' '.$quoted;
				$shown .= ' '.$quoted;
				continue;
			}
			// Literal: what is written so far, the byte count, then the bytes; the line goes on after them
			$this->write($line.' {'.strlen($arg[1]).($plus ? '+' : '').'}'."\r\n", $shown.' {'.strlen($arg[1]).'}');
			if (!$plus) {
				$cont = $this->readRaw();
				if (strpos($cont, '+') !== 0) {
					throw new Exception('Server refused the literal: '.trim($cont));
				}
			}
			$this->write($arg[1], '');
			$line = '';
			$shown = '...';
		}
		$this->write($line."\r\n", $shown);
		return $this->readAnswer($tag);
	}

	/**
	 * AUTHENTICATE XOAUTH2 (RFC 7628 style, as Google and Microsoft use)
	 *
	 * @param  string $user  Login
	 * @param  string $token Access token
	 * @return array{status:string,text:string,code:string,untagged:array<int,array<int,mixed>>}
	 */
	public function xoauth2($user, $token)
	{
		$tag = 'C'.(++$this->tagcount);
		$sasl = base64_encode('user='.$user."\x01auth=Bearer ".$token."\x01\x01");
		if (in_array('SASL-IR', $this->capabilities, true)) {
			$this->write($tag.' AUTHENTICATE XOAUTH2 '.$sasl."\r\n", $tag.' AUTHENTICATE XOAUTH2 [TOKEN]');
		} else {
			$this->write($tag." AUTHENTICATE XOAUTH2\r\n", $tag.' AUTHENTICATE XOAUTH2');
			$line = $this->readRaw();
			if (strpos($line, '+') !== 0) {
				return array('status' => 'NO', 'text' => trim($line), 'code' => '', 'untagged' => array());
			}
			$this->write($sasl."\r\n", '[TOKEN]');
		}
		// An error comes as a continuation holding details (base64 JSON): answered with an empty line
		while (true) {
			$line = $this->readRaw();
			if (strpos($line, '+') === 0) {
				$this->write("\r\n", '');
				continue;
			}
			if (strpos($line, $tag.' ') === 0) {
				return $this->status(substr($line, strlen($tag) + 1));
			}
		}
	}

	/**
	 * Select a folder unless it is already selected; its codes go in $selectinfo
	 *
	 * @param  string               $folder Folder name (UTF-8)
	 * @return array<string,mixed>          Codes of the folder (as $selectinfo)
	 * @throws Exception                    Folder missing
	 */
	public function selectFolder($folder = 'INBOX')
	{
		if ($this->selected === $folder) {
			return $this->selectinfo;
		}
		$answer = $this->command('SELECT', array(array('q', self::encodeName($folder))));
		if ($answer['status'] !== 'OK') {
			$this->selected = '';
			throw new Exception('SELECT '.$folder.': '.$answer['text']);
		}
		$info = array('uidvalidity' => '', 'uidnext' => 0, 'exists' => 0, 'permanentflags' => array());
		foreach ($answer['untagged'] as $u) {
			if (isset($u[1]) && is_string($u[1]) && strtoupper($u[1]) === 'EXISTS') {
				$info['exists'] = (int) $u[0];
			} elseif (strtoupper((string) ($u[0] ?? '')) === 'OK' && isset($u['code'])) {
				if (preg_match('/^UIDVALIDITY (\d+)/i', $u['code'], $m)) {
					$info['uidvalidity'] = $m[1];
				} elseif (preg_match('/^UIDNEXT (\d+)/i', $u['code'], $m)) {
					$info['uidnext'] = (int) $m[1];
				} elseif (preg_match('/^PERMANENTFLAGS \((.*)\)/i', $u['code'], $m)) {
					$info['permanentflags'] = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
				}
			}
		}
		$this->selected = $folder;
		$this->selectinfo = $info;
		return $info;
	}

	/**
	 * Folder name as IMAP sends it: modified UTF-7 (RFC 3501 5.1.3)
	 *
	 * @param  string $name UTF-8
	 * @return string
	 */
	public static function encodeName($name)
	{
		return preg_match('/^[\x20-\x25\x27-\x7e]*$/', $name) ? $name : (string) mb_convert_encoding($name, 'UTF7-IMAP', 'UTF-8');
	}

	/**
	 * Folder name as given by the server, in UTF-8
	 *
	 * @param  string $name Modified UTF-7
	 * @return string
	 */
	public static function decodeName($name)
	{
		return strpos($name, '&') === false ? $name : (string) mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');
	}

	/**
	 * UID set from a list: 3,4,5,9 gives 3:5,9
	 *
	 * @param  int[]  $uids UIDs
	 * @return string
	 */
	public static function uidSet(array $uids)
	{
		$uids = array_values(array_unique(array_map('intval', $uids)));
		sort($uids);
		$out = array();
		$n = count($uids);
		for ($i = 0; $i < $n; $i++) {
			$start = $uids[$i];
			while ($i + 1 < $n && $uids[$i + 1] === $uids[$i] + 1) {
				$i++;
			}
			$out[] = $start === $uids[$i] ? (string) $start : $start.':'.$uids[$i];
		}
		return implode(',', $out);
	}

	/**
	 * Close the session
	 *
	 * @return void
	 */
	public function close()
	{
		if (is_resource($this->stream)) {
			try {
				$this->command('LOGOUT');
			} catch (Exception $e) {
				// Already gone
			}
			fclose($this->stream);
		}
		$this->stream = false;
		$this->selected = '';
	}

	/**
	 * Webklex's destructor logs out with its own reader; close() did it already
	 *
	 * @return void
	 */
	public function __destruct()
	{
		if (is_resource($this->stream)) {
			fclose($this->stream);
		}
	}

	/**
	 * The answer to a command: untagged lines parsed, then the tagged status
	 *
	 * @param  string $tag Tag
	 * @return array{status:string,text:string,code:string,untagged:array<int,array<int|string,mixed>>}
	 * @throws Exception   BAD, or connection lost
	 */
	private function readAnswer($tag)
	{
		$untagged = array();
		while (true) {
			$line = $this->readRaw();
			if (strpos($line, '* ') === 0) {
				$untagged[] = $this->untagged(substr($line, 2));
				continue;
			}
			if (strpos($line, '+') === 0) {
				continue;	// a continuation nobody waits for
			}
			if (strpos($line, $tag.' ') === 0) {
				$status = $this->status(substr($line, strlen($tag) + 1));
				if ($status['status'] === 'BAD') {
					throw new Exception('IMAP BAD: '.$status['text']);
				}
				$status['untagged'] = $untagged;
				return $status;
			}
		}
	}

	/**
	 * One untagged answer, its literals read in: parsed tokens; OK / NO / BAD / BYE / PREAUTH keep their text and code
	 *
	 * @param  string                  $line First line, without "* "
	 * @return array<int|string,mixed>
	 */
	private function untagged($line)
	{
		if (preg_match('/^(OK|NO|BAD|BYE|PREAUTH)\b ?(.*)$/is', rtrim($line, "\r\n"), $m)) {
			$out = array(strtoupper($m[1]), 'text' => $m[2]);
			if (preg_match('/^\[([^\]]*)\]/', $m[2], $c)) {
				$out['code'] = $c[1];
			}
			if ($out[0] === 'BYE') {
				$this->selected = '';
			}
			return $out;
		}
		if (preg_match('/^CAPABILITY (.*)$/i', rtrim($line, "\r\n"), $m)) {
			$this->capabilities = array_map('strtoupper', preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY));
			return array('CAPABILITY');
		}
		$segments = array();
		while (preg_match('/\{(\d+)\+?\}\r?\n$/', $line, $m)) {
			$segments[] = substr($line, 0, -strlen($m[0]));
			$segments[] = array($this->readBytes((int) $m[1]));
			$line = $this->readRaw();
		}
		$segments[] = rtrim($line, "\r\n");
		$pos = 0;
		$seg = 0;
		return $this->parseList($segments, $seg, $pos, false);
	}

	/**
	 * Tokens up to the closing parenthesis (or the end): atoms, "quoted", {literal}, NIL (null), (lists)
	 *
	 * @param  array<int,string|array{0:string}> $segments Line text and literals in order
	 * @param  int                               $seg      Current segment
	 * @param  int                               $pos      Position in it
	 * @param  bool                              $inlist   Inside parentheses
	 * @return array<int,mixed>
	 */
	private function parseList(array $segments, &$seg, &$pos, $inlist)
	{
		$out = array();
		$count = count($segments);
		while ($seg < $count) {
			$text = $segments[$seg];
			if (is_array($text)) {
				$out[] = $text[0];
				$seg++;
				$pos = 0;
				continue;
			}
			$len = strlen($text);
			while ($pos < $len && $text[$pos] === ' ') {
				$pos++;
			}
			if ($pos >= $len) {
				$seg++;
				$pos = 0;
				continue;
			}
			$c = $text[$pos];
			if ($c === '(') {
				$pos++;
				$out[] = $this->parseList($segments, $seg, $pos, true);
				continue;
			}
			if ($c === ')') {
				$pos++;
				if ($inlist) {
					return $out;
				}
				continue;
			}
			if ($c === '"') {
				$value = '';
				$pos++;
				while ($pos < $len && $text[$pos] !== '"') {
					if ($text[$pos] === '\\' && $pos + 1 < $len) {
						$pos++;
					}
					$value .= $text[$pos];
					$pos++;
				}
				$pos++;
				$out[] = $value;
				continue;
			}
			if ($c === '{' && preg_match('/\G\{\d+\+?\}$/', $text, $m, 0, $pos)) {
				$pos = $len;	// the literal itself is the next segment
				continue;
			}
			// Atom: up to a space or parenthesis; brackets may hold spaces (BODY[HEADER.FIELDS (A B)], [code ...])
			$start = $pos;
			$depth = 0;
			while ($pos < $len) {
				$ch = $text[$pos];
				if ($ch === '[') {
					$depth++;
				} elseif ($ch === ']') {
					$depth--;
				} elseif ($depth <= 0 && ($ch === ' ' || $ch === ')' || $ch === '(')) {
					break;
				}
				$pos++;
			}
			$atom = substr($text, $start, $pos - $start);
			$out[] = (strtoupper($atom) === 'NIL') ? null : $atom;
		}
		return $out;
	}

	/**
	 * Tagged or untagged status line: status, text and [code]
	 *
	 * @param  string                                                               $rest Text after the tag
	 * @return array{status:string,text:string,code:string,untagged:array<int,mixed>}
	 */
	private function status($rest)
	{
		$rest = rtrim($rest, "\r\n");
		$parts = explode(' ', $rest, 2);
		$text = $parts[1] ?? '';
		$code = preg_match('/^\[([^\]]*)\]/', $text, $m) ? $m[1] : '';
		if (preg_match('/^CAPABILITY (.*)$/i', $code, $c)) {
			$this->capabilities = array_map('strtoupper', preg_split('/\s+/', trim($c[1]), -1, PREG_SPLIT_NO_EMPTY));
		}
		return array('status' => strtoupper($parts[0]), 'text' => $text, 'code' => $code, 'untagged' => array());
	}

	/**
	 * One line from the server, CRLF kept
	 *
	 * @return string
	 * @throws Exception Connection lost or timed out
	 */
	private function readRaw()
	{
		$line = is_resource($this->stream) ? fgets($this->stream) : false;
		if ($line === false) {
			$meta = is_resource($this->stream) ? stream_get_meta_data($this->stream) : array('timed_out' => false);
			$this->selected = '';
			throw new Exception(!empty($meta['timed_out']) ? 'IMAP server did not answer in time' : 'IMAP connection lost');
		}
		if ($this->trace) {
			fwrite($this->trace, 'S: '.(strlen($line) > 2000 ? substr($line, 0, 2000)."...\n" : $line));
		}
		return $line;
	}

	/**
	 * Exactly $n bytes of a literal
	 *
	 * @param  int    $n Byte count
	 * @return string
	 * @throws Exception
	 */
	private function readBytes($n)
	{
		$data = '';
		while (strlen($data) < $n) {
			$chunk = fread($this->stream, min(65536, $n - strlen($data)));
			if ($chunk === false || ($chunk === '' && feof($this->stream))) {
				$this->selected = '';
				throw new Exception('IMAP connection lost');
			}
			if ($chunk === '') {
				$meta = stream_get_meta_data($this->stream);
				if (!empty($meta['timed_out'])) {
					throw new Exception('IMAP server did not answer in time');
				}
			}
			$data .= $chunk;
		}
		if ($this->trace) {
			fwrite($this->trace, 'S: [literal '.$n." bytes]\n");
		}
		return $data;
	}

	/**
	 * Write to the server
	 *
	 * @param  string $data  Bytes
	 * @param  string $shown What the trace shows (credentials masked)
	 * @return void
	 * @throws Exception
	 */
	private function write($data, $shown)
	{
		if (!is_resource($this->stream) || fwrite($this->stream, $data) === false) {
			$this->selected = '';
			throw new Exception('IMAP connection lost');
		}
		if ($this->trace && $shown !== '') {
			$shown = preg_replace('/^(\S+ LOGIN) .*/s', '$1 [credentials]', $shown);
			fwrite($this->trace, 'C: '.rtrim((string) $shown, "\r\n")."\n");
		}
	}
}
