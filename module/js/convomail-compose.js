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
 *
 * Email templates (fill subject and body above the signature/quote), project contact chips (add to To / Cc),
 * address suggestions while typing in To / Cc / Bcc (jQuery UI autocomplete, as elsewhere in Dolibarr),
 * the AI writing tools of core's AI module, Send later, the checks before sending and Undo send.
 */

(function () {
	'use strict';

	function field(name) { return document.querySelector('[name="' + name + '"]'); }

	function addAddress(name, addr) {
		var input = field(name);
		if (!input) {
			return;
		}
		var current = input.value.trim();
		var bare = (addr.match(/<([^>]+)>/) || [null, addr])[1].toLowerCase();
		if (current.toLowerCase().indexOf(bare) !== -1) {
			return;
		}
		input.value = current ? current.replace(/,\s*$/, '') + ', ' + addr : addr;
	}

	function bindChips(box) {
		box.addEventListener('click', function (ev) {
			var chip = ev.target.closest('.cm-chip');
			if (!chip) {
				return;
			}
			ev.preventDefault();
			addAddress(ev.target.closest('[data-cc]') ? 'sendtocc' : 'sendto', chip.getAttribute('data-addr'));
		});
	}

	function renderChips(box, list) {
		box.textContent = '';
		list.forEach(function (c) {
			var addr = c.name ? c.name + ' <' + c.email + '>' : c.email;
			var chip = document.createElement('span');
			chip.className = 'cm-chip';
			chip.setAttribute('data-addr', addr);
			chip.title = c.role || c.email;
			chip.appendChild(document.createTextNode(c.name || c.email));
			var cc = document.createElement('a');
			cc.href = '#';
			cc.setAttribute('data-cc', '1');
			cc.textContent = box.getAttribute('data-cc-label');
			chip.appendChild(cc);
			box.appendChild(chip);
		});
	}

	function editorData() {
		if (window.CKEDITOR && CKEDITOR.instances.message) {
			return CKEDITOR.instances.message.getData();
		}
		var ta = field('message');
		return ta ? ta.value : '';
	}

	function setEditorData(html) {
		if (window.CKEDITOR && CKEDITOR.instances.message) {
			CKEDITOR.instances.message.setData(html);
		} else if (field('message')) {
			field('message').value = html;
		}
	}

	function normalized(text) {
		return (text || '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim();
	}

	/**
	 * The editor content split into what the user typed and what follows: the signature ("-- " line) or the quoted
	 * message (its intro line). The editor drops the classes and the blockquote put there by the server, so these
	 * two texts are what is left to find them by.
	 */
	function splitBody(html, intro) {
		var box = document.createElement('div');
		box.innerHTML = html;
		var nodes = Array.prototype.slice.call(box.childNodes);
		var stop = nodes.length;
		for (var i = 0; i < nodes.length; i++) {
			var n = nodes[i];
			var text = normalized(n.textContent);
			if (n.nodeType === 1 && (/^--( |$)/.test(text) || n.tagName === 'BLOCKQUOTE' || (intro && text.indexOf(intro) === 0))) {
				stop = i;
				break;
			}
		}
		var typed = document.createElement('div');
		var rest = document.createElement('div');
		nodes.forEach(function (n, i) { (i < stop ? typed : rest).appendChild(n); });
		return { typed: typed, rest: rest };
	}

	// AI output is HTML from a remote service: keep the content only, nothing that runs or would trip core's injection filter
	function cleanAiHtml(html) {
		html = String(html || '').trim().replace(/^```(?:html)?\s*/i, '').replace(/\s*```$/, '');
		var doc = new DOMParser().parseFromString(html, 'text/html');
		Array.prototype.forEach.call(doc.querySelectorAll('script, style, iframe, object, embed, form, link, meta, title'), function (el) { el.remove(); });
		Array.prototype.forEach.call(doc.body.querySelectorAll('*'), function (el) {
			Array.prototype.slice.call(el.attributes).forEach(function (a) {
				if (/^on/i.test(a.name) || a.name === 'contenteditable' || a.name === 'style' || /^\s*javascript:/i.test(a.value)) {
					el.removeAttribute(a.name);
				}
			});
		});
		var section = doc.body.querySelector('section');
		return (section && normalized(section.textContent) === normalized(doc.body.textContent) ? section.innerHTML : doc.body.innerHTML).trim();
	}

	/**
	 * AI writing tools (core's AI module, ai/ajax/generate_content.php): write from a prompt, or rephrase,
	 * shorten or translate the typed text. Only the typed part changes; signature and quote stay as they are.
	 */
	function bindAiTools(panel) {
		var $ = window.jQuery;
		var prompt = document.getElementById('cm-ai-prompt');
		var write = document.getElementById('cm-ai-write');
		var status = document.getElementById('cm-ai-status');
		var intro = normalized(panel.getAttribute('data-intro'));
		var busy = false;

		document.getElementById('cm-ai-toggle').addEventListener('click', function (ev) {
			ev.preventDefault();
			panel.classList.toggle('hideobject');
			if (!panel.classList.contains('hideobject')) {
				prompt.focus();
			}
		});
		prompt.addEventListener('input', function () { write.disabled = busy || !prompt.value.trim(); });
		prompt.addEventListener('keydown', function (ev) {
			if (ev.key === 'Enter' && !ev.shiftKey && prompt.value.trim()) {
				ev.preventDefault();
				write.click();
			}
		});

		function say(text, error) {
			status.textContent = text;
			status.classList.toggle('error', !!error);
			status.classList.toggle('hideobject', !text);
		}

		function run(fn, instructions, parts) {
			busy = true;
			write.disabled = true;
			panel.classList.add('cm-ai-busy');
			say(panel.getAttribute('data-wait'), false);
			var editor = window.CKEDITOR && CKEDITOR.instances.message;
			fetch(panel.getAttribute('data-url'), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ format: 'html', 'function': fn, instructions: instructions })
			}).then(function (r) {
				return r.text().then(function (text) { return { ok: r.ok, text: text }; });
			}).then(function (res) {
				// Core answers 200 with its error text when the provider can't be reached (UPSTREAM item 15)
				var failed = !res.ok || /^\s*(Error\b|Quota or allowed period exceeded)/.test(res.text);
				var html = failed ? '' : cleanAiHtml(res.text);
				if (!html) {
					// Parsed in an inert document: markup in the error text never runs
					var box = new DOMParser().parseFromString(res.text, 'text/html').body;
					throw new Error(normalized(box.textContent) || 'Error');
				}
				var rest = parts.rest.innerHTML.trim();
				var previous = editorData();
				setEditorData(html + (rest ? '<p>&nbsp;</p>' + rest : ''));
				prompt.value = '';
				// The editor's own undo can't step back over setData(): offer an explicit one
				say(panel.getAttribute('data-done') + ' ', false);
				var undo = document.createElement('a');
				undo.href = '#';
				undo.textContent = panel.getAttribute('data-undo');
				undo.addEventListener('click', function (ev) {
					ev.preventDefault();
					setEditorData(previous);
					say('', false);
				});
				status.appendChild(undo);
			}).catch(function (e) {
				say(e.message, true);
			}).then(function () {
				busy = false;
				write.disabled = !prompt.value.trim();
				panel.classList.remove('cm-ai-busy');
			});
		}

		write.addEventListener('click', function () {
			var ask = prompt.value.trim();
			if (!ask || busy) {
				return;
			}
			var parts = splitBody(editorData(), intro);
			var draft = normalized(parts.typed.textContent);
			var instructions = ask;
			if (draft) {
				instructions += '\n\nUse and improve this draft:\n' + parts.typed.innerHTML;
			}
			if (panel.getAttribute('data-mode') !== 'new' && panel.getAttribute('data-quote')) {
				instructions += '\n\nThis email ' + (panel.getAttribute('data-mode') === 'forward' ? 'forwards' : 'answers') + ' the message below. Do not repeat it.\n'
					+ panel.getAttribute('data-intro') + '\n' + panel.getAttribute('data-quote');
			}
			instructions += '\n\nWrite only the body text: no subject line and no signature, they are added separately.';
			run('textgenerationemail', instructions, parts);
		});

		function onChoice(id, fn, build) {
			var sel = document.getElementById(id);
			if (!sel || !$) {
				return;
			}
			$(sel).on('change', function () {
				var value = sel.value;
				if (!value || value === '-1' || value === '0' || busy) {
					return;
				}
				var parts = splitBody(editorData(), intro);
				if (!normalized(parts.typed.textContent)) {
					say(panel.getAttribute('data-empty'), true);
				} else {
					run(fn, build(value, parts.typed.innerHTML), parts);
				}
				$(sel).val('-1').trigger('change.select2');
			});
		}
		// Same instructions as core's mail form (core/class/html.formai.class.php)
		onChoice('cm_ai_rephrase', 'textrephraser', function (style, text) {
			return 'Rephrase the following text in a ' + style + ' style: ' + text;
		});
		onChoice('cm_ai_summarize', 'textsummarize', function (value, text) {
			var p = value.split('_');
			var unit = { w: 'words', p: 'paragraphs', pc: 'percent' }[p[1]] || 'words';
			return 'Summarize the following text ' + (unit === 'percent' ? 'by ' : 'in ') + p[0] + ' ' + unit + ': ' + text;
		});
		onChoice('cm_ai_translate', 'texttranslation', function (lang, text) {
			return 'Translate only the following text to ' + lang + ': ' + text;
		});
	}

	// The part of an address list being typed: after the last comma that is not inside quotes
	function lastTerm(value) {
		var inquote = false, start = 0;
		for (var i = 0; i < value.length; i++) {
			if (value[i] === '"') { inquote = !inquote; }
			if (value[i] === ',' && !inquote) { start = i + 1; }
		}
		return { head: value.slice(0, start), term: value.slice(start).replace(/^\s+/, '') };
	}

	function bindAddressAutocomplete(input) {
		var $ = window.jQuery;
		if (!$ || !$.fn.autocomplete) {
			return;
		}
		var url = input.getAttribute('data-cm-addresses');
		var only = input.getAttribute('data-cm-only') || '';
		// The user fields list every employee from the first click; the other fields wait for two letters
		var minimum = only ? 0 : 2;
		var kinds = {};
		try { kinds = JSON.parse(input.getAttribute('data-cm-kinds') || '{}'); } catch (e) { kinds = {}; }
		$(input).on('keydown', function (ev) {
			// Tab picks the highlighted suggestion instead of leaving the field
			var inst = $(this).autocomplete('instance');
			if (ev.keyCode === $.ui.keyCode.TAB && inst && inst.menu.active) {
				ev.preventDefault();
			}
		}).on('click', function () {
			if (only && !$(this).autocomplete('widget').is(':visible')) {
				$(this).autocomplete('search', this.value);
			}
		}).autocomplete({
			minLength: minimum,
			delay: 200,
			source: function (request, response) {
				var split = lastTerm(request.term);
				if (split.term.length < minimum) {
					response([]);
					return;
				}
				$.getJSON(url, only ? { term: split.term, only: only } : { term: split.term }).done(function (data) {
					data = Array.isArray(data) ? data : [];
					// Users already in the field are not offered again: whole addresses, so anick@ doesn't hide nick@
					var picked = split.head.toLowerCase().match(/[^\s<>,;"']+@[^\s<>,;"']+/g) || [];
					response(only ? data.filter(function (d) { return d.kind === 'more' || picked.indexOf(String(d.email).toLowerCase()) === -1; }) : data);
				}).fail(function () { response([]); });
			},
			focus: function () { return false; },
			select: function (ev, ui) {
				if (ui.item.kind === 'more') {
					return false;
				}
				// Replace what was typed with the chosen address, ready for the next one
				var head = lastTerm(this.value).head.replace(/\s*$/, '');
				this.value = head + (head ? ' ' : '') + ui.item.value + ', ';
				this.dispatchEvent(new Event('input', { bubbles: true }));
				return false;
			}
		});
		$(input).autocomplete('widget').addClass('cm-ac-menu');
		$(input).autocomplete('instance')._renderItem = function (ul, item) {
			if (item.kind === 'more') {
				// Not an address: a hint that typing narrows the list
				return $('<li class="ui-state-disabled cm-ac-more">').text(input.getAttribute('data-cm-more') || '').appendTo(ul);
			}
			// Built from text nodes: names and addresses come from the database
			var row = $('<div class="cm-ac-item">');
			row.append($('<span class="cm-ac-name">').text(item.name || item.email));
			if (item.name) {
				row.append($('<span class="cm-ac-email">').text(item.email));
			}
			var extra = [kinds[item.kind] || '', item.detail || ''].filter(Boolean).join(' · ');
			if (extra) {
				row.append($('<span class="cm-ac-kind">').text(extra));
			}
			return $('<li>').append(row).appendTo(ul);
		};
	}

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('input[data-cm-addresses]').forEach(bindAddressAutocomplete);

		// The browser stops a send without recipient or subject before anything leaves: the server refuses it too,
		// but its answer is a new page, and picked files can't be put back in a file field. Cancel skips the check.
		var subject = field('subject');
		if (subject && subject.form) {
			[field('sendto'), subject].forEach(function (input) {
				if (input) {
					input.required = true;
					input.pattern = '.*\\S.*';	// not just spaces
				}
			});
			subject.form.querySelectorAll('[name="cancel"]').forEach(function (b) { b.formNoValidate = true; });
			// To may stay empty when another recipient field has someone (Cc- or Bcc-only mail)
			var to = field('sendto');
			var others = ['sendtouser', 'sendtocc', 'sendtoccuser', 'sendtobcc', 'sendtobccuser'].map(field).filter(Boolean);
			if (to && others.length) {
				var syncRequired = function () {
					to.required = !others.some(function (input) { return input.value.trim() !== ''; });
				};
				others.forEach(function (input) {
					input.addEventListener('input', syncRequired);
					input.addEventListener('change', syncRequired);
				});
				syncRequired();
			}
		}

		var chips = document.getElementById('cm-projectcontacts');
		if (chips) {
			bindChips(chips);
			var reload = function (projectid) {
				if (!projectid || projectid === '-1' || projectid === '0') {
					chips.textContent = '';
					return;
				}
				fetch(chips.getAttribute('data-url') + '?id=' + encodeURIComponent(projectid), { credentials: 'same-origin' })
					.then(function (r) { return r.ok ? r.json() : []; })
					.then(function (list) { renderChips(chips, list || []); });
			};
			// The project selector may be a select2: listen through jQuery when present
			if (window.jQuery) {
				jQuery(document).on('change', '#projectid', function () { reload(this.value); });
			} else if (document.getElementById('projectid')) {
				document.getElementById('projectid').addEventListener('change', function () { reload(this.value); });
			}
		}

		// The third party's address and contacts, for the third party picked (people already shown for the project left out)
		var socchips = document.getElementById('cm-thirdpartycontacts');
		if (socchips) {
			bindChips(socchips);
			var reloadSoc = function (socid) {
				// Another third party: the contact the form was opened for is no longer the one written to
				var contact = field('contactid');
				if (contact) {
					contact.value = '0';
				}
				if (!socid || socid === '-1' || socid === '0') {
					socchips.textContent = '';
					return;
				}
				fetch(socchips.getAttribute('data-url') + '?socid=' + encodeURIComponent(socid), { credentials: 'same-origin' })
					.then(function (r) { return r.ok ? r.json() : []; })
					.then(function (list) {
						var shown = {};
						Array.prototype.forEach.call(document.querySelectorAll('#cm-projectcontacts .cm-chip'), function (c) {
							var m = /<([^>]+)>\s*$/.exec(c.getAttribute('data-addr') || '');
							shown[(m ? m[1] : c.getAttribute('data-addr') || '').toLowerCase()] = 1;
						});
						// Addresses already in To, Cc or Bcc are not offered again
						var recipients = {};
						(['sendto', 'sendtocc', 'sendtobcc'].map(function (n) { return field(n) ? field(n).value : ''; }).join(',').toLowerCase()
							.match(/[^\s<>,;"]+@[^\s<>,;"]+/g) || []).forEach(function (a) { recipients[a] = 1; });
						renderChips(socchips, (list || []).filter(function (c) {
							var email = (c.email || '').toLowerCase();
							return !shown[email] && !recipients[email];
						}));
					});
			};
			if (window.jQuery) {
				jQuery(document).on('change', '#socid', function () { reloadSoc(this.value); });
			} else if (document.getElementById('socid')) {
				document.getElementById('socid').addEventListener('change', function () { reloadSoc(this.value); });
			}
		}

		// Files picked from Dolibarr with the Document Browser module (optional): chips holding dbfile[] keys
		var dbbtn = document.getElementById('cm-docbrowser');
		var dbbox = document.getElementById('cm-dbfiles');
		if (dbbtn && dbbox && window.DocBrowser) {
			var picked = [];
			var renderPicked = function () {
				dbbox.textContent = '';
				var total = 0;
				picked.forEach(function (f, i) {
					total += f.size || 0;
					var chip = document.createElement('span');
					chip.className = 'cm-chip cm-dbchip';
					chip.title = f.record || f.name;
					var icon = document.createElement('span');
					icon.className = 'fa fa-' + (f.icon || 'file') + ' pictofixedwidth';
					chip.appendChild(icon);
					chip.appendChild(document.createTextNode(f.name + ' (' + f.sizetext + ')'));
					var input = document.createElement('input');
					input.type = 'hidden';
					input.name = 'dbfile[]';
					input.value = f.key;
					chip.appendChild(input);
					var x = document.createElement('a');
					x.href = '#';
					x.textContent = '×';
					x.title = dbbox.getAttribute('data-remove');
					x.addEventListener('click', function (ev) {
						ev.preventDefault();
						picked.splice(i, 1);
						renderPicked();
					});
					chip.appendChild(x);
					dbbox.appendChild(chip);
				});
				if (window.DocBrowser.maxBytes > 0 && total > window.DocBrowser.maxBytes) {
					var note = document.createElement('div');
					note.className = 'opacitymedium';
					note.textContent = dbbox.getAttribute('data-overlimit');
					dbbox.appendChild(note);
				}
			};
			try { picked = JSON.parse(dbbox.getAttribute('data-files') || '[]') || []; } catch (e) { picked = []; }
			renderPicked();
			dbbtn.addEventListener('click', function () {
				var project = document.getElementById('projectid');
				window.DocBrowser.open({
					// Read when the dialog opens, so a third party or project chosen on the form is used
					context: function () {
						return {
							socid: (field('socid') || {}).value || '',
							contactid: (field('contactid') || {}).value || '',
							projectid: project ? project.value : '',
							origin: (field('origin') || {}).value || '',
							originid: (field('originid') || {}).value || ''
						};
					},
					onPick: function (files) {
						files.forEach(function (f) {
							if (!picked.some(function (p) { return p.key === f.key; })) {
								picked.push(f);
							}
						});
						renderPicked();
					}
				});
			});
		}

		/**
		 * Files dragged in from the computer, anywhere on the page or into the editor's text: an overlay says what a
		 * drop will do. Images dropped on the text go in it at the drop point (as pasted images do, up to 2 MB each);
		 * every other file, and anything dropped elsewhere on the page, goes to add() as an attachment. A drop that
		 * misses never makes the browser open the file (and leave the draft). Drags that start in the page itself
		 * (an image moved inside the text) are left alone.
		 */
		function watchDrops(add, labels) {
			var INLINE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
			var INLINE_MAX = 2097152;
			var overlay = null;
			var box = null;
			var hideTimer = null;
			var internal = false;
			if (add) {
				overlay = document.createElement('div');
				overlay.className = 'cm-drop-overlay';
				overlay.setAttribute('aria-hidden', 'true');
				box = document.createElement('div');
				box.className = 'cm-drop-overlay-box';
				overlay.appendChild(box);
				document.body.appendChild(overlay);
			}
			var hasFiles = function (ev) {
				return !internal && ev.dataTransfer && Array.prototype.indexOf.call(ev.dataTransfer.types || [], 'Files') !== -1;
			};
			// While dragging, only the types are known (not the sizes): "into the text" when every item is an image
			var allImages = function (ev) {
				var items = ev.dataTransfer.items;
				if (!items || !items.length) {
					return false;
				}
				return Array.prototype.every.call(items, function (it) { return it.kind === 'file' && INLINE_TYPES.indexOf(it.type) !== -1; });
			};
			var hide = function () {
				if (overlay) {
					overlay.classList.remove('cm-drop-on');
				}
			};
			// Put the editor's caret where the files were dropped, so the images land there
			var caretAtDrop = function (ed, ev) {
				var doc = ed.document.$;
				var native = null;
				if (doc.caretRangeFromPoint) {
					native = doc.caretRangeFromPoint(ev.clientX, ev.clientY);
				} else if (doc.caretPositionFromPoint) {
					var pos = doc.caretPositionFromPoint(ev.clientX, ev.clientY);
					if (pos) {
						native = { startContainer: pos.offsetNode, startOffset: pos.offset };
					}
				}
				if (!native || !native.startContainer) {
					return;
				}
				try {
					var range = ed.createRange();
					range.setStart(new CKEDITOR.dom.node(native.startContainer), native.startOffset);
					range.collapse(true);
					ed.getSelection().selectRanges([range]);
				} catch (e) { /* at the caret it had */ }
			};
			var insertImages = function (ed, files) {
				files.forEach(function (f) {
					var reader = new FileReader();
					reader.onload = function () {
						var img = new CKEDITOR.dom.element('img', ed.document);
						img.setAttribute('src', String(reader.result));
						img.setAttribute('alt', f.name);
						ed.insertElement(img);
					};
					reader.readAsDataURL(f);
				});
			};
			var watch = function (doc, ed) {
				if (!doc || doc.cmDropWatched) {
					return;
				}
				doc.cmDropWatched = true;
				doc.addEventListener('dragstart', function () { internal = true; }, true);
				doc.addEventListener('dragend', function () { internal = false; }, true);
				doc.addEventListener('dragover', function (ev) {
					if (!hasFiles(ev)) {
						return;
					}
					ev.preventDefault();
					ev.stopPropagation();
					ev.dataTransfer.dropEffect = add ? 'copy' : 'none';
					if (overlay) {
						// Shown while files are over the page or the editor, gone a moment after they leave both
						box.textContent = (ed && allImages(ev)) ? labels.inline : labels.attach;
						overlay.classList.add('cm-drop-on');
						clearTimeout(hideTimer);
						hideTimer = setTimeout(hide, 250);
					}
				}, true);
				doc.addEventListener('drop', function (ev) {
					if (hasFiles(ev)) {
						ev.preventDefault();
						ev.stopPropagation();	// before the editor's own drop handling
						hide();
						var files = Array.prototype.slice.call(ev.dataTransfer.files || []);
						if (add && ed) {
							var inline = files.filter(function (f) { return INLINE_TYPES.indexOf(f.type) !== -1 && f.size <= INLINE_MAX; });
							if (inline.length) {
								caretAtDrop(ed, ev);
								insertImages(ed, inline);
							}
							files = files.filter(function (f) { return inline.indexOf(f) === -1; });
						}
						if (add && files.length) {
							add(files);
						}
					}
					internal = false;
				}, true);
			};
			watch(document, null);
			// The editor's text is a document of its own (an iframe), made again when switching to source and back
			if (window.CKEDITOR) {
				var hook = function (ed) {
					ed.on('contentDom', function () { watch(ed.document && ed.document.$, ed); });
					if (ed.status === 'ready' && ed.document) {
						watch(ed.document.$, ed);
					}
				};
				Object.keys(CKEDITOR.instances).forEach(function (k) { hook(CKEDITOR.instances[k]); });
				CKEDITOR.on('instanceCreated', function (e) { hook(e.editor); });
			}
		}

		// Files from the computer: a chip each (name, size, x), added across picks instead of replacing them, and
		// files dropped anywhere on the page (watchDrops()); the chosen ones are put back in the field, which the form sends
		var upInput = document.getElementById('cm-upload');
		var upBtn = document.getElementById('cm-upload-btn');
		var upBox = document.getElementById('cm-uploads');
		var canSet = false;
		try {
			canSet = typeof DataTransfer === 'function' && !!new DataTransfer().files;
		} catch (e) { canSet = false; }
		if (upInput && upBtn && upBox && canSet) {
			var chosen = [];
			var limit = parseInt(upBox.getAttribute('data-max'), 10) || 0;
			var sizeText = function (b) {
				return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
			};
			var sync = function () {
				var dt = new DataTransfer();
				chosen.forEach(function (f) { dt.items.add(f); });
				upInput.files = dt.files;
			};
			var renderUploads = function () {
				upBox.textContent = '';
				var total = 0;
				chosen.forEach(function (f, i) {
					total += f.size;
					var chip = document.createElement('span');
					chip.className = 'cm-chip cm-dbchip cm-upchip';
					chip.title = f.name;
					var icon = document.createElement('span');
					icon.className = 'fa fa-paperclip pictofixedwidth';
					chip.appendChild(icon);
					chip.appendChild(document.createTextNode(f.name + ' (' + sizeText(f.size) + ')'));
					var x = document.createElement('a');
					x.href = '#';
					x.textContent = '\u00d7';
					x.title = upBox.getAttribute('data-remove');
					x.addEventListener('click', function (ev) {
						ev.preventDefault();
						chosen.splice(i, 1);
						sync();
						renderUploads();
					});
					chip.appendChild(x);
					upBox.appendChild(chip);
				});
				if (limit > 0 && total > limit) {
					var note = document.createElement('div');
					note.className = 'warning';
					note.textContent = upBox.getAttribute('data-overlimit');
					upBox.appendChild(note);
				}
			};
			var add = function (list) {
				Array.prototype.forEach.call(list || [], function (f) {
					if (!chosen.some(function (c) { return c.name === f.name && c.size === f.size && c.lastModified === f.lastModified; })) {
						chosen.push(f);
					}
				});
				sync();
				renderUploads();
			};
			upInput.classList.add('cm-upload-field');
			upBtn.hidden = false;
			upBtn.addEventListener('click', function () { upInput.click(); });
			// The browser replaces the field's files on each pick: keep the earlier ones
			upInput.addEventListener('change', function () { add(upInput.files); });
			watchDrops(add, { attach: upBox.getAttribute('data-drop'), inline: upBox.getAttribute('data-drop-inline') });
		} else if (upInput) {
			watchDrops(null, {});	// no chips here: a dropped file just never makes the browser leave the draft
		}

		var tpl = document.getElementById('cm-template');
		if (tpl) {
			loadMailboxTemplates(tpl);
			var account = field('accountid');
			if (account) {
				account.addEventListener('change', function () { loadMailboxTemplates(tpl); });
				if (window.jQuery) {
					jQuery(account).on('select2:select', function () { loadMailboxTemplates(tpl); });
				}
			}
			tpl.addEventListener('change', function () {
				if (!tpl.value) {
					return;
				}
				var chosen = tpl.options[tpl.selectedIndex];
				if (chosen && chosen.getAttribute('data-uid')) {
					openMailboxTemplate(tpl, chosen);
					return;
				}
				var project = document.getElementById('projectid');
				var plain = tpl.getAttribute('data-plain') === '1';
				var params = '?id=' + encodeURIComponent(tpl.value)
					+ '&socid=' + encodeURIComponent((field('socid') || {}).value || '')
					+ '&contactid=' + encodeURIComponent((field('contactid') || {}).value || '')
					+ '&projectid=' + encodeURIComponent(project ? project.value : '')
					+ '&origin=' + encodeURIComponent(tpl.getAttribute('data-origin') || '')
					+ '&originid=' + encodeURIComponent(tpl.getAttribute('data-originid') || '')
					+ (plain ? '&plain=1' : '');
				fetch(tpl.getAttribute('data-url') + params, { credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (data) {
						if (!data || !data.ok) {
							return;
						}
						// A reply or a forward keeps its subject (Re: / Fwd:), as the thread needs it
						if (data.subject && field('subject') && tpl.getAttribute('data-keepsubject') !== '1') {
							field('subject').value = data.subject;
						}
						// Put the template above what is there (signature, quoted message), dropping a leading empty line.
						// Searching for the signature markup is unreliable: the editor rewrites it.
						var current = plain
							? editorData().replace(/^\s*\n/, '')
							: editorData().replace(/^\s*<p>(\s|&nbsp;|<br\s*\/?>)*<\/p>\s*/i, '');
						setEditorData(plain ? data.body.replace(/\s+$/, '') + '\n\n' + current : data.body + current);
						// A template that joins files ticks the record's document, as on the record's own form
						var maindoc = document.getElementById('cm-maindoc');
						if (maindoc && data.joinfiles) {
							maindoc.checked = true;
						}
						tpl.value = '';
					});
			});
		}

		var aipanel = document.getElementById('cm-ai-panel');
		if (aipanel) {
			bindAiTools(aipanel);
		}

		bindSaves();
	});

	// Templates of the From mailbox (its Templates folder), listed under Dolibarr's own; the row shows when there is any
	function loadMailboxTemplates(tpl) {
		var account = field('accountid');
		var old = tpl.querySelector('optgroup[data-mailbox]');
		if (old) {
			old.remove();
		}
		showTemplateRow(tpl);
		if (!account || !account.value) {
			return;
		}
		var accountid = account.value;
		fetch(tpl.getAttribute('data-url') + '?accountid=' + encodeURIComponent(accountid), { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (data) {
				if (!data || !data.ok || !data.templates || !data.templates.length || account.value !== accountid) {
					return;
				}
				var group = document.createElement('optgroup');
				group.label = tpl.getAttribute('data-mailbox-label');
				group.setAttribute('data-mailbox', accountid);
				data.templates.forEach(function (t) {
					var o = document.createElement('option');
					o.value = 'mailbox:' + t.uid;
					o.textContent = t.subject || '…';
					o.setAttribute('data-uid', t.uid);
					o.setAttribute('data-folder', data.folder);
					o.setAttribute('data-account', accountid);
					group.appendChild(o);
				});
				tpl.appendChild(group);
				showTemplateRow(tpl);
			})
			.catch(function () { /* no templates offered: the mailbox may be unreachable, compose still works */ });
	}

	function showTemplateRow(tpl) {
		var row = document.getElementById('cm-template-row');
		if (row) {
			row.classList.toggle('hidden', tpl.options.length <= 1);
		}
	}

	// A template saved from this page is offered in the list at once, under Dolibarr's templates
	function addSavedTemplate(template) {
		var tpl = document.getElementById('cm-template');
		if (!tpl || !template || !template.id || tpl.querySelector('option[value="' + template.id + '"]')) {
			return;
		}
		var group = tpl.querySelector('optgroup[data-dolibarr]');
		if (!group) {
			group = document.createElement('optgroup');
			group.label = tpl.getAttribute('data-dolibarr-label');
			group.setAttribute('data-dolibarr', '1');
			tpl.insertBefore(group, tpl.querySelector('optgroup[data-mailbox]'));
		}
		var o = document.createElement('option');
		o.value = template.id;
		o.textContent = template.label;
		group.appendChild(o);
		showTemplateRow(tpl);
	}

	// A template of the mailbox opens as a new email (its text, recipients and attachments), with the page's records
	function openMailboxTemplate(tpl, chosen) {
		var typed = (field('subject') && field('subject').value.trim() !== '')
			|| editorData().replace(/<div class="convomail-signature"[\s\S]*$/i, '').replace(/<[^>]+>|&nbsp;|\s/g, '') !== '';
		if (typed && !window.confirm(tpl.getAttribute('data-confirm'))) {
			tpl.value = '';
			return;
		}
		var project = document.getElementById('projectid');
		var params = {
			mode: 'template', srcaccountid: chosen.getAttribute('data-account'), accountid: chosen.getAttribute('data-account'),
			folder: chosen.getAttribute('data-folder'), uid: chosen.getAttribute('data-uid'),
			socid: (field('socid') || {}).value || '', contactid: (field('contactid') || {}).value || '',
			projectid: project ? project.value : '', origin: (field('origin') || {}).value || '',
			originid: (field('originid') || {}).value || '', replyto: (field('replyto') || {}).value || ''
		};
		var query = Object.keys(params).filter(function (k) { return params[k] !== '' && params[k] !== '0'; })
			.map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
		window.location.href = tpl.getAttribute('data-compose') + '?' + query;
	}

	// Save draft and Save as template: the form is posted in the background, so it stays as it is with its files.
	// A draft saved again replaces the previous one (the page keeps its place in draftaccountid/draftfolder/draftuid),
	// except an opened draft, whose page reloads on the new one. A template goes to the user's Dolibarr templates.
	function bindSaves() {
		var box = document.querySelector('.cm-compose-buttons');
		var status = document.getElementById('cm-save-status');
		if (!box || !status || typeof FormData !== 'function' || typeof fetch !== 'function') {
			return;	// without script the dropdown can't open either (core opens it): the saves are simply absent
		}
		var form = box.closest('form');
		var show = function (lines, isError) {
			status.textContent = '';
			status.className = 'cm-save-status ' + (isError ? 'error' : 'opacitymedium');
			(lines || []).forEach(function (line, i) {
				if (i) {
					status.appendChild(document.createElement('br'));
				}
				// Messages come as HTML from the server's translations: shown as text
				var tmp = document.createElement('div');
				tmp.innerHTML = line;
				status.appendChild(document.createTextNode(tmp.textContent));
			});
		};
		box.querySelectorAll('a[data-cmsave]').forEach(function (btn) {
			btn.addEventListener('click', function (ev) {
				ev.preventDefault();
				if (btn.classList.contains('butActionRefused')) {
					return;	// a save is already running
				}
				var kind = btn.getAttribute('data-cmsave');
				// An opened draft saved again is replaced, and its attachments are offered from it: the page then opens
				// the new draft instead (a normal post; the items are anchors, so the field goes in by hand)
				var mode = form.querySelector('[name="mode"]');
				if (kind === 'draft' && mode && mode.value === 'draft') {
					var hidden = document.createElement('input');
					hidden.type = 'hidden';
					hidden.name = 'cmsave';
					hidden.value = 'draft';
					form.appendChild(hidden);
					form.submit();
					return;
				}
				if (window.CKEDITOR && CKEDITOR.instances.message) {
					CKEDITOR.instances.message.updateElement();
				}
				var data = new FormData(form);
				data.set('cmsave', kind);
				data.set('cmajax', '1');
				// Core's disabled look on butAction while the save runs
				var buttons = box.querySelectorAll('a[data-cmsave]');
				buttons.forEach(function (b) { b.classList.add('butActionRefused'); });
				// The items sit in core's dropdown (opened by core's handler): close it once one is picked, and show
				// Dolibarr's input feedback classes (theme input-feedback.css; nothing on older themes) on its toggle
				var holder = btn.closest('.dropdown-holder');
				var shown = btn;
				if (holder) {
					holder.classList.remove('open');
					shown = holder.querySelector('.dropdown-toggle') || btn;
				}
				var feedback = function (state) {
					shown.classList.remove('processing-feedback', 'success-feedback', 'fail-feedback');
					if (state) {
						shown.classList.add(state + '-feedback');
						if (state !== 'processing') {
							setTimeout(function () { shown.classList.remove(state + '-feedback'); }, 1500);
						}
					}
				};
				feedback('processing');
				show([box.getAttribute('data-saving')], false);
				fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						if (res && res.ok && res.draft && kind === 'draft') {
							form.querySelector('[name="draftaccountid"]').value = res.draft.accountid;
							form.querySelector('[name="draftfolder"]').value = res.draft.folder;
							form.querySelector('[name="draftuid"]').value = res.draft.uid;
						}
						if (res && res.ok && res.template && kind === 'template') {
							addSavedTemplate(res.template);
						}
						show(res && res.ok ? res.messages : (res && res.errors && res.errors.length ? res.errors : ['?']), !(res && res.ok));
						feedback(res && res.ok ? 'success' : 'fail');
					})
					.catch(function (e) { show([String(e)], true); feedback('fail'); })
					.then(function () { buttons.forEach(function (b) { b.classList.remove('butActionRefused'); }); });
			});
		});
	}

	// Send later, the checks before sending, and Undo send (compose.php sets them up on .cm-compose-buttons)
	document.addEventListener('DOMContentLoaded', function () {
		var box = document.querySelector('.cm-compose-buttons');
		var conf = document.getElementById('cm-sendchecks');
		var form = box && box.closest('form');
		if (!form || !conf) {
			return;
		}
		var texts = {};
		try {
			texts = JSON.parse(conf.getAttribute('data-texts') || '{}');
		} catch (e) { texts = {}; }
		var status = document.getElementById('cm-save-status');
		var sendBtn = form.querySelector('.cm-compose-buttons input[name="save"]');

		// Send later: the item of the Save menu opens the date and time under the buttons
		var later = document.getElementById('cm-sendlater');
		var laterItem = box.querySelector('a[data-cmlater]');
		if (later && laterItem) {
			laterItem.addEventListener('click', function (ev) {
				ev.preventDefault();
				var holder = laterItem.closest('.dropdown-holder');
				if (holder) {
					holder.classList.remove('open');
				}
				later.hidden = false;
				at.disabled = false;
				at.focus();
			});
			// Closed, the field is off: an old time in it must not stop a normal send
			var at = document.getElementById('cm-sendat');
			later.querySelector('.cm-sendlater-close').addEventListener('click', function (ev) {
				ev.preventDefault();
				later.hidden = true;
				at.disabled = true;
			});
			// Enter in the field schedules: the form's first button, the one Enter would use, sends now
			at.addEventListener('keydown', function (ev) {
				if (ev.key === 'Enter') {
					ev.preventDefault();
					later.querySelector('input[name="sendlater"]').click();
				}
			});
		}

		// Shown in a jQuery UI dialog where core loads it, else the browser's own
		var ask = function (message, done) {
			if (window.jQuery && jQuery.fn.dialog) {
				var buttons = {};
				buttons[texts.SendAnyway || 'OK'] = function () { jQuery(this).dialog('close'); done(true); };
				buttons[texts.GoBack || 'Cancel'] = function () { jQuery(this).dialog('close'); done(false); };
				jQuery('<div>').text(message).dialog({ modal: true, width: 460, buttons: buttons, close: function () { jQuery(this).remove(); } });
			} else {
				done(window.confirm(message));
			}
		};

		// The words that mean "attached", in the languages Convomail is used in
		var attachWords = ['attach', 'enclosed', 'συνημμέν', 'επισυν', 'pièce jointe', 'pièces jointes', 'ci-joint', 'anhang', 'angehängt', 'beigefügt',
			'adjunto', 'adjunta', 'allegat', 'anexo', 'em anexo', 'bijlage', 'załącz', 'вложен', 'прикреп', 'приложен', 'u prilogu', 'прилог'];
		var hasAttachment = function () {
			var up = document.getElementById('cm-upload');
			return !!((up && up.files && up.files.length) || form.querySelector('input[name="dbfile[]"]')
				|| form.querySelector('input[name="fwdparts[]"]:checked') || form.querySelector('#cm-maindoc:checked'));
		};
		var mentionsAttachment = function () {
			// Only what the user wrote: not the signature or the quoted email
			var typed = splitBody(editorData(), normalized(conf.getAttribute('data-intro') || '')).typed.textContent.toLowerCase();
			return attachWords.some(function (w) { return typed.indexOf(w) !== -1; });
		};
		var visibleCount = function () {
			var n = 0;
			['sendto', 'sendtocc'].forEach(function (name) {
				var input = field(name);
				n += input ? (input.value.match(/[^\s,;<>"]+@[^\s,;<>"]+/g) || []).length : 0;
			});
			['sendtouser', 'sendtoccuser'].forEach(function (name) {
				var input = field(name);
				n += input ? input.value.split(',').filter(function (v) { return v.trim() !== ''; }).length : 0;
			});
			return n;
		};
		var checks = function (done) {
			var list = [];
			if (conf.getAttribute('data-checkattach') === '1' && !hasAttachment() && mentionsAttachment()) {
				list.push(texts.CheckAttachment);
			}
			var max = parseInt(conf.getAttribute('data-visiblemax'), 10) || 0;
			var count = visibleCount();
			if (max > 0 && count > max) {
				list.push(String(texts.CheckRecipients || '').replace('%s', count));
			}
			var next = function (i) {
				if (i >= list.length) {
					done(true);
					return;
				}
				ask(list[i], function (ok) {
					if (ok) {
						next(i + 1);
					} else {
						done(false);
					}
				});
			};
			next(0);
		};

		// Undo send: the email waits a few seconds in the page, with Undo and Send now, before it is posted
		var undo = parseInt(conf.getAttribute('data-undo'), 10) || 0;
		var passed = false;
		var waiting = null;
		var buttons = function (off) {
			form.querySelectorAll('.cm-compose-buttons .butAction, .cm-compose-buttons input[type="submit"]').forEach(function (b) {
				if (!b.closest('#cm-save-status')) {
					b.classList.toggle('butActionRefused', off);
					if (b.tagName === 'INPUT') {
						b.disabled = off;
					}
				}
			});
		};
		var leaving = function (ev) {
			ev.preventDefault();
			ev.returnValue = texts.NotSentYet || '';
			return ev.returnValue;
		};
		var post = function (submitter) {
			passed = true;
			window.removeEventListener('beforeunload', leaving);
			buttons(false);
			if (form.requestSubmit) {
				form.requestSubmit(submitter);
			} else {
				submitter.click();
			}
		};
		var countdown = function (submitter) {
			var left = undo;
			status.textContent = '';
			status.className = 'cm-save-status cm-undo';
			var label = document.createElement('span');
			var undoBtn = document.createElement('button');
			undoBtn.type = 'button';
			undoBtn.className = 'button smallpaddingimp small';
			undoBtn.textContent = texts.Undo || 'Undo';
			var nowBtn = document.createElement('button');
			nowBtn.type = 'button';
			nowBtn.className = 'button smallpaddingimp small';
			nowBtn.textContent = texts.SendNow || 'Send now';
			status.appendChild(label);
			status.appendChild(document.createTextNode(' '));
			status.appendChild(undoBtn);
			status.appendChild(document.createTextNode(' '));
			status.appendChild(nowBtn);
			var tick = function () {
				label.textContent = String(texts.UndoSending || '%s').replace('%s', left);
			};
			tick();
			buttons(true);
			window.addEventListener('beforeunload', leaving);
			waiting = setInterval(function () {
				left--;
				if (left <= 0) {
					clearInterval(waiting);
					waiting = null;
					post(submitter);
				} else {
					tick();
				}
			}, 1000);
			undoBtn.addEventListener('click', function () {
				clearInterval(waiting);
				waiting = null;
				window.removeEventListener('beforeunload', leaving);
				buttons(false);
				status.className = 'cm-save-status opacitymedium';
				status.textContent = texts.Undone || '';
			});
			nowBtn.addEventListener('click', function () {
				clearInterval(waiting);
				waiting = null;
				post(submitter);
			});
			undoBtn.focus();
		};

		// The browser has already checked the required fields when submit fires; Cancel and the saves skip all this
		form.addEventListener('submit', function (ev) {
			var submitter = ev.submitter;
			if (passed || waiting || !submitter || (submitter.name !== 'save' && submitter.name !== 'sendlater')) {
				return;
			}
			ev.preventDefault();
			if (window.CKEDITOR && CKEDITOR.instances.message) {
				CKEDITOR.instances.message.updateElement();
			}
			checks(function (ok) {
				if (!ok) {
					return;
				}
				if (submitter.name === 'save' && undo > 0 && submitter === sendBtn) {
					countdown(submitter);
				} else {
					// After this submit event: the browser ignores a submit asked for while one is being handled
					setTimeout(function () { post(submitter); }, 0);
				}
			});
		});
	});
})();
