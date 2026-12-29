/* Media Duplicate Manager — admin interactions: group cards, merging, the dialog and the helpers the rest share */
(function () {
	'use strict';

	var L = window.honeillMdm || {};

	function t(str) {
		return typeof str === 'string' ? str : '';
	}

	function format(str, a, b) {
		return t(str).replace('%1$d', a).replace('%2$d', b).replace('%d', a).replace('%%', '%');
	}

	// Everything one bulk action does shares a run, so the Clean-up Log can undo it as one.
	function newRun() {
		return 'r' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
	}

	function speak(message) {
		if (window.wp && window.wp.a11y && window.wp.a11y.speak) {
			window.wp.a11y.speak(message, 'polite');
		}
	}

	// One dialog for every question, in place of the browser's own pop-ups: a browser can be told to stop
	// showing those, after which each action would silently do nothing. Resolves true for yes. With
	// "statement" there is nothing to decide: the message is shown with one button.
	function ask(message, opener, statement) {
		var dialog = document.querySelector('dialog.honeill-mdm-confirm');
		if (!dialog || typeof dialog.showModal !== 'function') {
			if (statement) {
				window.alert(message);
				return Promise.resolve(false);
			}
			return Promise.resolve(window.confirm(message));
		}
		return new Promise(function (resolve) {
			var yes = dialog.querySelector('.honeill-mdm-confirm__yes');
			var no = dialog.querySelector('.honeill-mdm-confirm__no');
			var answer = false;

			function onYes() {
				answer = true;
				dialog.close();
			}

			function onNo() {
				dialog.close();
			}

			function onClose() {
				yes.removeEventListener('click', onYes);
				no.removeEventListener('click', onNo);
				dialog.removeEventListener('close', onClose);
				if (opener && document.body.contains(opener) && !opener.disabled) {
					opener.focus();
				}
				resolve(answer);
			}

			dialog.querySelector('.honeill-mdm-confirm__text').textContent = message;
			yes.hidden = !!statement;
			no.textContent = no.getAttribute(statement ? 'data-ok' : 'data-cancel');
			yes.addEventListener('click', onYes);
			no.addEventListener('click', onNo);
			dialog.addEventListener('close', onClose);
			dialog.showModal();
			no.focus();
		});
	}

	// A submit button named "submit" hides the form's own submit(), so it is called from the prototype.
	function plainSubmit(form) {
		window.HTMLFormElement.prototype.submit.call(form);
	}

	// What a form asks before it is sent: null for nothing. A button can ask its own question.
	function questionFor(form, button) {
		var n;
		if (button && button.hasAttribute('data-confirm')) {
			return { text: button.getAttribute('data-confirm') };
		}
		if (form.classList.contains('honeill-mdm-merge-form')) {
			n = countTicked(form);
			if (n < 1) {
				return { text: t(L.nothingPicked), statement: true };
			}
			return { text: L.deleteMode === 'repoint' ? format(L.confirmRepoint, n) : format(L.confirmDelete, n, L.quarantineDays) };
		}
		if (form.classList.contains('honeill-mdm-dismiss-form')) {
			return { text: t(L.confirmDismiss) };
		}
		if (form.classList.contains('honeill-mdm-unused-form')) {
			n = form.querySelectorAll('input[name="ids[]"]:checked').length;
			if (n < 1) {
				return { text: t(L.selectUnused), statement: true };
			}
			return { text: format(L.confirmUnused, n, L.quarantineDays) };
		}
		return form.hasAttribute('data-confirm') ? { text: form.getAttribute('data-confirm') } : null;
	}

	// Asked once, for every form, before the form's own handler sees the submit. After a yes the form is
	// sent again and let through.
	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || !form.closest || !form.closest('.honeill-mdm-wrap')) {
			return;
		}
		var question = questionFor(form, e.submitter);
		if (!question) {
			return;
		}
		if (form.honeillMdmAgreed) {
			form.honeillMdmAgreed = false;
			return;
		}
		e.preventDefault();
		e.stopImmediatePropagation();
		var button = e.submitter || form.querySelector('[type="submit"]');
		ask(question.text, button, question.statement).then(function (yes) {
			if (!yes) {
				return;
			}
			form.honeillMdmAgreed = true;
			if (!form.elements.asked) {
				form.insertAdjacentHTML('beforeend', '<input type="hidden" name="asked" value="1">'); // so that the server doesn't ask again
			}
			if (typeof form.requestSubmit === 'function') {
				form.requestSubmit(button && button.form === form ? button : undefined);
			} else {
				plainSubmit(form);
			}
		});
	}, true);

	function humanBytes(bytes) {
		var units = ['B', 'KB', 'MB', 'GB', 'TB'];
		var i = 0;
		while (bytes >= 1024 && i < units.length - 1) {
			bytes /= 1024;
			i++;
		}
		return (i ? bytes.toFixed(1) : String(bytes)) + ' ' + units[i];
	}

	// Disabling the focused button would drop keyboard focus to the page; move it to the nearest status message.
	function disable(button) {
		var hadFocus = document.activeElement === button;
		button.disabled = true;
		if (!hadFocus) {
			return;
		}
		var area = button.closest('.honeill-mdm-group, .honeill-mdm-bulk, form, .honeill-mdm-panel') || document;
		var target = area.querySelector('[role="status"]') || document.querySelector('.honeill-mdm-wrap h1');
		if (target) {
			if (!target.hasAttribute('tabindex')) {
				target.setAttribute('tabindex', '-1');
			}
			target.focus();
		}
	}

	/* ------------------------------------------------------------------
	 * Notices and requests
	 * ---------------------------------------------------------------- */

	function notice(message, type) {
		var wrap = document.querySelector('.honeill-mdm-wrap');
		if (!wrap) {
			return;
		}
		var box = document.createElement('div');
		box.className = 'notice is-dismissible honeill-mdm-said notice-' + (type || 'success');
		// Announced through WordPress's own live regions: a new element that already holds its text often isn't read out.
		if (window.wp && window.wp.a11y && window.wp.a11y.speak) {
			window.wp.a11y.speak(message, type === 'error' ? 'assertive' : 'polite');
		} else {
			box.setAttribute('role', type === 'error' ? 'alert' : 'status');
		}
		var p = document.createElement('p');
		p.textContent = message;
		box.appendChild(p);
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'notice-dismiss';
		var label = document.createElement('span');
		label.className = 'screen-reader-text';
		label.textContent = t(L.dismissNotice);
		close.appendChild(label);
		close.addEventListener('click', function () {
			box.remove();
		});
		box.appendChild(close);
		// In a low window the message can't stay in view at the top without covering what has the focus (admin.css), so
		// it goes right above that instead.
		var at = window.matchMedia('(max-height: 499px)').matches && document.activeElement ? document.activeElement.closest('.honeill-mdm-group, .honeill-mdm-bulk, .honeill-mdm-panel') : null;
		if (at && wrap.contains(at)) {
			at.parentNode.insertBefore(box, at);
			box.scrollIntoView({ block: 'nearest' });
		} else {
			wrap.insertBefore(box, wrap.querySelector('.honeill-mdm-tabs'));
		}
	}

	function post(action, data) {
		var body;
		if (data instanceof window.FormData) {
			body = data;
		} else {
			body = new window.FormData();
			Object.keys(data || {}).forEach(function (key) {
				var value = data[key];
				if (Array.isArray(value)) {
					value.forEach(function (v) {
						body.append(key + '[]', v);
					});
				} else {
					body.append(key, value);
				}
			});
		}
		body.set('action', action);
		return window.fetch(L.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (response) {
				return response.json().catch(function () {
					throw new Error(t(L.requestFailed));
				});
			})
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error(json && json.data && json.data.message ? json.data.message : t(L.requestFailed));
				}
				return json.data;
			});
	}

	// A clean-up made without loading the page again is newer than the "Last clean-up" at the top of the page, whose
	// Undo button would undo the older one.
	function forgetLastCleanup() {
		var last = document.querySelector('.honeill-mdm-undo');
		if (last) {
			last.remove();
		}
	}

	function removeGroup(section) {
		if (!section) {
			return;
		}
		var next = section.nextElementSibling;
		var found = document.querySelector('.honeill-mdm-found');
		var all = document.querySelector('.honeill-mdm-bulk .honeill-mdm-job-start button');
		section.remove();
		document.querySelectorAll('.honeill-mdm-as-loaded').forEach(function (part) {
			part.remove();
		});
		if (found) {
			var left = Math.max(0, parseInt(found.textContent, 10) - 1);
			found.textContent = left;
			// "Merge all 3 groups": only the exact groups' button has a number. One group needs no more than its own button.
			if (all && /\d/.test(all.textContent)) {
				if (left > 1) {
					all.textContent = all.textContent.replace(/\d+/, left);
				} else {
					all.closest('form').remove();
				}
			}
		}
		var target = next && next.classList.contains('honeill-mdm-group') ? next.querySelector('h2') : document.querySelector('.honeill-mdm-bulk');
		if (target) {
			target.setAttribute('tabindex', '-1');
			target.focus();
		}
	}

	/* ------------------------------------------------------------------
	 * One group: master/delete choices and the match score
	 * ---------------------------------------------------------------- */

	var BITS = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];

	function similarity(a, b) {
		if (!a || !b || a.length !== b.length) {
			return null;
		}
		var distance = 0;
		for (var i = 0; i < a.length; i++) {
			distance += BITS[parseInt(a[i], 16) ^ parseInt(b[i], 16)];
		}
		return Math.round(((64 - Math.min(64, distance)) / 64) * 100);
	}

	function modeOf(form) {
		var input = form.querySelector('input[name="mode"]');
		return input ? input.value : 'exact';
	}

	function masterCard(form) {
		var radio = form ? form.querySelector('input[name="keep_id"]:checked') : null;
		return radio ? radio.closest('.honeill-mdm-card') : null;
	}

	function syncGroup(form) {
		var master = masterCard(form);
		var masterId = master ? master.getAttribute('data-id') : null;
		var masterHash = master ? master.getAttribute('data-hash') : '';
		var mode = modeOf(form);

		form.querySelectorAll('.honeill-mdm-card').forEach(function (card) {
			var isMaster = card.getAttribute('data-id') === masterId;
			var del = card.querySelector('input[name="merge_ids[]"]');
			var match = card.querySelector('.honeill-mdm-card__match');
			var compare = card.querySelector('.honeill-mdm-compare-open');

			card.classList.toggle('is-master', isMaster);
			markCard(card, isMaster, del);
			if (compare) {
				compare.hidden = isMaster;
			}
			if (match) {
				if (isMaster) {
					match.textContent = t(L.masterText);
				} else if (mode === 'exact') {
					match.textContent = t(L.identicalText);
				} else {
					var score = similarity(card.getAttribute('data-hash'), masterHash);
					match.textContent = score === null ? '—' : format(L.similarText, score);
				}
			}
			if (!del) {
				return;
			}
			if (isMaster) {
				del.checked = false;
				disable(del);
			} else {
				del.disabled = false;
			}
		});
	}

	// In words, on the card: the master, a copy that will be merged, or one that stays as it is.
	function markCard(card, isMaster, box) {
		var role = card.querySelector('.honeill-mdm-card__role');
		var merging = !isMaster && box && box.checked;
		card.classList.toggle('is-merging', !!merging);
		if (role) {
			role.textContent = t(isMaster ? L.roleMaster : (merging ? L.roleMerge : L.roleStay));
		}
	}

	function markCards(form) {
		var master = masterCard(form);
		form.querySelectorAll('.honeill-mdm-card').forEach(function (card) {
			markCard(card, card === master, card.querySelector('input[name="merge_ids[]"]'));
		});
	}

	function countTicked(form) {
		return form.querySelectorAll('input[name="merge_ids[]"]:checked').length;
	}

	function useSuggested(form) {
		var section = form.closest('.honeill-mdm-group');
		var suggested = section ? section.getAttribute('data-suggested') : null;
		var radio = suggested ? form.querySelector('input[name="keep_id"][value="' + suggested + '"]') : null;
		if (radio) {
			radio.checked = true;
		}
		syncGroup(form);
		form.querySelectorAll('input[name="merge_ids[]"]').forEach(function (box) {
			box.checked = !box.disabled;
		});
		markCards(form);
	}

	// The totals so far go back with the next request, so the final message covers the whole merge.
	function carryTotals(body, result) {
		body.so_far_done = result.done || 0;
		body.so_far_refs = result.refs || 0;
		body.so_far_freed = result.freed || 0;
		body.so_far_skipped = result.skipped_code || '';
		return body;
	}

	// A big group is merged over several requests: the server stops after a few seconds and sends back
	// the copies it hasn't reached, which go straight back to it.
	function mergeForm(form, run) {
		var box = form.querySelector('.honeill-mdm-merge-status');
		var first = new window.FormData(form);
		if (run) {
			first.set('run', run);
		}

		function send(body) {
			return post('honeill_mdm_merge', body).then(function (data) {
				var result = data.result || {};
				if (data.remaining && data.remaining.length) {
					var next = new window.FormData(form);
					var totals = carryTotals({}, result);
					next.delete('merge_ids[]');
					data.remaining.forEach(function (id) {
						next.append('merge_ids[]', id);
					});
					next.set('continue', '1');
					if (run) {
						next.set('run', run);
					}
					Object.keys(totals).forEach(function (key) {
						next.set(key, totals[key]);
					});
					if (box) {
						box.textContent = format(L.mergingMore, data.remaining.length);
					}
					return send(next);
				}
				if (box) {
					box.textContent = '';
				}
				if (result.done > 0 || result.refs > 0) {
					forgetLastCleanup();
				}
				if (result.done > 0) {
					removeGroup(form.closest('.honeill-mdm-group'));
				}
				return data;
			});
		}

		return send(first);
	}

	function initMergeForm(form) {
		form.querySelectorAll('input[name="keep_id"]').forEach(function (radio) {
			radio.addEventListener('change', function () {
				syncGroup(form);
			});
		});

		// A ticked card cannot also be the master.
		form.querySelectorAll('input[name="merge_ids[]"]').forEach(function (box) {
			box.addEventListener('change', function () {
				markCards(form);
				if (!box.checked) {
					return;
				}
				var card = box.closest('.honeill-mdm-card');
				var radio = card ? card.querySelector('input[name="keep_id"]') : null;
				if (radio && radio.checked) {
					var others = form.querySelectorAll('input[name="keep_id"]');
					for (var i = 0; i < others.length; i++) {
						if (others[i] !== radio) {
							others[i].checked = true;
							break;
						}
					}
					syncGroup(form);
				}
			});
		});

		var selectOthers = form.querySelector('.honeill-mdm-select-others');
		if (selectOthers) {
			selectOthers.addEventListener('click', function () {
				form.querySelectorAll('input[name="merge_ids[]"]').forEach(function (box) {
					if (!box.disabled) {
						box.checked = true;
					}
				});
				markCards(form);
			});
		}

		var clear = form.querySelector('.honeill-mdm-clear');
		if (clear) {
			clear.addEventListener('click', function () {
				form.querySelectorAll('input[name="merge_ids[]"]').forEach(function (box) {
					box.checked = false;
				});
				markCards(form);
			});
		}

		// Preview: what the merge would change and move, fetched from the server and shown under the buttons.
		var previewButton = form.querySelector('.honeill-mdm-preview-open');
		var previewBox = form.querySelector('.honeill-mdm-preview');
		if (previewButton && previewBox && window.fetch && window.FormData) {
			previewButton.hidden = false;
			form.querySelectorAll('input[name="keep_id"], input[name="merge_ids[]"]').forEach(function (input) {
				input.addEventListener('change', function () {
					previewBox.hidden = true;
					previewBox.textContent = '';
				});
			});
			previewButton.addEventListener('click', function () {
				if (previewButton.getAttribute('aria-disabled') === 'true') {
					return;
				}
				if (countTicked(form) < 1) {
					ask(t(L.nothingPicked), previewButton, true);
					return;
				}
				var status = form.querySelector('.honeill-mdm-merge-status');
				if (status) {
					status.textContent = t(L.previewWait);
				}
				previewButton.setAttribute('aria-disabled', 'true');
				post('honeill_mdm_preview', new window.FormData(form))
					.then(function (data) {
						// Built and escaped on the server (render_preview() in includes/preview.php).
						previewBox.innerHTML = data.html;
						previewBox.hidden = false;
						previewBox.focus();
						speak(t(L.previewReady));
					})
					.catch(function (error) {
						notice(error.message, 'error');
					})
					.then(function () {
						previewButton.removeAttribute('aria-disabled');
						if (status) {
							status.textContent = '';
						}
					});
			});
		}

		form.addEventListener('submit', function (e) {
			if (!window.fetch || !window.FormData) {
				return; // plain form post
			}
			e.preventDefault();
			var button = form.querySelector('[type="submit"]');
			if (button) {
				disable(button);
			}
			mergeForm(form)
				.then(function (result) {
					notice(result.message, result.type);
				})
				.catch(function (error) {
					notice(error.message, 'error');
				})
				.then(function () {
					if (button && document.body.contains(button)) {
						button.disabled = false;
					}
				});
		});

		syncGroup(form);
	}

	function dismissForm(form) {
		return post('honeill_mdm_dismiss', new window.FormData(form)).then(function (result) {
			removeGroup(form.closest('.honeill-mdm-group'));
			return result;
		});
	}

	function initDismissForm(form) {
		form.addEventListener('submit', function (e) {
			if (!window.fetch || !window.FormData) {
				return;
			}
			e.preventDefault();
			dismissForm(form)
				.then(function (result) {
					notice(result.message, 'success');
				})
				.catch(function (error) {
					notice(error.message, 'error');
				});
		});
	}

	/* ------------------------------------------------------------------
	 * Bulk actions
	 * ---------------------------------------------------------------- */

	function selectedGroups() {
		return Array.prototype.slice.call(document.querySelectorAll('.honeill-mdm-group')).filter(function (section) {
			var box = section.querySelector('.honeill-mdm-bulk-select');
			return box && box.checked;
		});
	}

	// One item after another, with a Stop button beside the status line: what has been done stays done.
	function runInSequence(items, step, status, label) {
		var done = 0;
		var failed = 0;
		var freed = 0;
		var stopped = false;
		var total = items.length;
		var stop = document.createElement('button');

		stop.type = 'button';
		stop.className = 'button';
		stop.textContent = t(L.scanStop);
		stop.addEventListener('click', function () {
			stopped = true;
			disable(stop);
		});
		status.insertAdjacentElement('beforebegin', stop);

		return items.reduce(function (chain, item) {
			return chain.then(function () {
				if (stopped) {
					return null;
				}
				status.textContent = format(label, done + failed + 1, total) + (freed ? ' ' + t(L.freedSoFar).replace('%s', humanBytes(freed)) : '');
				return step(item).then(
					function (result) {
						if (result && result.result && result.result.done === 0) {
							failed++;
						} else {
							done++;
						}
						freed += result && result.result && result.result.freed ? result.result.freed : 0;
					},
					function () {
						failed++;
					}
				);
			});
		}, Promise.resolve()).then(function () {
			stop.remove();
			return { done: done, failed: failed, stopped: stopped };
		});
	}

	function initBulk(bar) {
		if (!window.fetch || !window.FormData) {
			bar.hidden = true;
			return;
		}
		var status = bar.querySelector('.honeill-mdm-bulk__status');
		var all = bar.querySelector('.honeill-mdm-bulk-all');

		all.addEventListener('change', function () {
			document.querySelectorAll('.honeill-mdm-bulk-select').forEach(function (box) {
				box.checked = all.checked;
			});
		});

		function noSelection(groups, opener) {
			if (groups.length) {
				return false;
			}
			ask(t(L.selectGroups), opener, true);
			return true;
		}

		var merge = bar.querySelector('.honeill-mdm-bulk-merge');
		if (merge) {
			merge.addEventListener('click', function () {
				var groups = selectedGroups();
				if (noSelection(groups, merge)) {
					return;
				}
				ask(format(L.deleteMode === 'repoint' ? L.confirmBulkRepoint : L.confirmBulkMerge, groups.length, L.quarantineDays), merge).then(function (yes) {
					if (yes) {
						go();
					}
				});

				function go() {
					disable(merge);
					var run = newRun();
					runInSequence(groups, function (section) {
						var form = section.querySelector('.honeill-mdm-merge-form');
						useSuggested(form);
						return mergeForm(form, run);
					}, status, L.mergingGroup).then(function (totals) {
						merge.disabled = false;
						status.textContent = '';
						notice(format(L.bulkMerged, totals.done, totals.failed), totals.failed ? 'warning' : 'success');
					});
				}
			});
		}

		var dismiss = bar.querySelector('.honeill-mdm-bulk-dismiss');
		dismiss.addEventListener('click', function () {
			var groups = selectedGroups();
			if (noSelection(groups, dismiss)) {
				return;
			}
			ask(format(L.confirmBulkDismiss, groups.length), dismiss).then(function (yes) {
				if (yes) {
					go();
				}
			});

			function go() {
				disable(dismiss);
				runInSequence(groups, function (section) {
					return dismissForm(section.querySelector('.honeill-mdm-dismiss-form'));
				}, status, L.keepingGroup).then(function (totals) {
					dismiss.disabled = false;
					status.textContent = '';
					notice(format(L.bulkKept, totals.done, totals.failed), totals.failed ? 'warning' : 'success');
				});
			}
		});
	}

	/* ------------------------------------------------------------------
	 * Compare dialog
	 * ---------------------------------------------------------------- */

	function initCompare() {
		var dialog = document.querySelector('.honeill-mdm-compare');
		if (!dialog) {
			return;
		}
		if (typeof dialog.showModal !== 'function') {
			document.querySelectorAll('.honeill-mdm-compare-open').forEach(function (button) {
				button.remove();
			});
			return;
		}

		var stage = dialog.querySelector('.honeill-mdm-compare__stage');
		var fade = dialog.querySelector('.honeill-mdm-compare__fade');
		var range = fade.querySelector('input');
		var masterImg = dialog.querySelector('.honeill-mdm-compare__master');
		var copyImg = dialog.querySelector('.honeill-mdm-compare__copy');
		var opener = null;

		function setView(view) {
			stage.setAttribute('data-view', view);
			fade.hidden = view !== 'overlay';
			dialog.querySelectorAll('button[data-view]').forEach(function (button) {
				button.setAttribute('aria-pressed', button.getAttribute('data-view') === view ? 'true' : 'false');
			});
			copyImg.style.opacity = view === 'overlay' ? String(range.value / 100) : '';
		}

		document.addEventListener('click', function (e) {
			var button = e.target.closest ? e.target.closest('.honeill-mdm-compare-open') : null;
			if (!button) {
				return;
			}
			var card = button.closest('.honeill-mdm-card');
			var master = masterCard(button.closest('form'));
			if (!card || !master) {
				return;
			}
			opener = button;
			masterImg.src = master.getAttribute('data-large');
			masterImg.alt = t(L.masterText);
			dialog.querySelector('.honeill-mdm-compare__master-info').textContent = master.getAttribute('data-info');
			copyImg.src = card.getAttribute('data-large');
			copyImg.alt = t(L.copyText);
			dialog.querySelector('.honeill-mdm-compare__copy-info').textContent = card.getAttribute('data-info');
			setView('side');
			dialog.showModal();
		});

		dialog.querySelectorAll('button[data-view]').forEach(function (button) {
			button.addEventListener('click', function () {
				setView(button.getAttribute('data-view'));
			});
		});
		range.addEventListener('input', function () {
			copyImg.style.opacity = String(range.value / 100);
		});
		dialog.querySelector('.honeill-mdm-compare__close').addEventListener('click', function () {
			dialog.close();
		});
		dialog.addEventListener('close', function () {
			if (opener) {
				opener.focus();
			}
		});
	}

	// What assets/admin-runs.js shares with this file.
	window.honeillMdmUi = { L: L, t: t, format: format, newRun: newRun, speak: speak, ask: ask, disable: disable, notice: notice, post: post, humanBytes: humanBytes, forgetLastCleanup: forgetLastCleanup, removeGroup: removeGroup };

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.honeill-mdm-merge-form').forEach(initMergeForm);
		document.querySelectorAll('.honeill-mdm-dismiss-form').forEach(initDismissForm);
		document.querySelectorAll('.honeill-mdm-bulk:not(.honeill-mdm-thumbs-bulk)').forEach(initBulk);
		initCompare();
		document.querySelectorAll('.honeill-mdm-log-all').forEach(function (all) {
			all.addEventListener('change', function () {
				document.querySelectorAll('input[name="entries[]"]').forEach(function (box) {
					box.checked = all.checked;
				});
			});
		});
	});
})();
