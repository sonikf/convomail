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
 * \file    class/actions_convomail.class.php
 * \ingroup convomail
 * \brief   Hooks: element properties, "Send email" on third party / contact / project cards, "Reply" on email events,
 *          MCP tools for the AI module's MCP server
 */

/**
 * Class ActionsConvomail
 */
class ActionsConvomail
{
	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/** @var array<int|string,mixed> Hook results: an assoc array (element properties) or a list of tool lists (addMcpTools) */
	public $results = array();

	/** @var string */
	public $resprints = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Top bar, next to the bookmarks: an envelope with the number of unread emails (ConvomailUnread), filled in by
	 * js/convomail-topbar.js after the page has loaded, and the shortlist under it when the user wants one.
	 * Also, when CONVOMAIL_MAILTO_LINKS is on, js/convomail-mailto.js, which opens the page's email links in compose.
	 *
	 * @param  array<string,mixed> $parameters  Hook parameters
	 * @param  CommonObject|null   $object      Object
	 * @param  string              $action      Action
	 * @param  HookManager         $hookmanager Hook manager
	 * @return int                              0
	 */
	public function printTopRightMenu($parameters, &$object, &$action, $hookmanager)
	{
		global $user, $langs;

		if (!isModEnabled('convomail') || empty($user->id) || !empty($user->socid)) {
			return 0;
		}
		dol_include_once('/convomail/lib/convomail.lib.php');
		// Email links of Dolibarr's pages open Convomail's compose page (setup switch); with a modifier key, the computer's mail app
		$mailto = '';
		if (getDolGlobalInt('CONVOMAIL_MAILTO_LINKS') && $user->hasRight('convomail', 'message', 'send')) {
			$mailto = '<span id="cm-mailto-links" hidden data-compose="'.dol_escape_htmltag(dol_buildpath('/convomail/compose.php', 1)).'"></span>';
			$mailto .= convomail_assets(array(), array('/convomail/js/convomail-mailto.js'));
		}
		dol_include_once('/convomail/class/convomailunread.class.php');
		if (!$user->hasRight('convomail', 'account', 'read') || !ConvomailUnread::enabled() || ConvomailUnread::mode($user) === 'off') {
			$this->resprints = $mailto;
			return 0;
		}
		$langs->load('convomail@convomail');
		$contacts = (ConvomailUnread::mode($user) === 'contacts');
		$texts = array(
			'title'    => $langs->transnoentitiesnoconv($contacts ? 'ConvomailUnreadTitleContacts' : 'ConvomailUnreadTitleAll'),
			'none'     => $langs->transnoentitiesnoconv($contacts ? 'ConvomailUnreadNoneContacts' : 'ConvomailUnreadNoneAll'),
			'count'    => $langs->transnoentitiesnoconv($contacts ? 'ConvomailUnreadCountContacts' : 'ConvomailUnreadCountAll', '%s'),
			'error'    => $langs->transnoentitiesnoconv('ConvomailUnreadError'),
			'inbox'    => $langs->transnoentitiesnoconv('ConvomailUnreadOpenInbox'),
			'settings' => $langs->transnoentitiesnoconv('ConvomailUnreadSettings'),
			'more'     => $langs->transnoentitiesnoconv('ConvomailUnreadMore', '%s'),
			'markall'  => $langs->transnoentitiesnoconv('ConvomailUnreadMarkAll'),
			'marking'  => $langs->transnoentitiesnoconv('ConvomailUnreadMarking'),
			'markconfirm' => $langs->transnoentitiesnoconv($contacts ? 'ConvomailUnreadMarkConfirmContacts' : 'ConvomailUnreadMarkConfirmAll', '%s'),
		);
		// The link sits in core's login_block_elem box, as core's own top bar icons do, so it lines up with them.
		$h = '<div class="inline-block cm-topunread-wrap">';
		$h .= '<div class="inline-block login_block_elem" style="padding: 0px; padding-right: 2px;">';
		$h .= '<a class="cm-topunread login-dropdown-a nofocusvisible" href="'.dol_escape_htmltag(dol_buildpath('/convomail/mailbox.php', 1).'?role=inbox').'"';
		$h .= ' data-url="'.dol_escape_htmltag(dol_buildpath('/convomail/ajax/unread.php', 1)).'" data-token="'.newToken().'"';
		// 0 (checks off in setup) stays 0: the script then counts once per page load and starts no timer
		$h .= ' data-preview="'.(ConvomailUnread::preview($user) ? 1 : 0).'" data-interval="'.(convomail_poll_interval() > 0 ? max(60, convomail_poll_interval()) : 0).'"';
		$h .= ' data-settings="'.dol_escape_htmltag(dol_buildpath('/convomail/user_accounts.php', 1).'?id='.((int) $user->id).'#cm-unread-settings').'"';
		$h .= ' data-texts="'.dol_escape_htmltag(json_encode($texts)).'" title="'.dol_escape_htmltag($texts['title']).'" aria-haspopup="true" aria-expanded="false">';
		$h .= '<span class="fa fa-envelope atoplogin valignmiddle"></span><span class="cm-topunread-count" hidden></span></a>';
		$h .= '</div>';
		$h .= '<div class="cm-topunread-menu" hidden></div>';
		$h .= '</div>';
		$h .= convomail_assets(array('/convomail/css/convomail-topbar.css'), array('/convomail/js/convomail-topbar.js'));
		$this->resprints = $h.$mailto;
		return 0;
	}

	/**
	 * Register the module's objects so getElementProperties() can resolve them
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject|null   $object     Object
	 * @param  string              $action     Action
	 * @param  HookManager         $hookmanager Hook manager
	 * @return int                              0
	 */
	public function getElementProperties($parameters, &$object, &$action, $hookmanager)
	{
		$elementType = isset($parameters['elementType']) ? $parameters['elementType'] : '';

		if ($elementType === 'convomailaccount' || $elementType === 'convomail_convomailaccount') {
			$this->results = array(
				'module'        => 'convomail',
				'element'       => 'convomailaccount',
				'table_element' => 'convomail_account',
				'subelement'    => 'convomailaccount',
				'classpath'     => 'convomail/class',
				'classfile'     => 'convomailaccount',
				'classname'     => 'ConvomailAccount',
			);
		} elseif ($elementType === 'convomailmessage' || $elementType === 'convomail_convomailmessage') {
			$this->results = array(
				'module'        => 'convomail',
				'element'       => 'convomailmessage',
				'table_element' => 'convomail_message',
				'subelement'    => 'convomailmessage',
				'classpath'     => 'convomail/class',
				'classfile'     => 'convomailmessage',
				'classname'     => 'ConvomailMessage',
			);
		}

		return 0;
	}

	/**
	 * On the card of an email sent with convomail, show the receipt status (rows of the card's field table)
	 *
	 * @param  array<string,mixed> $parameters  Hook parameters
	 * @param  CommonObject        $object      Object of the card
	 * @param  string              $action      Action
	 * @param  HookManager         $hookmanager Hook manager
	 * @return int                              0
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$contexts = explode(':', isset($parameters['context']) ? $parameters['context'] : '');
		if (!isModEnabled('convomail') || !in_array('actioncard', $contexts) || !is_object($object) || $object->element !== 'action' || empty($object->id)) {
			return 0;
		}
		if (!empty($action) && $action !== 'view') {
			return 0;
		}

		dol_include_once('/convomail/class/convomailmessage.class.php');
		$message = new ConvomailMessage($this->db);
		if ($message->fetchByActioncomm($object->id) <= 0) {
			return 0;
		}

		$langs->load('convomail@convomail');

		$out = '<tr><td>'.$langs->trans('ConvomailReadReceiptRequested').'</td><td>'.yn($message->read_receipt).'</td></tr>';
		$out .= '<tr><td>'.$langs->trans('ConvomailNbOpen').'</td><td>';
		if (empty($message->track_key)) {
			$out .= '<span class="opacitymedium">'.$langs->trans('ConvomailOpenTrackingNotUsed').'</span>';
		} else {
			dol_include_once('/convomail/class/convomailtracker.class.php');
			$open = ConvomailTracker::openOf($this->db, $message);
			$recent = ConvomailTracker::recentText($open);
			$out .= '<span'.($open['count'] > 0 ? '' : ' class="opacitymedium"').($recent !== '' ? ' title="'.dol_escape_htmltag($recent, 0, 1).'"' : '').'>'.dol_escape_htmltag(ConvomailTracker::openText($open)).'</span>';
		}
		$out .= '</td></tr>';

		$this->resprints = $out;
		return 0;
	}

	/**
	 * Add buttons in the action bar of cards.
	 * Note: core prints nothing from ->resprints for this hook, so buttons are printed directly
	 * inside the page's tabsAction div, as core-compatible modules do.
	 *
	 * @param  array<string,mixed> $parameters  Hook parameters
	 * @param  CommonObject        $object      Object of the card
	 * @param  string              $action      Action
	 * @param  HookManager         $hookmanager Hook manager
	 * @return int                              0
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		/** @var Translate $langs */
		/** @var User $user */
		global $langs, $user;

		if (!isModEnabled('convomail') || !is_object($object) || empty($object->id) || (!empty($action) && $action !== 'view')) {
			return 0;
		}
		$contexts = explode(':', isset($parameters['context']) ? $parameters['context'] : '');
		$langs->load('convomail@convomail');

		if (!$user->hasRight('convomail', 'message', 'send')) {
			return 0;
		}
		$compose = dol_buildpath('/convomail/compose.php', 1);

		// Third party, contact and project cards already have core's "Send email" button: no second one here.
		// Sending that form through the user's mailbox is planned (docs/ROADMAP.md, "Core's Send email through the user's mailbox").
		if (in_array('actioncard', $contexts) && $object instanceof ActionComm) {
			if (!empty($object->email_msgid) && in_array($object->type_code, array('AC_EMAIL', 'AC_EMAILIN_AUTO', 'AC_OTH_AUTO'))) {
				print dolGetButtonAction('', $langs->trans('ConvomailReply'), 'default', $compose.'?replyto='.((int) $object->id), '', true);
			}
		}

		return 0;
	}

	/**
	 * addMcpTools hook (context 'aimcp'): registers Convomail's MCP tools with the AI module's MCP server (docs/MCP.md).
	 * Only where that server exists: McpTool ships with it, not with every Dolibarr. The tools check rights and
	 * account access themselves. Experimental until Dolibarr v26: core's MCP contract is still moving, so the tools
	 * register only when MAIN_FEATURES_LEVEL >= 1, the same gate core puts its experimental AI options behind.
	 *
	 * @param  array<string,mixed> $parameters  Hook parameters (db, user, conf)
	 * @param  CommonObject|null   $object      The McpHandler
	 * @param  string              $action      Action
	 * @param  HookManager         $hookmanager Hook manager
	 * @return int                              0
	 */
	public function addMcpTools($parameters, &$object, &$action, $hookmanager)
	{
		global $db, $user, $conf;

		if (!isModEnabled('convomail') || !class_exists('McpTool')) {
			return 0;
		}
		if (getDolGlobalInt('MAIN_FEATURES_LEVEL') < 1) {
			return 0;
		}
		dol_include_once('/convomail/class/convomailmcptools.class.php');
		if (!class_exists('ConvomailMcpTools')) {
			return 0;
		}
		$tooldb = !empty($parameters['db']) ? $parameters['db'] : $db;
		$tooluser = !empty($parameters['user']) ? $parameters['user'] : $user;
		$toolconf = !empty($parameters['conf']) ? $parameters['conf'] : $conf;
		// One list of tools per module: Dolibarr 24.0.x skips a bare tool instance without a word
		$this->results = array(array(new ConvomailMcpTools($tooldb, $tooluser, $toolconf)));
		return 0;
	}
}
