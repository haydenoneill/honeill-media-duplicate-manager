/* Media Duplicate Manager — admin interactions */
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
		box.className = 'notice is-dismissible notice-' + (type || 'success');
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
		wrap.insertBefore(box, wrap.querySelector('.honeill-mdm-tabs'));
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

	function removeGroup(section) {
		if (!section) {
			return;
		}
		var next = section.nextElementSibling;
		section.remove();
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
			});
		}

		var clear = form.querySelector('.honeill-mdm-clear');
		if (clear) {
			clear.addEventListener('click', function () {
				form.querySelectorAll('input[name="merge_ids[]"]').forEach(function (box) {
					box.checked = false;
				});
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
					window.alert(t(L.nothingPicked));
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
			var n = countTicked(form);
			if (n < 1) {
				e.preventDefault();
				window.alert(t(L.nothingPicked));
				return;
			}
			var msg = L.deleteMode === 'repoint' ? format(L.confirmRepoint, n) : format(L.confirmDelete, n, L.quarantineDays);
			if (!window.confirm(msg)) {
				e.preventDefault();
				return;
			}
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
			if (!window.confirm(t(L.confirmDismiss))) {
				e.preventDefault();
				return;
			}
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

	function runInSequence(items, step, status, label) {
		var done = 0;
		var failed = 0;
		var total = items.length;
		return items.reduce(function (chain, item) {
			return chain.then(function () {
				status.textContent = format(label, done + failed + 1, total);
				return step(item).then(
					function (result) {
						if (result && result.result && result.result.done === 0) {
							failed++;
						} else {
							done++;
						}
					},
					function () {
						failed++;
					}
				);
			});
		}, Promise.resolve()).then(function () {
			return { done: done, failed: failed };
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

		function noSelection(groups) {
			if (groups.length) {
				return false;
			}
			window.alert(t(L.selectGroups));
			return true;
		}

		var merge = bar.querySelector('.honeill-mdm-bulk-merge');
		if (merge) {
			merge.addEventListener('click', function () {
				var groups = selectedGroups();
				if (noSelection(groups) || !window.confirm(format(L.deleteMode === 'repoint' ? L.confirmBulkRepoint : L.confirmBulkMerge, groups.length, L.quarantineDays))) {
					return;
				}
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
			});
		}

		var dismiss = bar.querySelector('.honeill-mdm-bulk-dismiss');
		dismiss.addEventListener('click', function () {
			var groups = selectedGroups();
			if (noSelection(groups) || !window.confirm(format(L.confirmBulkDismiss, groups.length))) {
				return;
			}
			disable(dismiss);
			runInSequence(groups, function (section) {
				return dismissForm(section.querySelector('.honeill-mdm-dismiss-form'));
			}, status, L.keepingGroup).then(function (totals) {
				dismiss.disabled = false;
				status.textContent = '';
				notice(format(L.bulkKept, totals.done, totals.failed), totals.failed ? 'warning' : 'success');
			});
		});

		var mergeAll = bar.querySelector('.honeill-mdm-merge-all');
		if (mergeAll) {
			mergeAll.addEventListener('click', function () {
				if (!window.confirm(L.deleteMode === 'repoint' ? t(L.confirmMergeAllRepoint) : format(L.confirmMergeAll, L.quarantineDays))) {
					return;
				}
				disable(mergeAll);
				var run = newRun();
				var handled = [];
				var merged = 0;
				var incomplete = 0;
				var resume = null;

				function next() {
					var body = { _wpnonce: bar.getAttribute('data-merge-all-nonce'), skip: handled, run: run };
					if (resume) {
						body.resume_keep = resume.keep;
						body.resume_ids = resume.ids;
						body.resume_signature = resume.signature;
						carryTotals(body, resume.result);
					}
					return post('honeill_mdm_merge_all', body).then(function (data) {
						if (data.finished) {
							return null;
						}
						if (data.resume) {
							resume = data.resume;
							resume.result = data.result || {};
							status.textContent = format(L.mergeAllProgress, handled.length, data.remaining);
							return next();
						}
						resume = null;
						handled.push(data.signature);
						merged += data.result ? data.result.done : 0;
						if (data.type !== 'success') {
							incomplete++;
						}
						document.querySelectorAll('.honeill-mdm-group').forEach(function (section) {
							if (section.getAttribute('data-signature') === data.signature && data.result && data.result.done > 0) {
								section.remove();
							}
						});
						status.textContent = format(L.mergeAllProgress, handled.length, data.remaining);
						return next();
					});
				}

				next()
					.then(function () {
						status.textContent = format(L.mergeAllDone, merged, incomplete);
						window.setTimeout(function () {
							window.location.reload();
						}, 2000);
					})
					.catch(function (error) {
						mergeAll.disabled = false;
						notice(error.message, 'error');
					});
			});
		}
	}

	/* ------------------------------------------------------------------
	 * Imported thumbnails
	 * ---------------------------------------------------------------- */

	// Family actions: sent in the background; the family disappears once its records are gone.
	function initAjaxForm(form) {
		form.addEventListener('submit', function (e) {
			if (form.hasAttribute('data-confirm') && !window.confirm(form.getAttribute('data-confirm'))) {
				e.preventDefault();
				return;
			}
			if (!window.fetch || !window.FormData) {
				return;
			}
			e.preventDefault();
			var button = form.querySelector('[type="submit"]');
			if (button) {
				disable(button);
			}
			var send = function () {
				return post(form.getAttribute('data-ajax-action'), new window.FormData(form)).then(function (result) {
					// A big family is done over several requests.
					return result.more ? send() : result;
				});
			};
			send()
				.then(function (result) {
					notice(result.message, result.type);
					var section = form.closest('.honeill-mdm-group');
					if (result.remove) {
						removeGroup(section);
					} else if (form.querySelector('input[name="task"][value="regenerate"]')) {
						var warning = section ? section.querySelector('.honeill-mdm-card__warning') : null;
						if (warning) {
							warning.remove();
						}
						form.remove();
					}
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
	}

	function initThumbsBulk(bar) {
		if (!window.fetch || !window.FormData) {
			bar.hidden = true;
			return;
		}
		var status = bar.querySelector('.honeill-mdm-bulk__status');
		bar.querySelectorAll('.honeill-mdm-thumbs-all').forEach(function (button) {
			button.addEventListener('click', function () {
				var task = button.getAttribute('data-task');
				var confirmText = { regenerate: L.confirmThumbsRegenerate, keep: L.confirmThumbsKeep, del: L.confirmThumbsDelete };
				if (!window.confirm(t(confirmText[task === 'delete' ? 'del' : task]))) {
					return;
				}
				bar.querySelectorAll('button').forEach(function (b) {
					disable(b);
				});
				var handled = [];
				var run = newRun();

				function next() {
					return post('honeill_mdm_thumbnails_next', { _wpnonce: bar.getAttribute('data-nonce'), task: task, skip: handled, run: run }).then(function (data) {
						if (data.finished) {
							return null;
						}
						if (!data.more) {
							handled.push(data.parent);
						}
						if (data.remove) {
							document.querySelectorAll('.honeill-mdm-family').forEach(function (section) {
								if (section.getAttribute('data-parent') === data.parent) {
									section.remove();
								}
							});
						}
						status.textContent = format(L.thumbsProgress, handled.length, data.remaining);
						return next();
					});
				}

				next()
					.then(function () {
						status.textContent = format(L.thumbsDone, handled.length);
						window.setTimeout(function () {
							window.location.reload();
						}, 2000);
					})
					.catch(function (error) {
						bar.querySelectorAll('button').forEach(function (b) {
							b.disabled = false;
						});
						notice(error.message, 'error');
					});
			});
		});
	}

	/* ------------------------------------------------------------------
	 * Unused media
	 * ---------------------------------------------------------------- */

	function initUnused(form) {
		var all = form.querySelector('.honeill-mdm-unused-all');
		if (all) {
			all.addEventListener('change', function () {
				form.querySelectorAll('input[name="ids[]"]').forEach(function (box) {
					box.checked = all.checked;
				});
			});
		}
		form.addEventListener('submit', function (e) {
			var n = form.querySelectorAll('input[name="ids[]"]:checked').length;
			if (n < 1) {
				e.preventDefault();
				window.alert(t(L.selectUnused));
				return;
			}
			if (!window.confirm(format(L.confirmUnused, n, L.quarantineDays))) {
				e.preventDefault();
				return;
			}
			if (!window.fetch || !window.FormData) {
				return;
			}
			e.preventDefault();
			var button = form.querySelector('[type="submit"]');
			disable(button);
			post('honeill_mdm_delete_unused', new window.FormData(form))
				.then(function (result) {
					(result.deleted || []).forEach(function (id) {
						var row = form.querySelector('tr[data-id="' + parseInt(id, 10) + '"]');
						if (row) {
							row.remove();
						}
					});
					notice(result.message, result.type);
				})
				.catch(function (error) {
					notice(error.message, 'error');
				})
				.then(function () {
					button.disabled = false;
					if (all) {
						all.checked = false;
					}
				});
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

	/* ------------------------------------------------------------------
	 * Everything else
	 * ---------------------------------------------------------------- */

	function initAutoScan() {
		var form = document.querySelector('form[data-honeill-mdm-autosubmit="1"]');
		if (!form) {
			return;
		}
		var all = form.querySelector('[type="submit"][name="scan_all"]');
		if (window.fetch && all) {
			// Arrived from "Start again": run the scan in the background straight away. The flag and
			// the notice leave the address, so reloading the page doesn't start it a second time.
			var url = new URL(window.location.href);
			url.searchParams.delete('honeill_mdm_auto');
			url.searchParams.delete('honeill_mdm_notice');
			window.history.replaceState(null, '', url.toString());
			runBackgroundScan(form, all);
			return;
		}
		// Without fetch: continue the "Scan all remaining" loop after the page reloads.
		window.setTimeout(function () {
			if (typeof form.requestSubmit === 'function') {
				form.requestSubmit();
			} else {
				form.submit();
			}
		}, 500);
	}

	function initConfirmForms() {
		document.querySelectorAll('form[data-confirm]:not(.honeill-mdm-ajax-form):not(.honeill-mdm-step-form)').forEach(function (form) {
			form.addEventListener('submit', function (e) {
				if (!window.confirm(form.getAttribute('data-confirm'))) {
					e.preventDefault();
				}
			});
		});
	}

	// A job the server does in short steps (undo a run, empty the quarantine, clean up the disk): the
	// form is sent again and again until nothing is left, then the page reloads to show the result.
	// Without fetch the form posts normally and does one step each time its button is pressed.
	function initStepForms() {
		document.querySelectorAll('.honeill-mdm-step-form').forEach(function (form) {
			form.addEventListener('submit', function (e) {
				if (form.hasAttribute('data-confirm') && !window.confirm(form.getAttribute('data-confirm'))) {
					e.preventDefault();
					return;
				}
				if (!window.fetch || !window.FormData) {
					return;
				}
				e.preventDefault();
				var status = form.querySelector('.honeill-mdm-scan-status');
				var button = form.querySelector('[type="submit"]');
				var body = new window.FormData(form);
				var done = 0;
				if (button) {
					disable(button);
				}
				form.setAttribute('aria-busy', 'true');
				if (status) {
					status.textContent = t(L.stepWorking);
				}

				function step() {
					return post(form.getAttribute('data-ajax-action'), body).then(function (data) {
						done += data.count || 0;
						if (data.left > 0 && !data.stalled) {
							if (status) {
								status.textContent = format(L.stepProgress, done, data.left);
							}
							return step();
						}
						return data;
					});
				}

				step()
					.then(function (data) {
						form.removeAttribute('aria-busy');
						if (data.type && data.type !== 'success') {
							notice(data.message, data.type);
						}
						if (status) {
							status.textContent = (data.message ? data.message + ' ' : '') + t(L.stepDone);
						}
						window.setTimeout(function () {
							window.location.reload();
						}, data.type && data.type !== 'success' ? 6000 : 1500);
					})
					.catch(function (error) {
						form.removeAttribute('aria-busy');
						if (button) {
							button.disabled = false;
						}
						if (status) {
							status.textContent = '';
						}
						notice(error.message, 'error');
					});
			});
		});
	}

	// "Scan all" without reloading the page: time-boxed slices over admin-ajax, the progress bar and
	// count updated in place, and one reload at the end to show the results. Without fetch, the
	// button submits the form as before.
	function initBackgroundScans() {
		if (!window.fetch) {
			return;
		}
		document.querySelectorAll('form[data-honeill-mdm-scan]').forEach(function (form) {
			var all = form.querySelector('[type="submit"][name="scan_all"]');
			if (!all) {
				return;
			}
			all.addEventListener('click', function (e) {
				e.preventDefault();
				runBackgroundScan(form, all);
			});
		});
	}

	function runBackgroundScan(form, all) {
		var status = form.querySelector('.honeill-mdm-scan-status');
		var count = form.querySelector('.honeill-mdm-scan-count');
		var bar = form.querySelector('.honeill-mdm-progress span');
		var left = form.querySelector('.honeill-mdm-scan-remaining');
		var nonce = form.querySelector('[name="_wpnonce"]');
		var buttons = form.querySelectorAll('[type="submit"]');
		var stopped = false;
		var stop = document.createElement('button');

		stop.type = 'button';
		stop.className = 'button';
		stop.textContent = t(L.scanStop);
		stop.addEventListener('click', function () {
			stopped = true;
			disable(stop);
		});
		all.insertAdjacentElement('afterend', stop);
		buttons.forEach(function (b) {
			disable(b);
		});
		form.setAttribute('aria-busy', 'true');
		if (status) {
			status.textContent = t(L.scanRunning);
		}

		function finish(message) {
			if (status) {
				status.textContent = message;
			}
			buttons.forEach(function (b) {
				b.disabled = false;
			});
			stop.remove();
			form.removeAttribute('aria-busy');
		}

		function step() {
			post('honeill_mdm_scan_step', { scan: form.getAttribute('data-honeill-mdm-scan'), _wpnonce: nonce ? nonce.value : '' })
				.then(function (d) {
					if (bar) {
						bar.style.width = (d.total ? Math.floor((d.done / d.total) * 100) : 100) + '%';
					}
					if (count && count.getAttribute('data-label')) {
						count.textContent = count.getAttribute('data-label').replace('%1$s', d.done.toLocaleString()).replace('%2$s', d.total.toLocaleString());
					}
					if (left && left.getAttribute('data-label')) {
						left.textContent = left.getAttribute('data-label').replace('%s', d.remaining.toLocaleString());
					}
					if (d.remaining <= 0) {
						if (status) {
							status.textContent = t(L.scanDone);
						}
						var url = new URL(window.location.href);
						url.searchParams.delete('honeill_mdm_auto');
						url.searchParams.set('honeill_mdm_notice', 'scan_complete');
						window.location.href = url.toString();
						return;
					}
					if (stopped) {
						finish(t(L.scanStopped));
						return;
					}
					step();
				})
				.catch(function (err) {
					finish(err.message);
				});
		}

		step();
	}

	function initCopyButtons() {
		document.querySelectorAll('[data-honeill-mdm-copy]').forEach(function (button) {
			button.addEventListener('click', function () {
				var field = document.getElementById(button.getAttribute('data-honeill-mdm-copy'));
				var status = button.parentNode.querySelector('.honeill-mdm-copied');
				var fallback = function () {
					field.select();
					document.execCommand('copy');
					if (status) {
						status.textContent = L.copied;
					}
				};
				if (navigator.clipboard) {
					navigator.clipboard.writeText(field.value).then(function () {
						if (status) {
							status.textContent = L.copied;
						}
					}, fallback);
				} else {
					fallback();
				}
			});
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.honeill-mdm-merge-form').forEach(initMergeForm);
		document.querySelectorAll('.honeill-mdm-dismiss-form').forEach(initDismissForm);
		document.querySelectorAll('.honeill-mdm-bulk:not(.honeill-mdm-thumbs-bulk)').forEach(initBulk);
		document.querySelectorAll('.honeill-mdm-thumbs-bulk').forEach(initThumbsBulk);
		document.querySelectorAll('.honeill-mdm-ajax-form').forEach(initAjaxForm);
		document.querySelectorAll('.honeill-mdm-unused-form').forEach(initUnused);
		initCompare();
		initConfirmForms();
		initStepForms();
		initCopyButtons();
		initBackgroundScans();
		initAutoScan();
	});
})();
