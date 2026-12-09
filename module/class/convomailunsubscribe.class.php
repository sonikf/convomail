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
 * \file    class/convomailunsubscribe.class.php
 * \ingroup convomail
 * \brief   Unsubscribe from a mailing list: List-Unsubscribe (RFC 2369) and its one-click POST (RFC 8058)
 *
 * One-click: Dolibarr's server posts "List-Unsubscribe=One-Click" to the list's https address, through core's
 * getURLContent() (external addresses only, no cookies or credentials). Otherwise the list's mailto address is
 * offered in compose, or its web page opened in the browser.
 */

/**
 * Class ConvomailUnsubscribe
 */
class ConvomailUnsubscribe
{
	/** @var string Error of the last request */
	public $error = '';

	/**
	 * Ways to unsubscribe a message offers
	 *
	 * @param  array<string,mixed> $message fetchMessage() result (list_unsubscribe, list_unsubscribe_post)
	 * @return array{https:string,mailto:string,oneclick:bool}
	 */
	public static function parse(array $message)
	{
		$ways = array('https' => '', 'mailto' => '', 'oneclick' => false);
		$header = is_string($message['list_unsubscribe'] ?? null) ? $message['list_unsubscribe'] : '';
		if (preg_match_all('/<\s*([^<>\s]+)\s*>/', $header, $m)) {
			foreach ($m[1] as $uri) {
				if ($ways['https'] === '' && preg_match('#^https://[^\s"\'<>]+$#i', $uri) && filter_var($uri, FILTER_VALIDATE_URL)) {
					$ways['https'] = $uri;
				} elseif ($ways['mailto'] === '' && preg_match('/^mailto:/i', $uri)) {
					$ways['mailto'] = $uri;
				}
			}
		}
		$post = is_string($message['list_unsubscribe_post'] ?? null) ? trim($message['list_unsubscribe_post']) : '';
		$ways['oneclick'] = ($ways['https'] !== '' && strcasecmp($post, 'List-Unsubscribe=One-Click') === 0);
		return $ways;
	}

	/**
	 * Address and subject of a mailto URI, null if it has no valid address
	 *
	 * @param  string $uri mailto:list@example.com?subject=unsubscribe
	 * @return array{to:string,subject:string}|null
	 */
	public static function mailto($uri)
	{
		if (!preg_match('/^mailto:([^?]+)(?:\?(.*))?$/i', (string) $uri, $m)) {
			return null;
		}
		$to = trim(rawurldecode($m[1]));
		if (!isValidEmail($to)) {
			return null;
		}
		$query = array();
		parse_str($m[2] ?? '', $query);
		$subject = '';
		foreach ($query as $k => $v) {
			if (strtolower((string) $k) === 'subject' && is_string($v)) {
				$subject = dol_trunc(trim(str_replace(array("\r", "\n"), ' ', $v)), 200, 'right', 'UTF-8', 1);
			}
		}
		return array('to' => $to, 'subject' => $subject);
	}

	/**
	 * Host of an address, to say where a request goes
	 *
	 * @param  string $url Address
	 * @return string
	 */
	public static function host($url)
	{
		return (string) parse_url((string) $url, PHP_URL_HOST);
	}

	/**
	 * One-click unsubscribe (RFC 8058)
	 *
	 * @param  string $url https address of List-Unsubscribe
	 * @return int         1 if the list accepted it, -1 if not ($this->error)
	 */
	public function oneClick($url)
	{
		$this->error = '';
		if (!preg_match('#^https://#i', (string) $url)) {
			$this->error = 'Not an https address';
			return -1;
		}
		$res = $this->post($url);
		$code = (int) $res['http_code'];
		// 2xx only: redirections are not followed, so a 3xx may lead to a login or error page
		if (empty($res['curl_error_no']) && $code >= 200 && $code < 300) {
			dol_syslog(__METHOD__.' '.self::host($url).' http '.$code, LOG_INFO);
			return 1;
		}
		$this->error = $res['curl_error_msg'] !== '' ? $res['curl_error_msg'] : 'HTTP '.$code;
		dol_syslog(__METHOD__.' '.self::host($url).' '.$this->error, LOG_WARNING);
		return -1;
	}

	/**
	 * The POST itself: external addresses only, redirections not followed.
	 * The 5 s / 15 s timeouts apply from Dolibarr 25; before, core's defaults (MAIN_USE_CONNECT_TIMEOUT, MAIN_USE_RESPONSE_TIMEOUT)
	 *
	 * @param  string $url Address
	 * @return array{http_code:int,content:string,curl_error_no:int,curl_error_msg:string}
	 */
	protected function post($url)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		return getURLContent($url, 'POST', 'List-Unsubscribe=One-Click', 0, array('Content-Type: application/x-www-form-urlencoded'), array('https'), 0, -1, 5, 15);
	}
}
