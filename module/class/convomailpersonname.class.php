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
 * \file    class/convomailpersonname.class.php
 * \ingroup convomail
 * \brief   The real name of the person an email is with, for a new contact or third party
 *
 * Mail apps often send a Latin name ("Nikos Papadopoulos") for someone whose name is written in another script.
 * In order: a vCard attached to the email (its EMAIL must be the person's, or it has none), a line of the
 * signature written in another script that reads as the same name, the From header. With CONVOMAIL_GREEK_NAMES,
 * a name still in Latin letters becomes Greek capitals (no accents, as on official records).
 */

/**
 * Class ConvomailPersonName
 */
class ConvomailPersonName
{
	/** A vCard larger than this is not read (a business card is a few kB; a photo inside makes it larger) */
	const VCARD_MAX_BYTES = 262144;

	/** Signature lines looked at, from the end of the email's own text */
	const SIGNATURE_LINES = 30;

	/**
	 * Name of the person, best source first
	 *
	 * @param  ConvomailMailboxClient          $client  Connected client
	 * @param  string                          $folder  Folder
	 * @param  int                             $uid     UID
	 * @param  array<string,mixed>             $message fetchMessage() result
	 * @param  array{name:string,email:string} $person  The person (ConvomailView::correspondent())
	 * @param  string                          $text    The email's own text, without quotes (ConvomailRenderer::ownText())
	 * @return array{firstname:string,lastname:string,company:string,source:string} source: vcard, signature, header or transliterated
	 */
	public static function find($client, $folder, $uid, array $message, array $person, $text)
	{
		$found = null;
		foreach ($message['parts'] ?? array() as $part) {
			$name = strtolower((string) $part['name']);
			if (($part['type'] === 'text/vcard' || $part['type'] === 'text/x-vcard' || substr($name, -4) === '.vcf')
				&& (int) $part['size'] > 0 && (int) $part['size'] <= self::VCARD_MAX_BYTES) {
				$content = $client->fetchPart($folder, $uid, (string) $part['id']);
				if (is_array($content)) {
					$found = self::fromVcard((string) $content['data'], (string) $content['charset'], $person['email']);
					if ($found) {
						$found['source'] = 'vcard';
						break;
					}
				}
			}
		}
		if (!$found) {
			$found = self::fromSignature($text, $person['name'], $person['email']);
			if ($found) {
				$found['company'] = '';
				$found['source'] = 'signature';
			}
		}
		if (!$found) {
			$split = ConvomailMatcher::splitName($person['name'], $person['email']);
			$found = array('firstname' => $split['firstname'], 'lastname' => $split['lastname'], 'company' => '', 'source' => 'header');
		}
		if (getDolGlobalInt('CONVOMAIL_GREEK_NAMES') && self::isLatin($found['firstname'].' '.$found['lastname'])) {
			$found['firstname'] = self::toGreekCapitals($found['firstname']);
			$found['lastname'] = self::toGreekCapitals($found['lastname']);
			$found['source'] = $found['source'] === 'header' ? 'transliterated' : $found['source'];
		}
		return $found;
	}

	/**
	 * Name and organisation from a vCard (2.1, 3.0 or 4.0), for the card of this address
	 *
	 * @param  string $data    vCard file
	 * @param  string $charset Charset of the MIME part
	 * @param  string $email   The person's address: a card with other addresses only is someone else's
	 * @return array{firstname:string,lastname:string,company:string}|null
	 */
	public static function fromVcard($data, $charset, $email)
	{
		$data = ConvomailCharset::toUtf8((string) $data, $charset !== '' ? $charset : 'UTF-8');
		// Quoted-printable soft breaks (2.1), then folded lines
		$data = preg_replace('/=\r?\n/', '', $data);
		$data = preg_replace('/\r?\n[ \t]/', '', $data);
		if (!preg_match_all('/BEGIN:VCARD(.*?)END:VCARD/is', $data, $cards)) {
			return null;
		}
		$email = strtolower(trim((string) $email));
		$candidates = array();
		foreach ($cards[1] as $card) {
			$props = array();
			foreach (preg_split('/\r?\n/', $card) as $line) {
				if (!preg_match('/^(?:[A-Za-z0-9\-]+\.)?([A-Za-z\-]+)((?:;[^:]*)?):(.*)$/', trim($line), $m)) {
					continue;
				}
				$prop = strtoupper($m[1]);
				$value = self::vcardValue($m[2], $m[3]);
				if (!isset($props[$prop])) {
					$props[$prop] = array();
				}
				$props[$prop][] = $value;
			}
			$emails = array_map(function ($e) {
				return strtolower(trim($e));
			}, $props['EMAIL'] ?? array());
			if (!empty($emails) && !in_array($email, $emails, true)) {
				continue;	// someone else's card (a contact forwarded on)
			}
			$first = '';
			$last = '';
			if (!empty($props['N'][0])) {
				$n = self::vcardList($props['N'][0]);
				$last = trim($n[0] ?? '');
				$first = trim(trim($n[1] ?? '').' '.trim($n[2] ?? ''));
			}
			if ($first === '' && $last === '' && !empty($props['FN'][0])) {
				$split = ConvomailMatcher::splitName(self::vcardText($props['FN'][0]), $email);
				$first = $split['firstname'];
				$last = $split['lastname'];
			}
			if ($first === '' && $last === '') {
				continue;
			}
			$company = !empty($props['ORG'][0]) ? trim(self::vcardList($props['ORG'][0])[0] ?? '') : '';
			$candidates[] = array('firstname' => $first, 'lastname' => $last, 'company' => $company, 'mine' => !empty($emails));
		}
		// A card naming the address wins; a card without any address counts only when it is the only one
		foreach ($candidates as $c) {
			if ($c['mine']) {
				unset($c['mine']);
				return $c;
			}
		}
		if (count($candidates) === 1) {
			unset($candidates[0]['mine']);
			return $candidates[0];
		}
		return null;
	}

	/**
	 * Decoded value of a vCard property (ENCODING and CHARSET parameters of vCard 2.1)
	 *
	 * @param  string $params ";TYPE=…;ENCODING=…" part
	 * @param  string $value  Raw value
	 * @return string         UTF-8, still with its escapes and ";" separators
	 */
	private static function vcardValue($params, $value)
	{
		$params = strtoupper($params);
		if (strpos($params, 'QUOTED-PRINTABLE') !== false) {
			$value = quoted_printable_decode($value);
		} elseif (preg_match('/ENCODING=(B|BASE64)\b/', $params)) {
			$value = (string) base64_decode($value, true);
		}
		if (preg_match('/CHARSET=([A-Z0-9_\-]+)/', $params, $m)) {
			$value = ConvomailCharset::toUtf8($value, $m[1]);
		}
		return $value;
	}

	/**
	 * Components of a structured value (N, ORG), unescaped
	 *
	 * @param  string $value Value
	 * @return string[]
	 */
	private static function vcardList($value)
	{
		$parts = preg_split('/(?<!\\\\);/', (string) $value);
		return array_map(array('ConvomailPersonName', 'vcardText'), $parts ?: array());
	}

	/**
	 * Text value, unescaped
	 *
	 * @param  string $value Value
	 * @return string
	 */
	private static function vcardText($value)
	{
		return trim(str_replace(array('\\n', '\\N', '\\,', '\\;', '\\\\'), array(' ', ' ', ',', ';', '\\'), (string) $value));
	}

	/**
	 * A line near the end of the email's text, written in another script, that reads as the sender's name
	 * ("Νίκος Παπαδόπουλος" for "Nikos Papadopoulos" or npapadopoulos@…). Only a line matching the name or the
	 * address is taken, so a company name or a greeting in the signature is not.
	 *
	 * @param  string $text    The email's own text
	 * @param  string $display Display name of the From header
	 * @param  string $email   Address
	 * @return array{firstname:string,lastname:string}|null
	 */
	public static function fromSignature($text, $display, $email)
	{
		$display = trim(str_replace('"', '', (string) $display));
		$refs = array();
		foreach (preg_split('/[\s,]+/u', strpos($display, '@') === false ? $display : '') as $w) {
			$k = self::key($w);
			if (strlen($k) >= 2) {
				$refs[] = $k;
			}
		}
		$nref = count($refs);
		$local = strtolower((string) preg_replace('/[+].*$/', '', (string) strstr((string) $email, '@', true)));
		foreach (preg_split('/[._\-0-9]+/', $local) as $w) {
			$k = self::key($w);
			if (strlen($k) >= 3) {
				$refs[] = $k;
			}
		}
		$localkey = self::key($local);
		if (empty($refs) && $localkey === '') {
			return null;
		}

		$lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $text)), 'strlen'));
		$lines = array_reverse(array_slice($lines, -self::SIGNATURE_LINES));
		foreach ($lines as $line) {
			// "Νίκος Παπαδόπουλος | Πωλήσεις", "Νίκος Παπαδόπουλος - Λογιστήριο": the name is the first part
			$line = trim((string) preg_split('/\s+[|\-–—•·,\/]\s+|\t/u', $line)[0]);
			if (!preg_match('/^\p{L}[\p{L}\p{M}\'’.\- ]{2,58}$/u', $line) || !preg_match('/[^\P{L}\p{Latin}]/u', $line)) {
				continue;
			}
			$words = preg_split('/\s+/u', $line);
			if (count($words) < 2 || count($words) > 4) {
				continue;
			}
			$keys = array_map(array('ConvomailPersonName', 'key'), $words);
			if (self::sameName($keys, $refs, $localkey)) {
				return self::splitWords($words, $keys, $local, $refs, $nref);
			}
		}
		return null;
	}

	/**
	 * Whether the words of a line are the name of the From header or of the address
	 *
	 * @param  string[] $keys     Keys of the line's words
	 * @param  string[] $refs     Keys of the From name and of the address's words
	 * @param  string   $localkey Key of the whole local part
	 * @return bool
	 */
	private static function sameName(array $keys, array $refs, $localkey)
	{
		$matched = 0;
		foreach ($keys as $k) {
			foreach ($refs as $r) {
				if (self::similar($k, $r)) {
					$matched++;
					break;
				}
			}
		}
		if ($matched >= 2 || ($matched >= 1 && count($keys) === 2 && count($refs) <= 1)) {
			return true;
		}
		// npapadopoulos@, nikos.papadopoulos@ (one word), papadopoulosn@
		if (strlen($localkey) >= 5 && count($keys) >= 2) {
			$first = $keys[0];
			$last = $keys[count($keys) - 1];
			foreach (array($first.$last, $last.$first, substr($first, 0, 1).$last, $last.substr($first, 0, 1), substr($last, 0, 1).$first, $first.substr($last, 0, 1)) as $v) {
				if (self::similar($v, $localkey)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * First and last name from the line's words. The address says which word is the surname when it holds both
	 * (npapadopoulos@, papadopoulosn@, nikos.papadopoulos@); else the From header's order, as for a Latin name
	 * (ConvomailMatcher::splitName()); else the line's order.
	 *
	 * @param  string[] $words Words of the line
	 * @param  string[] $keys  Their keys
	 * @param  string   $local Local part of the address
	 * @param  string[] $refs  Keys of the From name's words first
	 * @param  int      $nref  How many of $refs come from the From name
	 * @return array{firstname:string,lastname:string}
	 */
	private static function splitWords(array $words, array $keys, $local, array $refs, $nref)
	{
		if (count($words) === 2) {
			$parts = array_values(array_filter(array_map(array('ConvomailPersonName', 'key'), preg_split('/[._\-0-9]+/', (string) $local)), 'strlen'));
			$whole = self::key($local);
			list($a, $b) = $keys;
			$swap = null;
			if (count($parts) >= 2) {
				// nikos.papadopoulos@: the first part is the first name
				$swap = self::similar($parts[0], $b) && self::similar($parts[count($parts) - 1], $a);
			} elseif (strlen($whole) >= 5) {
				// npapadopoulos@ or papadopoulosn@: the long part is the surname. Exact, or nikos@ would read as p+nikos
				$aslast = in_array($whole, array(substr($b, 0, 1).$a, $a.substr($b, 0, 1)), true);
				$bslast = in_array($whole, array(substr($a, 0, 1).$b, $b.substr($a, 0, 1)), true);
				$swap = ($aslast xor $bslast) ? $aslast : null;
			}
			if ($swap === null && $nref >= 2) {
				// From "Nikos Papadopoulos": its first word is the first name
				$swap = self::similar($refs[0], $b) && !self::similar($refs[0], $a);
			}
			if ($swap) {
				$words = array_reverse($words);
			}
		}
		$first = array_shift($words);
		return array('firstname' => $first, 'lastname' => implode(' ', $words));
	}

	/**
	 * Comparable form of a word in any script: Latin letters, lowercase, with the spellings Greek names get in
	 * Latin letters (Christos / Xristos / Hristos, Giorgos / Yiorgos, Babis / Mpampis) brought together
	 *
	 * @param  string $word Word
	 * @return string
	 */
	public static function key($word)
	{
		$s = self::toLatin(dol_strtolower((string) $word));
		$s = (string) preg_replace('/[^a-z]/', '', $s);
		$s = strtr($s, array('mp' => 'b', 'mb' => 'b', 'nt' => 'd', 'gk' => 'g', 'gg' => 'g', 'ph' => 'f', 'th' => 't', 'ch' => 'h', 'kh' => 'h',
			'ks' => 'h', 'x' => 'h', 'ou' => 'u', 'ei' => 'i', 'oi' => 'i', 'ai' => 'e', 'y' => 'i', 'w' => 'o', 'j' => 'g', 'c' => 'k', 'q' => 'k'));
		return (string) preg_replace('/(.)\1+/', '$1', $s);
	}

	/**
	 * Close enough to be the same name written differently
	 *
	 * @param  string $a Key
	 * @param  string $b Key
	 * @return bool
	 */
	private static function similar($a, $b)
	{
		if ($a === '' || $b === '') {
			return false;
		}
		if ($a === $b) {
			return true;
		}
		$len = max(strlen($a), strlen($b));
		return $len >= 4 && levenshtein($a, $b) <= ($len >= 8 ? 2 : 1);
	}

	/**
	 * Latin letters for a word of another script: Greek by its own table (always there), others through PHP's intl
	 * extension when it is installed
	 *
	 * @param  string $s Lowercase text
	 * @return string
	 */
	public static function toLatin($s)
	{
		$greek = array(
			'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ώ' => 'ω',
		);
		$s = strtr((string) $s, $greek);
		$s = strtr($s, array(
			'ου' => 'ou', 'μπ' => 'mp', 'ντ' => 'nt', 'γκ' => 'gk', 'γγ' => 'ng', 'αυ' => 'av', 'ευ' => 'ev', 'θ' => 'th', 'χ' => 'ch', 'ψ' => 'ps', 'ξ' => 'ks',
			'α' => 'a', 'β' => 'v', 'γ' => 'g', 'δ' => 'd', 'ε' => 'e', 'ζ' => 'z', 'η' => 'i', 'ι' => 'i', 'κ' => 'k', 'λ' => 'l', 'μ' => 'm',
			'ν' => 'n', 'ο' => 'o', 'π' => 'p', 'ρ' => 'r', 'σ' => 's', 'ς' => 's', 'τ' => 't', 'υ' => 'y', 'φ' => 'f', 'ω' => 'o',
		));
		if (preg_match('/[^\x00-\x7F]/', $s) && class_exists('Transliterator')) {
			$tr = Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
			if ($tr) {
				$s = (string) $tr->transliterate($s);
			}
		}
		return $s;
	}

	/**
	 * Only Latin letters (and spaces, hyphens, apostrophes): a name a Greek one can be made from
	 *
	 * @param  string $s Name
	 * @return bool
	 */
	public static function isLatin($s)
	{
		$s = trim((string) $s);
		return $s !== '' && (bool) preg_match('/^[A-Za-z][A-Za-z\'’ \-]*$/', $s);
	}

	/**
	 * A Latin name in Greek capitals: NIKOS PAPADOPOULOS → ΝΙΚΟΣ ΠΑΠΑΔΟΠΟΥΛΟΣ. Capitals carry no accents, so
	 * none has to be guessed; a vowel can still be the wrong one (i for η, ι or υ), so the form shows it for checking.
	 *
	 * @param  string $s Name in Latin letters
	 * @return string
	 */
	public static function toGreekCapitals($s)
	{
		if (!self::isLatin($s)) {
			return (string) $s;
		}
		$s = strtolower(str_replace(array('\'', '’'), '', trim((string) $s)));
		$pairs = array(
			'th' => 'Θ', 'ch' => 'Χ', 'kh' => 'Χ', 'ph' => 'Φ', 'ps' => 'Ψ', 'ks' => 'Ξ', 'ou' => 'ΟΥ', 'mp' => 'ΜΠ', 'mb' => 'ΜΠ', 'nt' => 'ΝΤ',
			'gk' => 'ΓΚ', 'gg' => 'ΓΓ', 'ts' => 'ΤΣ', 'tz' => 'ΤΖ', 'au' => 'ΑΥ', 'eu' => 'ΕΥ',
		);
		$single = array(
			'a' => 'Α', 'b' => 'ΜΠ', 'c' => 'Κ', 'd' => 'Δ', 'e' => 'Ε', 'f' => 'Φ', 'g' => 'Γ', 'h' => 'Χ', 'i' => 'Ι', 'j' => 'ΤΖ', 'k' => 'Κ',
			'l' => 'Λ', 'm' => 'Μ', 'n' => 'Ν', 'o' => 'Ο', 'p' => 'Π', 'q' => 'Κ', 'r' => 'Ρ', 's' => 'Σ', 't' => 'Τ', 'u' => 'ΟΥ', 'v' => 'Β',
			'w' => 'Ω', 'x' => 'Ξ', 'y' => 'Υ', 'z' => 'Ζ',
		);
		$out = '';
		$len = strlen($s);
		for ($i = 0; $i < $len; $i++) {
			$two = substr($s, $i, 2);
			if (isset($pairs[$two])) {
				$out .= $pairs[$two];
				$i++;
			} elseif (isset($single[$s[$i]])) {
				$out .= $single[$s[$i]];
			} else {
				$out .= $s[$i];
			}
		}
		return $out;
	}
}
