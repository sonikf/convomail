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
 * Email links (mailto:) of Dolibarr's pages open Convomail's compose page (setup switch CONVOMAIL_MAILTO_LINKS,
 * loaded by ActionsConvomail::printTopRightMenu). compose.php reads the link itself (mailto=...), and picks the
 * third party and contact of its address. Shift, Ctrl, Alt or Cmd, or a middle click: the computer's mail app,
 * as before. Not on the compose page itself, where leaving would lose the email being written.
 */
(function () {
	'use strict';

	var marker = document.getElementById('cm-mailto-links');
	if (!marker || document.querySelector('form [name="sendto"]')) {
		return;
	}
	var compose = marker.getAttribute('data-compose');
	document.addEventListener('click', function (ev) {
		if (ev.defaultPrevented || ev.button !== 0 || ev.shiftKey || ev.ctrlKey || ev.metaKey || ev.altKey) {
			return;
		}
		var a = ev.target.closest ? ev.target.closest('a[href]') : null;
		var href = a ? a.getAttribute('href') : '';
		if (!/^\s*mailto:/i.test(href)) {
			return;
		}
		ev.preventDefault();
		// backtopage: Cancel and a sent email come back to this page (compose.php ignores it until it reads one)
		window.location.href = compose + '?mailto=' + encodeURIComponent(href.trim()) + '&backtopage=' + encodeURIComponent(window.location.pathname + window.location.search);
	});
})();
