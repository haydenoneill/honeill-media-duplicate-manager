/* Media Duplicate Manager — admin interactions: scans, background runs, step-by-step jobs, imported thumbnails and unused media */
(function () {
	'use strict';

	var U = window.honeillMdmUi;
	if (!U) {
		return;
	}
	var L = U.L;
	var t = U.t;
	var format = U.format;
	var newRun = U.newRun;
	var ask = U.ask;
	var disable = U.disable;
	var notice = U.notice;
	var post = U.post;
	var removeGroup = U.removeGroup;

	/* ------------------------------------------------------------------
	 * Imported thumbnails
	 * ---------------------------------------------------------------- */

	// Family actions: sent in the background; the family disappears once its records are gone.
	function initAjaxForm(form) {
		form.addEventListener('submit', function (e) {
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
				ask(t(confirmText[task === 'delete' ? 'del' : task]), button).then(function (yes) {
					if (yes) {
						go();
					}
				});

				function go() {
					bar.querySelectorAll('button').forEach(function (b) {
						disable(b);
					});
					var handled = [];
					var run = newRun();
					var stopped = false;
					var stop = document.createElement('button');

					stop.type = 'button';
					stop.className = 'button';
					stop.textContent = t(L.scanStop);
					stop.addEventListener('click', function () {
						stopped = true;
						disable(stop);
					});
					status.insertAdjacentElement('beforebegin', stop);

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
							return stopped ? null : next();
						});
					}

					next()
						.then(function () {
							stop.remove();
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
				}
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

	// A job the server does in short steps (undo a run, empty the quarantine, clean up the disk): the
	// form is sent again and again until nothing is left, then the page reloads to show the result.
	// Without fetch the form posts normally and does one step each time its button is pressed.
	function initStepForms() {
		document.querySelectorAll('.honeill-mdm-step-form').forEach(function (form) {
			form.addEventListener('submit', function (e) {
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

	// The background run: its buttons work without reloading, and while it is running the status check
	// itself does a step, so an open tab keeps it moving. When it finishes, the page reloads to show the results.
	function initJob() {
		var form = document.querySelector('form.honeill-mdm-job');
		if (!form || !window.fetch || !window.FormData) {
			return;
		}
		var text = form.querySelector('.honeill-mdm-job__text');
		var bar = form.querySelector('.honeill-mdm-progress span');
		var nonce = form.querySelector('[name="_wpnonce"]');
		var timer = null;
		var watching = form.getAttribute('data-state') === 'running';

		function show(view) {
			form.setAttribute('data-state', view.state);
			text.textContent = view.text;
			if (bar && view.percent !== null) {
				bar.style.width = view.percent + '%';
			}
			form.querySelectorAll('button[name="do"]').forEach(function (button) {
				button.hidden = view.can.indexOf(button.value) === -1;
				button.disabled = false;
			});
		}

		function call(what) {
			return post('honeill_mdm_job', { do: what, _wpnonce: nonce ? nonce.value : '' }).then(function (data) {
				if (!data.job) {
					form.remove();
					return;
				}
				show(data.job);
				if (data.job.state === 'running') {
					watching = true;
					timer = window.setTimeout(check, data.job.ran ? 300 : 4000);
				} else if (watching && (data.job.state === 'done' || data.job.state === 'stalled')) {
					window.location.reload();
				}
			});
		}

		function check() {
			call('status').catch(function () {
				timer = window.setTimeout(check, 8000);
			});
		}

		form.addEventListener('submit', function (e) {
			var button = e.submitter;
			if (!button || button.name !== 'do') {
				return;
			}
			e.preventDefault();
			window.clearTimeout(timer);
			disable(button);
			if (button.value === 'cancel') {
				text.textContent = L.cancelling;
			}
			call(button.value).catch(function (error) {
				button.disabled = false;
				notice(error.message, 'error');
			});
		});

		if (watching) {
			check();
		}
	}

	// "How it works" stays closed once closed (and open once opened again), for each person.
	function initHow() {
		var panel = document.querySelector('details.honeill-mdm-how');
		if (!panel || !window.fetch || !window.FormData) {
			return;
		}
		panel.addEventListener('toggle', function () {
			post('honeill_mdm_how', { closed: panel.open ? 0 : 1, _wpnonce: panel.getAttribute('data-nonce') }).catch(function () {});
		});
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
		document.querySelectorAll('.honeill-mdm-thumbs-bulk').forEach(initThumbsBulk);
		document.querySelectorAll('.honeill-mdm-ajax-form').forEach(initAjaxForm);
		document.querySelectorAll('.honeill-mdm-unused-form').forEach(initUnused);
		initStepForms();
		initCopyButtons();
		initJob();
		initHow();
		initBackgroundScans();
		initAutoScan();
	});
})();
