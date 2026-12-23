/* global kivun */
/* Kivun Center — front-end behaviour (vanilla JS, no dependencies). */
(function () {
	'use strict';

	var filterTimeout;

	// ── Helpers ──────────────────────────────────────────────────────────────────

	// A nonce minted now. The one written into the page is as old as the
	// page, and the public pages are served from a cache for days while a
	// nonce lives a day — so a page cached long enough carries one that is
	// already dead. Asked for over POST, which no page cache keeps.
	function freshNonce() {
		return fetch(kivun.ajax_url, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({ action: 'kivun_fresh_nonce' })
		}).then(function (r) {
			return r.json();
		}).then(function (res) {
			if (!res || !res.success || !res.data || !res.data.nonce) {
				throw new Error(kivun.i18n.session_expired);
			}
			kivun.nonce = res.data.nonce;
			return kivun.nonce;
		}, function () {
			throw new Error(kivun.i18n.session_expired);
		});
	}

	function post(body, renewed) {
		return fetch(kivun.ajax_url, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		}).then(function (r) {
			return r.text().then(function (text) {
				var trimmed = (text || '').trim();

				// Refused for its nonce: sent again once, with a fresh one.
				// Every handler checks the nonce before it does anything, so
				// the first send saved nothing and the second is the only one.
				// The visitor sees a form that worked, where before they saw
				// "פג תוקף החיבור" on any page cached more than a day.
				if (trimmed === '-1' && !renewed && body && typeof body.has === 'function' && body.has('nonce')) {
					return freshNonce().then(function (nonce) {
						body.set('nonce', nonce);
						if (body.has('_nonce')) { body.set('_nonce', nonce); }
						return post(body, true);
					});
				}

				// admin-ajax answers a rejected nonce with a bare "-1" and a
				// denied capability with "0". Both are valid JSON, so parsing
				// them succeeds and the caller sees a response with no success
				// flag and no message — every cause reduced to "try again".
				if (trimmed === '-1' || trimmed === '0') {
					throw new Error(kivun.i18n.session_expired);
				}

				try {
					return JSON.parse(trimmed);
				} catch (err) {
					// Anything else non-JSON is the server failing before it got
					// to answer. Say so, with the status, rather than pretending
					// it is the same as a validation error.
					throw new Error(
						r.ok
							? kivun.i18n.bad_response
							: kivun.i18n.server_error.replace('%d', r.status)
					);
				}
			});
		});
	}

	// The message from post() when it knows what went wrong, else the generic.
	function failure(e) {
		return (e && e.message) ? e.message : kivun.i18n.error_generic;
	}

	function params(obj) {
		return new URLSearchParams(obj);
	}

	function formParams(form, extra) {
		var data = new URLSearchParams(new FormData(form));
		if (extra) {
			Object.keys(extra).forEach(function (k) { data.append(k, extra[k]); });
		}
		return data;
	}

	function showError(err, message) {
		if (err) {
			err.textContent = message;
			err.style.display = 'block';
		}
	}

	function replaceWithSuccess(node, message, ownDialog) {
		var p = document.createElement('p');
		p.className = 'kivun-success';
		p.setAttribute('role', 'status');
		p.textContent = message;
		node.parentNode.replaceChild(p, node);

		// The inline line stays as the record of what happened, and the dialog
		// carries the same news to someone who is not looking at that spot.
		// A form that brings its own dialog is left alone: an application
		// answers with the coordinator's name in it, and stacking the generic
		// thank-you on top of that is two windows saying one thing.
		if (!ownDialog) { showThankYou(); }
	}

	// ── Thank-you dialog ─────────────────────────────────────────────────────────
	var thankYouReturn;

	function showThankYou() {
		var modal = document.querySelector('.kivun-ty');
		if (!modal || !modal.hidden) { return; }

		thankYouReturn = document.activeElement;
		modal.hidden = false;
		document.body.classList.add('kivun-ty-open');

		var dialog = modal.querySelector('.kivun-ty__dialog');
		if (dialog) { dialog.focus(); }
	}

	function hideThankYou() {
		var modal = document.querySelector('.kivun-ty');
		if (!modal || modal.hidden) { return; }

		modal.hidden = true;
		document.body.classList.remove('kivun-ty-open');

		// Send focus back where it was, so a keyboard or screen-reader user is
		// not dropped at the top of the document.
		if (thankYouReturn && document.contains(thankYouReturn)) { thankYouReturn.focus(); }
	}

	document.addEventListener('click', function (e) {
		if (e.target.closest('[data-ty-close]')) { hideThankYou(); }
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') { hideThankYou(); }
	});

	// ── Job application: the confirmation, on screen ─────────────────────────────
	// The wording arrives from the server — the same lines the letter is built
	// from — so the two cannot drift apart. Written as text, never as markup.
	var applyReturnFocus = null;

	function closeApplySuccess() {
		var box = document.querySelector('.kivun-apply-done');
		if (!box) { return; }
		box.parentNode.removeChild(box);
		document.body.classList.remove('kivun-ty-open');
		if (applyReturnFocus && document.contains(applyReturnFocus)) { applyReturnFocus.focus(); }
	}

	function showApplySuccess(data) {
		if (!data || !data.lines || !data.lines.length) { return; }
		closeApplySuccess();
		applyReturnFocus = document.activeElement;

		var box = document.createElement('div');
		box.className = 'kivun-apply-done';
		box.setAttribute('role', 'dialog');
		box.setAttribute('aria-modal', 'true');

		var dialog = document.createElement('div');
		dialog.className = 'kivun-apply-done__dialog';
		dialog.tabIndex = -1;

		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'kivun-apply-done__close';
		close.setAttribute('aria-label', 'סגירה');
		close.textContent = '×';
		dialog.appendChild(close);

		var mark = document.createElement('div');
		mark.className = 'kivun-apply-done__mark';
		mark.setAttribute('aria-hidden', 'true');
		mark.textContent = '✓';
		dialog.appendChild(mark);

		if (data.title) {
			var h = document.createElement('h3');
			h.className = 'kivun-apply-done__title';
			h.textContent = data.title;
			dialog.appendChild(h);
			box.setAttribute('aria-label', data.title);
		}

		data.lines.forEach(function (line, i) {
			var p = document.createElement('p');
			// The sign-off is several lines in one paragraph, and is the last.
			p.className = 'kivun-apply-done__line' + (i === data.lines.length - 1 ? ' is-signoff' : '');
			p.textContent = line;
			dialog.appendChild(p);
		});

		box.appendChild(dialog);
		document.body.appendChild(box);
		document.body.classList.add('kivun-ty-open');
		dialog.focus();
	}

	document.addEventListener('click', function (e) {
		// The backdrop closes it; a click inside the dialog must not.
		if (e.target.closest('.kivun-apply-done__close') || e.target.classList.contains('kivun-apply-done')) {
			closeApplySuccess();
		}
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') { closeApplySuccess(); }
	});

	// ── Job application: the address is only asked of those it applies to ────────
	document.addEventListener('change', function (e) {
		var opt = e.target.closest('input[name="local_resident"]');
		if (!opt) { return; }

		var form = opt.closest('.kivun-apply-form');
		var row = form && form.querySelector('.kivun-apply-address');
		if (!row) { return; }

		var outside = opt.value === 'no';
		row.hidden = !outside;

		var field = row.querySelector('select, input');
		if (!field) { return; }
		if (outside) { field.focus(); return; }
		// Answering "yes" after choosing a city would otherwise submit one the
		// candidate can no longer see — and the box "אחר" opened with it.
		field.value = '';
		if (field.matches('select[data-kivun-city]')) { cityOther(field, false); }
	});

	// ── City: "אחר" opens a box for a city that is not on the list ───────────────
	//
	// The box is disabled while hidden, so a city typed there and then given up
	// for one on the list is not posted alongside it. The word that opens it is
	// read from the list itself rather than written here a second time.
	function cityOther(select, focus) {
		var box = select.parentNode && select.parentNode.querySelector('.kivun-city-other');
		if (!box) { return; }
		var open = select.value !== '' && select.value === select.getAttribute('data-kivun-city');
		box.hidden = !open;
		box.disabled = !open;
		if (!open) { box.value = ''; }
		if (open && focus) { box.focus(); }
	}

	document.addEventListener('change', function (e) {
		var select = e.target.closest && e.target.closest('select[data-kivun-city]');
		if (select) { cityOther(select, true); }
	});

	// ── Leads filter: "אחר" opens the towns filed under it ──────────────────────
	//
	// The towns themselves come from the server, every one a lead wrote that is
	// not on the list. Unticking "אחר" closes the list and clears what was
	// chosen in it: towns left chosen out of sight would go on narrowing the
	// table, and nothing on screen would say why.
	document.addEventListener('change', function (e) {
		var city = e.target;
		if (!city.matches || !city.matches('select[data-city-other-value]')) { return; }

		var form = city.closest('form');
		var box = form && form.querySelector('[data-city-other]');
		if (!box) { return; }

		var other = city.getAttribute('data-city-other-value');
		var on = [].some.call(city.options, function (o) { return o.selected && o.value === other; });
		box.hidden = !on;

		if (!on) {
			var towns = box.querySelector('select');
			if (towns && [].some.call(towns.options, function (o) { return o.selected; })) {
				[].forEach.call(towns.options, function (o) { o.selected = false; });
				towns.dispatchEvent(new Event('change', { bubbles: true }));
			}
		}
	});

	// A browser that refills the form on going back or reloading sets the
	// list's value without a change event, which would leave "אחר" chosen
	// with nowhere to type. pageshow comes after that refill, on every load.
	window.addEventListener('pageshow', function () {
		document.querySelectorAll('select[data-kivun-city]').forEach(function (select) {
			cityOther(select, false);
		});
	});

	// ── Job board filters ────────────────────────────────────────────────────────
	function val(id) {
		var el = document.getElementById(id);
		return el ? el.value : '';
	}

	// A page beyond the first is added to what is on screen; page one replaces
	// it. Filtering always starts again from the first page — appending page
	// two of a different filter to page one of the old one would be nonsense.
	function loadJobs(paged, append) {
		var board = document.querySelector('.kivun-jobs-board');
		if (!board) { return; }

		var wrap = board.closest('.kivun-jobs-wrap');
		var more = wrap ? wrap.querySelector('.kivun-jobs-more') : null;
		var btn = more ? more.querySelector('.kivun-jobs-more__btn') : null;

		board.classList.add('kivun-loading');
		if (btn) { btn.disabled = true; }

		post(params({
			action: 'kivun_filter_jobs',
			nonce: kivun.nonce,
			scope: val('kivun-filter-scope'),
			region: val('kivun-filter-region'),
			field: val('kivun-filter-field'),
			search: val('kivun-filter-search'),
			per_page: wrap ? (wrap.dataset.perPage || 10) : 10,
			paged: paged || 1
		})).then(function (res) {
			board.classList.remove('kivun-loading');
			if (btn) { btn.disabled = false; }
			if (!res.success) { return; }

			if (append) {
				board.insertAdjacentHTML('beforeend', res.data.html);
			} else {
				board.innerHTML = res.data.html;
			}

			var count = document.querySelector('.kivun-jobs-count');
			if (count) { count.textContent = res.data.count; }

			if (btn && more) {
				btn.dataset.paged = String(res.data.paged);
				btn.dataset.max = String(res.data.max_pages);
				more.hidden = res.data.paged >= res.data.max_pages;
			}
		}).catch(function () {
			board.classList.remove('kivun-loading');
			if (btn) { btn.disabled = false; }
		});
	}

	document.addEventListener('click', function (e) {
		var more = e.target.closest('.kivun-jobs-more__btn');
		if (!more) { return; }
		loadJobs(parseInt(more.dataset.paged, 10) + 1, true);
	});

	document.addEventListener('change', function (e) {
		if (e.target.closest('#kivun-filter-scope, #kivun-filter-region, #kivun-filter-field')) {
			loadJobs();
		}
	});

	document.addEventListener('input', function (e) {
		if (e.target.closest('#kivun-filter-search')) {
			clearTimeout(filterTimeout);
			filterTimeout = setTimeout(loadJobs, 400);
		}
	});

	// Toggle between "search by categories" and "free search" modes.
	document.addEventListener('click', function (e) {
		var tab = e.target.closest('.kivun-filtertab');
		if (!tab) { return; }

		var wrap = tab.closest('.kivun-jobs-filters');
		var mode = tab.dataset.filtermode;

		wrap.querySelectorAll('.kivun-filtertab').forEach(function (t) {
			t.classList.toggle('is-active', t === tab);
		});
		wrap.querySelectorAll('[data-filterpanel]').forEach(function (panel) {
			var show = panel.dataset.filterpanel === mode;
			panel.hidden = !show;
			if (!show) {
				panel.querySelectorAll('select, input').forEach(function (el) { el.value = ''; });
			}
		});

		loadJobs();
	});

	// ── Apply form toggle ────────────────────────────────────────────────────────
	document.addEventListener('click', function (e) {
		var toggle = e.target.closest('.kivun-apply-toggle');
		if (!toggle) { return; }
		var target = document.getElementById(toggle.dataset.target);
		if (target) {
			target.hidden = !target.hidden;
		}
	});

	// ── Generic AJAX form submit (URL-encoded) ───────────────────────────────────
	function handleFormSubmit(form, action, onSuccess) {
		// Flush any TinyMCE (WYSIWYG) editors into their textareas first.
		if (window.tinymce) { window.tinymce.triggerSave(); }

		var btn = form.querySelector('[type=submit]');
		var err = form.querySelector('.kivun-error');
		// The lead forms keep the button's words in their own element, because
		// the pill is filled with currentColor and text set on the button
		// itself comes out the colour of the fill. Writing to the button's
		// textContent would delete that element and the mark beside it, and
		// "שולח…" would appear in the one colour it cannot be read in — then
		// the restore would put the plain word back and the button would stay
		// unreadable for the retry. Every other form has no such element and
		// falls back to the button, exactly as before. Found in review.
		var label = btn ? (btn.querySelector('.kivun-lead-submit__label') || btn) : null;
		var originalText = label ? label.textContent : '';

		if (err) { err.style.display = 'none'; }
		if (btn) { btn.disabled = true; }
		if (label) { label.textContent = kivun.i18n.sending; }

		var restore = function () {
			if (btn) { btn.disabled = false; }
			if (label) { label.textContent = originalText; }
		};

		post(formParams(form, { action: action, nonce: kivun.nonce }))
			.then(function (res) {
				if (res.success) {
					onSuccess(res, form);
				} else {
					showError(err, res.data.message);
					restore();
				}
			})
			.catch(function (e) {
				showError(err, failure(e));
				restore();
			});
	}

	document.addEventListener('submit', function (e) {
		var form = e.target;

		// A candidate added by hand, by whoever runs the board.
		if (form.matches('.kivun-add-app-form')) {
			e.preventDefault();
			var addErr = form.querySelector('.kivun-addapp-error');
			var addBtn = form.querySelector('[type=submit]');
			var addLabel = addBtn ? addBtn.textContent : '';

			if (addErr) { addErr.style.display = 'none'; }
			if (addBtn) { addBtn.disabled = true; addBtn.textContent = kivun.i18n.sending; }

			var addData = new FormData(form);
			addData.append('action', 'kivun_add_application');
			addData.append('nonce', kivun.nonce);

			post(addData).then(function (res) {
				if (res.success) {
					// Reloaded rather than spliced in: the row belongs in the
					// table's own order, and its filters and counts above it
					// have to agree with what is now there.
					window.location.reload();
					return;
				}
				showError(addErr, (res.data && res.data.message) || kivun.i18n.error_generic);
				if (addBtn) { addBtn.disabled = false; addBtn.textContent = addLabel; }
			}).catch(function (ex) {
				showError(addErr, failure(ex));
				if (addBtn) { addBtn.disabled = false; addBtn.textContent = addLabel; }
			});
			return;
		}

		// CV application (multipart — includes the file input).
		if (form.matches('.kivun-apply-form')) {
			e.preventDefault();
			var btn = form.querySelector('[type=submit]');
			var err = form.querySelector('.kivun-error');
			var originalText = btn ? btn.textContent : '';
			if (err) { err.style.display = 'none'; }
			if (btn) { btn.disabled = true; btn.textContent = kivun.i18n.sending; }

			var data = new FormData(form);
			data.append('action', 'kivun_submit_application');
			data.append('nonce', kivun.nonce);

			post(data).then(function (res) {
				if (res.success) {
					replaceWithSuccess(form, res.data.message, true);
					showApplySuccess(res.data);
				} else {
					showError(err, res.data.message);
					if (btn) { btn.disabled = false; btn.textContent = originalText; }
				}
			}).catch(function (e) {
				showError(err, failure(e));
				if (btn) { btn.disabled = false; btn.textContent = originalText; }
			});
			return;
		}

		// Course registration (free → direct, paid → WooCommerce checkout).
		if (form.matches('.kivun-register-form')) {
			e.preventDefault();
			var paidField = form.querySelector('[name=is_paid]');
			var isPaid = paidField && paidField.value === '1';
			handleFormSubmit(form, isPaid ? 'kivun_course_checkout' : 'kivun_register_course', function (res, theForm) {
				if (isPaid) {
					window.location.href = res.data.checkout_url;
				} else {
					replaceWithSuccess(theForm, res.data.message);
				}
			});
			return;
		}

		// Lead / interest form (courses + workshops).
		if (form.matches('.kivun-lead-form')) {
			e.preventDefault();
			handleFormSubmit(form, 'kivun_submit_lead', function (res, theForm) {
				replaceWithSuccess(theForm, res.data.message);
			});
			return;
		}

		// Employer self-registration.
		if (form.matches('.kivun-employer-reg-form')) {
			e.preventDefault();
			handleFormSubmit(form, 'kivun_register_employer', function (res, theForm) {
				replaceWithSuccess(theForm, res.data.message);
			});
			return;
		}

		// Manager — create a publisher on the employer's behalf.
		if (form.matches('.kivun-create-employer-form')) {
			e.preventDefault();
			handleFormSubmit(form, 'kivun_create_employer', function () {
				window.location.reload();
			});
			return;
		}

		// Manager — update an existing publisher's details.
		if (form.matches('.kivun-update-employer-form')) {
			e.preventDefault();
			handleFormSubmit(form, 'kivun_update_employer', function () {
				window.location.reload();
			});
			return;
		}

		// Employer dashboard — post/update job.
		if (form.matches('.kivun-employer-form')) {
			e.preventDefault();
			handleFormSubmit(form, form.dataset.action, function () {
				window.location.reload();
			});
			return;
		}
	});

	// ── Jobs table — hand a job to a coordinator ─────────────────────────────────
	document.addEventListener('change', function (e) {
		var select = e.target.closest('.kivun-job-coordinator');
		if (!select) { return; }

		var mark = select.parentNode.querySelector('.kivun-saved-indicator');
		// The value the row actually holds, so a save that fails can go back
		// to it rather than leave a reassignment on screen that never happened.
		var previous = typeof select.dataset.prev !== 'undefined'
			? select.dataset.prev
			: (select.querySelector('option[selected]') || {}).value || '';
		var wanted = select.value;

		function say(ok, text) {
			if (!mark) { return; }
			mark.textContent = ok ? '✓ נשמר' : (text || 'שגיאה');
			mark.style.color = ok ? '#16a34a' : '#dc2626';
			mark.style.display = 'inline';
			if (ok) { setTimeout(function () { mark.style.display = 'none'; }, 1700); }
		}

		if (mark) { mark.style.display = 'none'; }

		fetch(kivun.ajax_url, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({
				action: 'kivun_set_job_coordinator',
				nonce: kivun.nonce,
				job_id: select.dataset.job,
				coordinator: wanted
			})
		}).then(function (r) { return r.json(); }).then(function (res) {
			if (!res || !res.success) {
				select.value = previous;
				say(false, (res && res.data && res.data.message) ? res.data.message : '');
				return;
			}
			select.dataset.prev = wanted;
			say(true);
		}).catch(function () {
			select.value = previous;
			say(false, 'אין חיבור');
		});
	});

	// ── Manager dashboard — act-as switcher + add-publisher toggle ────────────────
	document.addEventListener('change', function (e) {
		var asSel = e.target.closest('#kivun-as-select');
		if (!asSel) { return; }
		var url = new URL(window.location.href);
		if (asSel.value && asSel.value !== '0') {
			url.searchParams.set('kivun_as', asSel.value);
		} else {
			url.searchParams.delete('kivun_as');
		}
		window.location.href = url.toString();
	});

	function kivunCloseForm(id) {
		var wrap = document.getElementById(id);
		if (!wrap) { return; }
		wrap.hidden = true;
		var frm = wrap.querySelector('form');
		if (frm) {
			frm.reset();
			var frmErr = frm.querySelector('.kivun-error');
			if (frmErr) { frmErr.style.display = 'none'; }
		}
	}

	function kivunOpenForm(id) {
		var wrap = document.getElementById(id);
		if (!wrap) { return null; }
		wrap.hidden = false;
		wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
		return wrap;
	}

	document.addEventListener('click', function (e) {
		// Open the "add publisher" form (button exists in two places).
		if (e.target.closest('#kivun-add-employer, #kivun-add-employer-2')) {
			var openF = kivunOpenForm('kivun-add-employer-form');
			if (openF) {
				var firstField = openF.querySelector('input[name="display_name"]');
				if (firstField) { firstField.focus(); }
			}
		}
		if (e.target.closest('#kivun-cancel-add-employer')) {
			kivunCloseForm('kivun-add-employer-form');
		}
		if (e.target.closest('#kivun-cancel-edit-employer')) {
			kivunCloseForm('kivun-edit-employer-form');
		}

		// Edit an existing publisher — populate and open the inline form.
		var empEdit = e.target.closest('.kivun-edit-employer');
		if (empEdit) {
			var empRow2 = document.querySelector('[data-employer-row="' + empEdit.dataset.id + '"]');
			var empWrap = kivunOpenForm('kivun-edit-employer-form');
			if (empRow2 && empWrap) {
				var empForm = empWrap.querySelector('form');
				var setEmp = function (name, value) {
					var el = empForm.querySelector('[name="' + name + '"]');
					if (el) { el.value = value || ''; }
				};
				setEmp('employer_id', empEdit.dataset.id);
				setEmp('display_name', empRow2.dataset.name);
				setEmp('company', empRow2.dataset.company);
				setEmp('email', empRow2.dataset.email);
				setEmp('phone', empRow2.dataset.phone);
				var focusEmp = empForm.querySelector('input[name="company"]');
				if (focusEmp) { focusEmp.focus(); }
			}
		}
	});

	// ── Manager — send a set-password link to a publisher ────────────────────────
	document.addEventListener('click', function (e) {
		var sendBtn = e.target.closest('.kivun-send-login');
		if (!sendBtn) { return; }
		if (!window.confirm(kivun.i18n.confirm_send_login)) { return; }

		var note = sendBtn.parentNode.querySelector('.kivun-saved-indicator');
		sendBtn.disabled = true;
		post(params({
			action: 'kivun_send_employer_login',
			nonce: kivun.nonce,
			employer_id: sendBtn.dataset.id
		})).then(function (res) {
			sendBtn.disabled = false;
			if (note) {
				note.textContent = res.success ? res.data.message : res.data.message;
				note.style.display = 'inline';
				setTimeout(function () { note.style.display = 'none'; }, 4000);
			}
		}).catch(function () { sendBtn.disabled = false; });
	});

	// ── Manager — disable / re-enable a publisher ────────────────────────────────
	document.addEventListener('click', function (e) {
		var togBtn = e.target.closest('.kivun-toggle-employer');
		if (!togBtn) { return; }
		var willDisable = togBtn.dataset.disable === '1';
		if (willDisable && !window.confirm(kivun.i18n.confirm_disable_employer)) { return; }

		togBtn.disabled = true;
		post(params({
			action: 'kivun_toggle_employer',
			nonce: kivun.nonce,
			employer_id: togBtn.dataset.id,
			disable: willDisable ? '1' : '0'
		})).then(function (res) {
			if (res.success) {
				window.location.reload();
			} else {
				togBtn.disabled = false;
				window.alert(res.data.message);
			}
		}).catch(function () { togBtn.disabled = false; });
	});

	// ── Employer dashboard — renew an expired job ────────────────────────────────
	document.addEventListener('click', function (e) {
		var renewBtn = e.target.closest('.kivun-renew-job');
		if (!renewBtn) { return; }

		var today = new Date();
		today.setDate(today.getDate() + 30);
		var suggested = today.toISOString().slice(0, 10);

		var newDate = window.prompt(kivun.i18n.renew_prompt, suggested);
		if (!newDate) { return; }

		renewBtn.disabled = true;
		post(params({
			action: 'kivun_renew_job',
			nonce: kivun.nonce,
			job_id: renewBtn.dataset.id,
			deadline: newDate
		})).then(function (res) {
			if (res.success) {
				window.location.reload();
			} else {
				renewBtn.disabled = false;
				window.alert(res.data.message);
			}
		}).catch(function () { renewBtn.disabled = false; });
	});

	// ── Employer dashboard — add / edit job form ─────────────────────────────────
	function kivunSetEditor(id, html) {
		if (window.tinymce && window.tinymce.get(id)) {
			window.tinymce.get(id).setContent(html || '');
		} else {
			var ta = document.getElementById(id);
			if (ta) { ta.value = html || ''; }
		}
	}

	function kivunFormMode(isEdit) {
		var heading = document.getElementById('kivun-new-job-heading');
		var submit = document.getElementById('kivun-new-job-submit');
		if (heading) { heading.textContent = isEdit ? heading.dataset.edit : heading.dataset.new; }
		if (submit) { submit.textContent = isEdit ? submit.dataset.edit : submit.dataset.new; }
	}

	function kivunResetJobForm() {
		var form = document.querySelector('.kivun-employer-form');
		if (!form) { return; }
		form.reset();
		form.dataset.action = 'kivun_post_job';
		var jobId = form.querySelector('input[name="job_id"]');
		if (jobId) { jobId.value = ''; }
		kivunSetEditor('kivunjobdesc', '');
		kivunSetEditor('kivunjobreq', '');
		// Manager selector: default to the publisher currently being acted-as.
		// Found by the attribute that carries the value rather than by the
		// manager-only class, which the coordinator row above shares and
		// matches first — so this was reading defaultEmployer off an element
		// that has none, and resetting the publisher to nobody every time.
		var empRow = form.querySelector('[data-default-employer]');
		var empSel = form.querySelector('[name="employer_id"]');
		if (empRow && empSel) { empSel.value = empRow.dataset.defaultEmployer || ''; }
		var err = form.querySelector('.kivun-error');
		if (err) { err.style.display = 'none'; }
		kivunFormMode(false);
	}

	document.addEventListener('click', function (e) {
		if (e.target.closest('#kivun-toggle-new-job')) {
			var openForm = document.getElementById('kivun-new-job-form');
			if (openForm) {
				kivunResetJobForm();
				openForm.style.display = 'block';
				// Let any TinyMCE editors recalculate now that they are visible.
				window.dispatchEvent(new Event('resize'));
				var first = openForm.querySelector('input[name="title"]');
				if (first) { first.focus(); }
			}
		}
		if (e.target.closest('#kivun-cancel-new-job')) {
			var closeForm = document.getElementById('kivun-new-job-form');
			if (closeForm) { closeForm.style.display = 'none'; }
			kivunResetJobForm();
		}

		// Edit an existing job — populate the shared form in edit mode.
		var editBtn = e.target.closest('.kivun-edit-job');
		if (editBtn) {
			var row = editBtn.closest('[data-job-row]');
			var form = document.querySelector('.kivun-employer-form');
			var wrap = document.getElementById('kivun-new-job-form');
			if (row && form && wrap) {
				form.dataset.action = 'kivun_update_job';
				var idField = form.querySelector('input[name="job_id"]');
				if (idField) { idField.value = editBtn.dataset.id; }

				var setField = function (name, value) {
					var el = form.querySelector('[name="' + name + '"]');
					if (el) { el.value = value || ''; }
				};
				setField('title', row.dataset.title);
				setField('company', row.dataset.company);
				setField('salary', row.dataset.salary);
				setField('scope', row.dataset.scope);
				setField('region', row.dataset.region);
				setField('field', row.dataset.field);
				setField('employer_id', row.dataset.employer);
				setField('coordinator', row.dataset.coordinator);
				setField('deadline', row.dataset.deadline);
				setField('city', row.dataset.city);
				setField('work_hours', row.dataset.workHours);

				var chosen = (row.dataset.features || '').split('|').filter(Boolean);
				form.querySelectorAll('[name="features[]"]').forEach(function (box) {
					box.checked = chosen.indexOf(box.value) !== -1;
				});
				kivunSetEditor('kivunjobdesc', row.dataset.description);
				kivunSetEditor('kivunjobreq', row.dataset.requirements);

				kivunFormMode(true);
				wrap.style.display = 'block';
				window.dispatchEvent(new Event('resize'));
				wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		}
	});

	// ── Employer dashboard — delete job ──────────────────────────────────────────
	document.addEventListener('click', function (e) {
		var del = e.target.closest('.kivun-delete-job');
		if (!del) { return; }
		if (!window.confirm(kivun.i18n.confirm_delete)) { return; }

		var id = del.dataset.id;
		post(params({ action: 'kivun_delete_job', nonce: kivun.nonce, job_id: id })).then(function (res) {
			if (res.success) {
				var row = document.querySelector('[data-job-row="' + id + '"]');
				if (row) { row.parentNode.removeChild(row); }
			}
		});
	});

	// ── Publish status — reveal the date picker only when scheduling ─────────────
	function kivunSyncSchedule(select) {
		var card = select.closest('.kivun-cc-card');
		var box = card && card.querySelector('.kivun-cc-schedule');
		if (!box) { return; }

		var scheduling = select.value === 'future';
		box.hidden = !scheduling;

		var field = box.querySelector('input[name="schedule"]');
		if (!field) { return; }

		// Default to a round hour tomorrow, so choosing "scheduled" never leaves
		// an empty date that would silently fall back to publishing now.
		if (scheduling && !field.value) {
			var when = new Date();
			when.setDate(when.getDate() + 1);
			when.setMinutes(0, 0, 0);
			var pad = function (n) { return String(n).padStart(2, '0'); };
			field.value = when.getFullYear() + '-' + pad(when.getMonth() + 1) + '-' + pad(when.getDate()) +
				'T' + pad(when.getHours()) + ':00';
		}
		if (scheduling) { field.setAttribute('required', 'required'); } else { field.removeAttribute('required'); }
	}

	document.addEventListener('change', function (e) {
		var select = e.target.closest('.kivun-cc-status');
		if (select) { kivunSyncSchedule(select); }
	});

	document.querySelectorAll('.kivun-cc-status').forEach(kivunSyncSchedule);

	// ── Settlement autocomplete (Mercaz Kivun vocabulary) ────────────────────────
	var kivunCityTimer;

	document.addEventListener('input', function (e) {
		var field = e.target.closest('input[list="kivun-city-list"]');
		if (!field) { return; }

		var term = field.value.trim();
		if (term.length < 2) { return; }

		// The vocabulary holds over a thousand settlements, so it is queried on
		// demand rather than shipped to the page.
		clearTimeout(kivunCityTimer);
		kivunCityTimer = setTimeout(function () {
			post(params({ action: 'kivun_city_search', nonce: kivun.nonce, term: term }))
				.then(function (res) {
					if (!res.success || !res.data.cities) { return; }
					var list = document.getElementById('kivun-city-list');
					if (!list) { return; }
					list.innerHTML = '';
					res.data.cities.forEach(function (name) {
						var opt = document.createElement('option');
						opt.value = name;
						list.appendChild(opt);
					});
				})
				.catch(function () { /* autocomplete is a convenience, not a gate */ });
		}, 300);
	});

	// A settlement they do not have is dropped on the way out, and the job
	// then sits on their board findable by nobody. Said here, while somebody
	// is looking at the field and knows the answer — rather than weeks later
	// in a list of refusals, by which time the person who typed
	// "מרכז העיר" has moved on.
	//
	// Said, not enforced: the field is the site's, the vocabulary is theirs,
	// and a job that cannot be published here because another site has not
	// heard of a place helps nobody.
	document.addEventListener('blur', function (e) {
		var field = e.target.closest('input[list="kivun-city-list"]');
		if (!field) { return; }

		var note = field.parentNode.querySelector('.kivun-city-warn');
		var term = field.value.trim();

		var say = function (text) {
			if (!text) {
				if (note) { note.remove(); }
				return;
			}
			if (!note) {
				note = document.createElement('p');
				note.className = 'kivun-city-warn';
				field.parentNode.insertBefore(note, field.nextSibling);
			}
			note.textContent = text;
		};

		if (term.length < 2) { say(''); return; }

		post(params({ action: 'kivun_city_search', nonce: kivun.nonce, term: term }))
			.then(function (res) {
				if (!res.success || !res.data.cities) { say(''); return; }

				// Only where they actually answered. An empty list comes back
				// both from a settlement they do not have and from a request
				// that never reached them, and warning on the second blames
				// the person who typed a perfectly good town for a
				// connection being down.
				if (res.data.asked === false) { say(''); return; }

				// The field may have moved on while this was in flight —
				// blurred as one value, edited to another, or two answers
				// arriving out of order. The reply belongs to the text it
				// asked about, and to nothing else.
				if (field.value.trim() !== term) { return; }

				// An exact name, not a close one. Their matching is exact, so
				// "ירושלים" among the suggestions does not make
				// "ירושלים - מרכז העיר" acceptable.
				if (res.data.cities.indexOf(term) !== -1) { say(''); return; }

				var near = res.data.cities.slice(0, 3).join(', ');
				say(
					kivun.i18n.city_unknown
						+ (near ? ' ' + kivun.i18n.city_did_you_mean + ' ' + near : '')
				);
			})
			.catch(function () { say(''); });
	}, true);

	// ── The library: layout by width, and deleting from the row ─────────────────
	// The list lays itself out by its own width, not the screen's: seven
	// columns from 1190px, four below that. Measured on the list, so a list
	// in a narrower panel gets the compact layout even on a wide screen.
	// Without the script it stays compact, which fits any width.
	var KIVUN_LIB_WIDE = 1190;
	var KIVUN_LIB_COMPACT = 740;

	function kivunLibMeasure(list) {
		var w = list.getBoundingClientRect().width;
		// A hidden pane measures 0; it is measured again when it is shown.
		if (w > 0) {
			list.classList.toggle('is-wide', w >= KIVUN_LIB_WIDE);
			// Under the compact layout's own width, a card per row. 740 is
			// what the four columns need: 170 + 52 + 150 + 280, three 14px
			// gaps, 20px of padding each side and the 2px border. Below it
			// the actions ran past the list's clipped edge.
			list.classList.toggle('is-narrow', w < KIVUN_LIB_COMPACT);
		}
	}

	(function () {
		var lists = document.querySelectorAll('.kivun-lib');
		if (!lists.length) { return; }
		if (window.ResizeObserver) {
			var ro = new ResizeObserver(function (entries) {
				entries.forEach(function (entry) { kivunLibMeasure(entry.target); });
			});
			lists.forEach(function (list) { ro.observe(list); kivunLibMeasure(list); });
		} else {
			var all = function () { lists.forEach(kivunLibMeasure); };
			window.addEventListener('resize', all);
			document.addEventListener('click', function (e) {
				if (e.target.closest('.kivun-tab, .kivun-cc-seg')) { setTimeout(all, 0); }
			});
			all();
		}
	}());

	// One row asks at a time; the others go back to their actions.
	function kivunLibCancel(scope) {
		(scope || document).querySelectorAll('.kivun-lib__row.is-confirming').forEach(function (row) {
			row.classList.remove('is-confirming');
			var ask = row.querySelector('.kivun-lib__confirm');
			var acts = row.querySelector('.kivun-lib__acts');
			if (ask) { ask.hidden = true; }
			if (acts) { acts.hidden = false; }
		});
	}

	document.addEventListener('click', function (e) {
		var ask = e.target.closest('.kivun-lib__ask');
		if (ask) {
			var row = ask.closest('.kivun-lib__row');
			if (!row) { return; }
			kivunLibCancel(document);
			row.classList.add('is-confirming');
			var box = row.querySelector('.kivun-lib__confirm');
			var acts = row.querySelector('.kivun-lib__acts');
			if (acts) { acts.hidden = true; }
			if (box) {
				box.hidden = false;
				var no = box.querySelector('.kivun-lib__no');
				if (no) { no.focus(); }
			}
			return;
		}
		var no = e.target.closest('.kivun-lib__no');
		if (no) {
			var back = no.closest('.kivun-lib__row');
			kivunLibCancel(document);
			var trash = back && back.querySelector('.kivun-lib__ask');
			if (trash) { trash.focus(); }
		}
	});

	// "נשלח ב-DD/MM/YYYY HH:MM", in the reader's own clock.
	function kivunNowStamp() {
		var d = new Date();
		var two = function (n) { return (n < 10 ? '0' : '') + n; };
		return two(d.getDate()) + '/' + two(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + two(d.getHours()) + ':' + two(d.getMinutes());
	}

	// ── Send one item to Mercaz Kivun ────────────────────────────────────────────
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-mercaz-push');
		if (!btn) { return; }

		var status = btn.parentNode.querySelector('.kivun-mercaz-status');
		btn.disabled = true;
		if (status) { status.textContent = kivun.i18n.sending; }

		post(params({ action: 'kivun_mercaz_push', nonce: kivun.nonce, post_id: btn.dataset.id }))
			.then(function (res) {
				btn.disabled = false;
				if (!status) { return; }
				if (res.success) {
					// The library shows when it was sent rather than the
					// server's sentence about it: "נשלח ב-…" with the time
					// it just went, and the button now offers to send again.
					if (btn.dataset.sent) {
						status.textContent = btn.dataset.sent.replace('%s', kivunNowStamp());
						if (btn.dataset.again) { btn.textContent = btn.dataset.again; }
					} else {
						status.textContent = res.data.message;
					}
					status.className = 'kivun-mercaz-status is-ok';
				} else {
					status.textContent = (res.data && res.data.message) || kivun.i18n.error_generic;
					status.className = 'kivun-mercaz-status is-error';
				}
			})
			.catch(function (e) {
				btn.disabled = false;
				if (status) {
					status.textContent = failure(e);
					status.className = 'kivun-mercaz-status is-error';
				}
			});
	});

	// ── Send every job to Mercaz Kivun ───────────────────────────────────────────
	// The jobs already on their board went up before any of this was checked,
	// so they are sitting there without a number, a type or a settlement. Each
	// one is updated in place, so this cannot make a second copy of anything.
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-mercaz-push-all');
		if (!btn) { return; }

		var wrap = btn.closest('.kivun-mercaz-bulk'),
			out = wrap && wrap.querySelector('.kivun-mercaz-bulk__out');

		btn.disabled = true;
		if (out) {
			out.hidden = false;
			out.className = 'kivun-mercaz-bulk__out';
			out.textContent = kivun.i18n.sending;
		}

		post(params({ action: 'kivun_mercaz_push_all', nonce: kivun.nonce }))
			.then(function (res) {
				btn.disabled = false;
				if (!out) { return; }

				if (!res.success) {
					out.className = 'kivun-mercaz-bulk__out is-error';
					out.textContent = (res.data && res.data.message) || kivun.i18n.error_generic;
					return;
				}

				var problems = (res.data && res.data.problems) || [],
					unfinished = (res.data && res.data.remaining) || 0;

				out.className = 'kivun-mercaz-bulk__out' +
					(problems.length || unfinished ? ' is-warn' : ' is-ok');
				out.textContent = '';

				var line = document.createElement('p');
				line.textContent = res.data.message;
				out.appendChild(line);

				// Named one by one: a count sends somebody hunting, while the
				// title and the missing field is the whole repair.
				if (problems.length) {
					var list = document.createElement('ul');
					problems.forEach(function (text) {
						var li = document.createElement('li');
						li.textContent = text;
						list.appendChild(li);
					});
					out.appendChild(list);
				}
			})
			.catch(function (err) {
				btn.disabled = false;
				if (out) {
					out.className = 'kivun-mercaz-bulk__out is-error';
					out.textContent = failure(err);
				}
			});
	});

	// ── WhatsApp promo generator ─────────────────────────────────────────────────
	function kivunWaField(form, selector) {
		var el = form.querySelector(selector);
		if (!el) { return ''; }

		// The rich fields hold HTML, and the promo is plain text. Decoding and
		// stripping has to repeat: a tag stored entity-encoded ("&lt;p&gt;")
		// survives one pass, since reading textContent turns it into a literal
		// "<p>" rather than removing it.
		var text = el.value || '';
		var previous;
		var tmp = document.createElement('div');

		for (var pass = 0; pass < 3 && text !== previous; pass++) {
			previous = text;
			// A break separates words; removing it with the rest of the markup
			// would run the words either side together.
			text = text.replace(/<br\s*\/?>|<\/p>|<\/div>|<\/li>/gi, ' ');
			tmp.innerHTML = text;
			text = tmp.textContent || '';
		}

		return text.replace(/\s+/g, ' ').trim();
	}

	function kivunWaShareLink(text) {
		return 'https://wa.me/?text=' + encodeURIComponent(text);
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-wa-btn');
		if (!btn) { return; }

		var form = btn.closest('form');
		var card = btn.closest('.kivun-cc-wa');
		var out = card && card.querySelector('.kivun-wa-text');
		var status = card && card.querySelector('.kivun-cc-wa-status');
		if (!form || !out) { return; }

		// Replacing copy the user may have edited is destructive — ask first.
		if (out.value.trim() && !window.confirm(kivun.i18n.confirm_replace_whatsapp)) { return; }

		var checked = form.querySelector('[name="publish[]"]:checked, [name="publish[]"]');
		var data = new URLSearchParams({
			action: 'kivun_generate_whatsapp',
			nonce: btn.dataset.nonce,
			type: checked ? checked.value : '',
			title: kivunWaField(form, '[name="title"]'),
			short: kivunWaField(form, '[name="short"]'),
			audience: kivunWaField(form, '[name="audience"]'),
			duration: kivunWaField(form, '[name="duration"]'),
			cost: kivunWaField(form, '[name="cost"]'),
			date: kivunWaField(form, '[name="date"]'),
			location: kivunWaField(form, '[name="session_location"]') || kivunWaField(form, '[name="event_location"]'),
			url: btn.dataset.url || ''
		});

		btn.disabled = true;
		if (status) { status.textContent = kivun.i18n.sending; }

		fetch(btn.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: data })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				btn.disabled = false;
				if (!res.success) {
					if (status) { status.textContent = (res.data && res.data.message) || kivun.i18n.error_generic; }
					return;
				}
				out.value = res.data.text;
				if (status) {
					status.textContent = res.data.notice
						? res.data.notice
						: (res.data.source === 'template' ? kivun.i18n.wa_from_fields : kivun.i18n.saved);
				}
			})
			.catch(function (e) {
				btn.disabled = false;
				if (status) { status.textContent = failure(e); }
			});
	});

	// The message box a promo button acts on. The button is not always beside
	// it: on a saved link the copy button sits out in the row while the text
	// is folded away below, so the nearest enclosing block is what decides.
	function kivunWaBox(el) {
		var scope = el.closest('.kivun-cc-wa, .kivun-link-wa-saved, .kivun-camp-cell');
		return scope ? scope.querySelector('.kivun-wa-text') : null;
	}

	// A promo is plain text — WhatsApp has no tags — so the box is normalised
	// on the way in as well as on the way out. The server strips markup when it
	// reads and when it saves, but that only reaches the screen if the page
	// itself is fresh; a cached page still carries whatever was rendered when
	// it was stored. Mirrors Kivun_Campaigns::clean_promo().
	function kivunStripMarkup(text) {
		var out = String(text == null ? '' : text);
		if (!/<\/?[a-z][^>]*>|&lt;\/?[a-z]/i.test(out)) { return out; }

		// Repeats because a tag that arrives entity-encoded needs decoding
		// before it can be recognised, and decoding is what the parser does.
		for (var pass = 0; pass < 3; pass++) {
			var before = out;
			// A break or a closing paragraph separates lines. Dropping it with
			// the rest of the markup would run the lines either side together.
			out = out.replace(/<br\s*\/?>|<\/p>|<\/div>|<\/li>/gi, '\n');
			// DOMParser neither runs scripts nor fetches anything, unlike
			// assigning to innerHTML.
			out = new DOMParser().parseFromString(out, 'text/html').body.textContent || '';
			if (out === before) { break; }
		}

		return out.replace(/[ \t]+/g, ' ').replace(/\n{3,}/g, '\n\n').trim();
	}

	function kivunNormaliseWaBoxes() {
		Array.prototype.forEach.call(document.querySelectorAll('.kivun-wa-text'), function (box) {
			var clean = kivunStripMarkup(box.value);
			if (clean !== box.value) { box.value = clean; }
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', kivunNormaliseWaBoxes);
	} else {
		kivunNormaliseWaBoxes();
	}

	document.addEventListener('click', function (e) {
		var copy = e.target.closest('.kivun-wa-copy');
		if (!copy) { return; }
		var field = kivunWaBox(copy);
		if (!field || !field.value.trim()) { return; }

		var done = function () {
			var original = copy.textContent;
			copy.textContent = '✓ הועתק';
			setTimeout(function () { copy.textContent = original; }, 1600);
		};
		if (navigator.clipboard) {
			navigator.clipboard.writeText(field.value).then(done, function () { field.select(); });
		} else {
			field.select();
			try { document.execCommand('copy'); done(); } catch (err) { /* selection is the fallback */ }
		}
	});

	// Keep the share link in step with whatever is currently in the box.
	document.addEventListener('click', function (e) {
		var share = e.target.closest('.kivun-wa-share');
		if (!share) { return; }
		var field = kivunWaBox(share);
		if (!field || !field.value.trim()) {
			e.preventDefault();
			return;
		}
		share.href = kivunWaShareLink(field.value);
	});

	// Save a reworded promo on its own — the link itself is untouched, so
	// there is nothing to rebuild and no reason to reload the page.
	document.addEventListener('click', function (e) {
		var save = e.target.closest('.kivun-wa-save');
		if (!save) { return; }

		var field = kivunWaBox(save);
		var status = save.parentNode.querySelector('.kivun-cc-wa-status');
		if (!field) { return; }

		save.disabled = true;
		if (status) { status.textContent = kivun.i18n.sending; }

		post(params({
			action: 'kivun_save_link_whatsapp',
			nonce: kivun.nonce,
			id: save.dataset.id,
			whatsapp: field.value
		})).then(function (res) {
			save.disabled = false;
			if (status) {
				status.textContent = res.success
					? res.data.message
					: ((res.data && res.data.message) || kivun.i18n.error_generic);
			}
			// The message is the campaign's: every publisher's copy changed
			// with it, each with its own link. Shown in their rows now, or a
			// copy taken from one of them before a reload would be the old one.
			//
			// The edit forms too, folded away under each row: they send their
			// message with every save, so one still holding the old wording
			// would bring it back — for the whole campaign — the next time a
			// publisher's name or source is changed without a reload.
			if (res.success && res.data.messages) {
				Object.keys(res.data.messages).forEach(function (id) {
					var btn = document.querySelector('.kivun-wa-save[data-id="' + id + '"]');
					var box = btn && kivunWaBox(btn);
					if (box) { box.value = res.data.messages[id]; }
					var form = document.querySelector('.kivun-camplink-form[data-id="' + id + '"] .kivun-link-wa-text');
					if (form) { form.value = res.data.messages[id]; }
				});
			}
		}).catch(function (err) {
			save.disabled = false;
			if (status) { status.textContent = failure(err); }
		});
	});

	// ── Leads access — invite a viewer ───────────────────────────────────────────
	document.addEventListener('submit', function (e) {
		var form = e.target.closest('.kivun-viewer-form');
		if (!form) { return; }
		e.preventDefault();

		var err = form.querySelector('.kivun-viewer-error');
		var status = form.querySelector('.kivun-viewer-status');
		var emailEl = form.querySelector('.kivun-viewer-email');
		var nameEl = form.querySelector('.kivun-viewer-name');

		if (!emailEl || !emailEl.value.trim()) {
			showError(err, 'יש להזין כתובת אימייל.');
			return;
		}
		if (err) { err.style.display = 'none'; }

		var btn = form.querySelector('button[type="submit"]');
		if (btn) {
			if (btn.disabled) { return; }
			btn.disabled = true;
		}
		if (status) { status.textContent = kivun.i18n.sending; }

		post(params({
			action: 'kivun_add_leads_viewer',
			nonce: kivun.nonce,
			email: emailEl.value.trim(),
			name: nameEl ? nameEl.value.trim() : ''
		})).then(function (res) {
			if (btn) { btn.disabled = false; }
			if (res.success) {
				if (status) { status.textContent = res.data.message; }
				// Reload so the new viewer appears in the list below.
				setTimeout(function () { kivunCampReload('leads'); }, 1500);
			} else {
				if (status) { status.textContent = ''; }
				showError(err, (res.data && res.data.message) || kivun.i18n.error_generic);
			}
		}).catch(function (e) {
			if (btn) { btn.disabled = false; }
			if (status) { status.textContent = ''; }
			showError(err, failure(e));
		});
	});

	document.addEventListener('click', function (e) {
		var del = e.target.closest('.kivun-remove-viewer');
		if (!del) { return; }
		if (!window.confirm(kivun.i18n.confirm_remove_viewer)) { return; }

		del.disabled = true;
		post(params({ action: 'kivun_remove_leads_viewer', nonce: kivun.nonce, user_id: del.dataset.id }))
			.then(function (res) {
				if (res.success) {
					var row = document.querySelector('[data-viewer-row="' + del.dataset.id + '"]');
					if (row) { row.parentNode.removeChild(row); }
				} else {
					del.disabled = false;
				}
			})
			.catch(function () { del.disabled = false; });
	});

	// ── The leads screen, to its handoff ─────────────────────────────────────────

	// "גישה לצפייה בלידים" opens the panel under the heading, and closes it.
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-leads-accessbtn');
		if (!btn) { return; }
		var panel = document.getElementById(btn.getAttribute('aria-controls'));
		if (!panel) { return; }
		var open = panel.hidden;
		panel.hidden = !open;
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (open) {
			var email = panel.querySelector('.kivun-viewer-email');
			if (email) { email.focus(); }
		}
	});

	// "פרטי הפנייה" opens the lead's details under its row — one row at a
	// time, so the table never turns into a column of open panels.
	function kivunLeadClose(table, except) {
		Array.prototype.forEach.call(table.querySelectorAll('.kivun-lead__more[aria-expanded="true"]'), function (btn) {
			if (btn === except) { return; }
			var more = document.getElementById(btn.getAttribute('aria-controls'));
			if (more) { more.hidden = true; }
			btn.setAttribute('aria-expanded', 'false');
			var row = btn.closest('tr');
			if (row) { row.classList.remove('is-open'); }
		});
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-lead__more');
		if (!btn) { return; }
		var table = btn.closest('table');
		var more = document.getElementById(btn.getAttribute('aria-controls'));
		if (!table || !more) { return; }

		kivunLeadClose(table, btn);
		var open = more.hidden;
		more.hidden = !open;
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		var row = btn.closest('tr');
		if (row) { row.classList.toggle('is-open', open); }
	});

	// Deleting a lead is asked in the row: the mark gives way to "מחיקה /
	// ביטול", and "מחיקה" is the delete button admin-crm.js binds to.
	function kivunLeadAskDone(cell) {
		var ask = cell.querySelector('.kivun-lead__ask');
		var box = cell.querySelector('.kivun-lead__confirm');
		if (box) { box.hidden = true; }
		if (ask) {
			ask.hidden = false;
			ask.setAttribute('aria-expanded', 'false');
		}
	}

	document.addEventListener('click', function (e) {
		var ask = e.target.closest('.kivun-lead__ask');
		if (ask) {
			var table = ask.closest('table');
			if (table) {
				Array.prototype.forEach.call(table.querySelectorAll('.kivun-lead__confirm:not([hidden])'), function (box) {
					kivunLeadAskDone(box.parentNode);
				});
			}
			var box = ask.parentNode.querySelector('.kivun-lead__confirm');
			if (!box) { return; }
			ask.hidden = true;
			ask.setAttribute('aria-expanded', 'true');
			box.hidden = false;
			var yes = box.querySelector('.kivun-lead__yes');
			if (yes) { yes.focus(); }
			return;
		}

		var no = e.target.closest('.kivun-lead__no');
		if (no) {
			var cell = no.closest('td');
			if (cell) {
				kivunLeadAskDone(cell);
				var back = cell.querySelector('.kivun-lead__ask');
				if (back) { back.focus(); }
			}
		}
	});

	// ── The call log: "טען עוד" adds the next page under the rows shown ─────────
	//
	// Paging reloaded the whole console and the log came back closed, so each
	// page cost a click to go and another to open it again. The button is still
	// a plain link to the next page — that is what it does with no script, or
	// if this fetch fails — but here it fetches that page and takes its rows.
	function kivunCallsCount(log) {
		var state = log.querySelector('.kivun-calls-more__state');
		var rows = log.querySelectorAll('.kivun-calls-table tbody tr').length;
		if (!state) { return; }
		var total = parseInt(state.dataset.total, 10) || rows;
		state.textContent = 'מוצגות ' + rows.toLocaleString('he-IL') + ' מתוך ' + total.toLocaleString('he-IL') + ' שיחות';
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-calls-more__btn');
		if (!btn) { return; }
		var log = btn.closest('.kivun-calls-log');
		var body = log ? log.querySelector('.kivun-calls-table tbody') : null;
		if (!body || !window.fetch || !window.DOMParser) { return; }
		e.preventDefault();
		if (btn.getAttribute('aria-busy') === 'true') { return; }

		var href = btn.href;
		var label = btn.textContent;
		btn.setAttribute('aria-busy', 'true');
		btn.textContent = 'טוען…';

		fetch(href, { credentials: 'same-origin' }).then(function (r) {
			if (!r.ok) { throw new Error(String(r.status)); }
			return r.text();
		}).then(function (html) {
			var doc = new DOMParser().parseFromString(html, 'text/html');
			var rows = doc.querySelectorAll('.kivun-calls-table tbody tr');
			if (!rows.length) { throw new Error('no rows'); }

			Array.prototype.forEach.call(rows, function (row) {
				body.appendChild(document.importNode(row, true));
			});

			// The page after this one, if there is one.
			var next = doc.querySelector('.kivun-calls-more__btn');
			if (next) {
				btn.href = next.getAttribute('href');
				btn.textContent = label;
				btn.removeAttribute('aria-busy');
			} else {
				btn.parentNode.removeChild(btn);
			}
			kivunCallsCount(log);

			// The new rows need their column names for the phone layout,
			// which the table labeller only writes once.
			var table = body.closest('table');
			if (table) { delete table.dataset.labelled; }
			document.dispatchEvent(new CustomEvent('kivun:tables-shown'));
		}).catch(function () {
			// Whatever went wrong, the link still goes to that page.
			window.location.assign(href);
		});
	});

	// ── Tracked phone numbers ────────────────────────────────────────────────────
	function kivunPhonePost(form, body, err) {
		var btn = form.querySelector('button[type="submit"]');
		if (btn) {
			if (btn.disabled) { return; }
			btn.disabled = true;
		}

		post(params(body)).then(function (res) {
			if (res.success) {
				kivunCampReload('calls');
			} else {
				if (btn) { btn.disabled = false; }
				showError(err, (res.data && res.data.message) || kivun.i18n.error_generic);
			}
		}).catch(function (e) {
			if (btn) { btn.disabled = false; }
			showError(err, failure(e));
		});
	}

	document.addEventListener('submit', function (e) {
		var phoneForm = e.target.closest('.kivun-phone-form');
		if (phoneForm) {
			e.preventDefault();
			var pErr = phoneForm.querySelector('.kivun-phone-error');
			var numEl = phoneForm.querySelector('.kivun-phone-number');
			var labEl = phoneForm.querySelector('.kivun-phone-label');
			if (!numEl || !numEl.value.trim()) {
				showError(pErr, 'יש להזין מספר טלפון.');
				return;
			}
			if (pErr) { pErr.style.display = 'none'; }

			kivunPhonePost(phoneForm, {
				action: 'kivun_save_phone',
				nonce: kivun.nonce,
				number: numEl.value.trim(),
				label: labEl ? labEl.value.trim() : ''
			}, pErr);
			return;
		}

		var asForm = e.target.closest('.kivun-assignment-form');
		if (!asForm) { return; }
		e.preventDefault();

		var aErr = asForm.querySelector('.kivun-phone-error');
		var media = asForm.querySelector('.kivun-as-media');
		var start = asForm.querySelector('.kivun-as-start');
		if (!media || !media.value) {
			showError(aErr, 'יש לבחור מדיה.');
			return;
		}
		if (!start || !start.value) {
			showError(aErr, 'יש לבחור תאריך התחלה.');
			return;
		}
		if (aErr) { aErr.style.display = 'none'; }

		var campaign = asForm.querySelector('.kivun-as-campaign');
		var label = asForm.querySelector('.kivun-as-label');
		var end = asForm.querySelector('.kivun-as-end');

		kivunPhonePost(asForm, {
			action: 'kivun_save_phone_assignment',
			nonce: kivun.nonce,
			// Present on an edit form only. The handler reads it as "correct
			// this period" rather than "open a new one"; absent, it inserts
			// exactly as before.
			id: asForm.dataset.id || 0,
			number_id: asForm.dataset.number,
			campaign_id: campaign ? campaign.value : 0,
			media: media.value,
			label: label ? label.value.trim() : '',
			starts_on: start.value,
			ends_on: end ? end.value : ''
		}, aErr);
	});

	// Open the row's edit panel. Same shape as the campaign and link editors:
	// the fields sit in a hidden row under the one they belong to, already
	// filled, so nothing has to be fetched to start editing.
	document.addEventListener('click', function (e) {
		var editAs = e.target.closest('.kivun-edit-assignment');
		if (!editAs) { return; }
		e.preventDefault();

		var panel = document.querySelector('[data-assignment-edit="' + editAs.dataset.id + '"]');
		if (!panel) { return; }

		panel.hidden = !panel.hidden;
		if (!panel.hidden) {
			var first = panel.querySelector('.kivun-as-start');
			if (first) { first.focus(); }
		}
	});

	document.addEventListener('click', function (e) {
		var del = e.target.closest('.kivun-delete-phone, .kivun-delete-assignment');
		if (!del) { return; }

		// The number's delete button sits inside the <summary>, so a click on it
		// would otherwise also open or close the panel — including when the
		// confirmation is declined.
		e.preventDefault();
		e.stopPropagation();

		var isNumber = del.classList.contains('kivun-delete-phone');
		if (!window.confirm(isNumber ? kivun.i18n.confirm_delete_phone : kivun.i18n.confirm_delete_assignment)) { return; }

		del.disabled = true;
		post(params({
			action: isNumber ? 'kivun_delete_phone' : 'kivun_delete_phone_assignment',
			nonce: kivun.nonce,
			id: del.dataset.id
		})).then(function (res) {
			if (res.success) {
				// A period is two rows: the one you see and the editor folded
				// under it. Taking only the first away leaves a form that can
				// still be submitted for a period that no longer exists.
				var sel = isNumber
					? '[data-phone-row="' + del.dataset.id + '"]'
					: '[data-assignment-row="' + del.dataset.id + '"], [data-assignment-edit="' + del.dataset.id + '"]';
				Array.prototype.forEach.call(document.querySelectorAll(sel), function (row) {
					row.parentNode.removeChild(row);
				});
			} else {
				del.disabled = false;
			}
		}).catch(function () { del.disabled = false; });
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-phone-import-btn');
		if (!btn) { return; }

		var wrap = btn.closest('.kivun-phone-import');
		var file = wrap && wrap.querySelector('.kivun-phone-file');
		var status = wrap && wrap.querySelector('.kivun-phone-import-status');
		if (!file || !file.files || !file.files.length) {
			if (status) { status.textContent = 'יש לבחור קובץ.'; }
			return;
		}

		// A file upload cannot go as URL-encoded parameters.
		var data = new FormData();
		data.append('action', 'kivun_import_phones');
		data.append('nonce', kivun.nonce);
		data.append('file', file.files[0]);

		btn.disabled = true;
		if (status) { status.textContent = kivun.i18n.sending; }

		post(data).then(function (res) {
			btn.disabled = false;
			if (res.success) {
				if (status) { status.textContent = res.data.message; }
				// Only reload when something actually landed, so the message
				// stays readable when nothing did.
				if (res.data.added) { setTimeout(function () { kivunCampReload('calls'); }, 1200); }
			} else if (status) {
				status.textContent = (res.data && res.data.message) || kivun.i18n.error_generic;
			}
		}).catch(function (e) {
			btn.disabled = false;
			if (status) { status.textContent = failure(e); }
		});
	});

	// ── WhatsApp promo for one campaign link ─────────────────────────────────────
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-link-wa-btn');
		if (!btn) { return; }

		var form = btn.closest('.kivun-camplink-form');
		var out = form && form.querySelector('.kivun-link-wa-text');
		var status = btn.parentNode.querySelector('.kivun-cc-wa-status');
		if (!form || !out) { return; }

		var sourceEl = form.querySelector('.kivun-link-source');
		var source = sourceEl ? kivunCampClean(sourceEl.value) : '';
		if (!source) {
			if (status) { status.textContent = 'יש להזין מקור קודם, כדי שהקישור בהודעה יהיה מסומן.'; }
			return;
		}
		// An empty box is given the campaign's message, the one every
		// publisher sends. A new wording only over one already in the box,
		// and said plainly: on save it becomes every publisher's.
		var fresh = out.value.trim() !== '';
		if (fresh && !window.confirm(kivun.i18n.confirm_new_campaign_whatsapp)) { return; }

		var mediumEl = form.querySelector('.kivun-link-medium');
		var contentEl = form.querySelector('.kivun-link-content');
		var preview = form.querySelector('.kivun-camp-result');

		btn.disabled = true;
		if (status) { status.textContent = kivun.i18n.sending; }

		post(params({
			action: 'kivun_campaign_whatsapp',
			nonce: kivun.nonce,
			campaign_id: btn.dataset.campaign,
			target_url: preview ? preview.dataset.target : '',
			utm_source: source,
			utm_medium: mediumEl ? kivunCampClean(mediumEl.value) : '',
			utm_content: contentEl ? kivunCampClean(contentEl.value) : '',
			// So the message is written around this link's short address.
			// The same code the save sends, worked out the same way — the
			// message names a link, and naming a different one would send
			// its readers somewhere else.
			link_id: form.dataset.id || 0,
			slug: kivunShortChosen(form),
			fresh: fresh ? 1 : 0
		})).then(function (res) {
			btn.disabled = false;
			if (!res.success) {
				if (status) { status.textContent = (res.data && res.data.message) || kivun.i18n.error_generic; }
				return;
			}
			out.value = res.data.text;

			// The code the message names is this link's code from now on.
			// Put it in the field, so the save stores that one rather than
			// drawing a second: a link from before the short codes existed
			// has none to keep and none typed, and the two draws would not
			// have matched. Nothing on screen would have said so — only the
			// person who clicked the link in the message.
			if (res.data.slug) {
				var slugEl = form.querySelector('.kivun-short-slug');
				if (slugEl && kivunShortClean(slugEl.value) !== res.data.slug) {
					slugEl.value = res.data.slug;
					kivunShortRefresh(form, true);
				}
			}

			// The address itself, kept for the save: if the code is taken
			// between now and then, the stored message has this exact string
			// swapped for the one that was settled on. Rebuilding it from
			// the code there would not match — /go/sale is a prefix of
			// /go/sale-2, and replacing a prefix inside it makes a third
			// address belonging to nobody.
			form.dataset.waShort = res.data.url || '';

			if (status) {
				status.textContent = res.data.notice
					? res.data.notice
					: (res.data.source === 'template' ? kivun.i18n.wa_from_fields : kivun.i18n.saved);
			}
		}).catch(function (err) {
			btn.disabled = false;
			if (status) { status.textContent = failure(err); }
		});
	});

	// ── Campaigns and their tracking links ───────────────────────────────────────
	function kivunCampClean(value) {
		return String(value || '')
			.trim()
			.replace(/[\s_]+/g, '-')
			.replace(/[^\p{L}\p{N}\-.]+/gu, '')
			.replace(/-{2,}/g, '-')
			.replace(/^-|-$/g, '')
			.toLowerCase();
	}

	// Mirrors the PHP builder so the preview matches exactly what gets saved.
	function kivunCampUrl(target, parts) {
		if (!target) { return ''; }
		var url;
		// location.href is always a parseable base; location.origin is the
		// string "null" in some contexts, which makes the constructor throw.
		try { url = new URL(target, window.location.href); } catch (err) { return ''; }
		Object.keys(parts).forEach(function (k) {
			url.searchParams.delete(k);
			if (parts[k]) { url.searchParams.set(k, parts[k]); }
		});
		return decodeURI(url.toString());
	}

	function kivunCampTarget(form) {
		var sel = form.querySelector('.kivun-camp-target');
		if (!sel) { return ''; }
		if (sel.value === '__custom__') {
			var custom = form.querySelector('.kivun-camp-custom');
			return custom ? custom.value.trim() : '';
		}
		return sel.value;
	}

	// Preview for a link being added under an existing campaign.
	function kivunLinkRefresh(form) {
		var out = form.querySelector('.kivun-camp-result');
		if (!out) { return; }

		var read = function (cls) {
			var el = form.querySelector('.' + cls);
			return el ? kivunCampClean(el.value) : '';
		};
		var parts = {
			utm_source: read('kivun-link-source'),
			utm_medium: read('kivun-link-medium'),
			utm_campaign: kivunCampClean(form.dataset.campaignSlug),
			utm_content: read('kivun-link-content')
		};
		out.value = parts.utm_source ? kivunCampUrl(out.dataset.target, parts) : '';
		kivunShortRefresh(form, !!parts.utm_source);
	}

	// Tidy a short code the way the server will. The two have to agree,
	// because what is shown here is sent as the code to save — a preview
	// that cleaned differently would show one address and store another.
	function kivunShortClean(raw) {
		return String(raw || '')
			.toLowerCase()
			.trim()
			.replace(/[ _]/g, '-')
			.replace(/[^a-z0-9-]/g, '')
			.replace(/-{2,}/g, '-')
			.replace(/^-+|-+$/g, '')
			.slice(0, 64);
	}

	// The code this form is going to save under — the one its preview is
	// showing. Asked by the save, and by the WhatsApp message written before
	// it: the message carries the short link, so the two have to name the
	// same code or the message points somewhere the link is not.
	//
	// Cleaned before it is judged, exactly as the preview judges it. Reading
	// the raw value here was a real bug: a code in Hebrew is not empty, so
	// the draft was not substituted, but the preview had already fallen back
	// to the draft and shown it. The server then cleaned the Hebrew away and
	// generated a different code — the screen promising one address and the
	// row holding another, which is the single thing this preview exists not
	// to do.
	function kivunShortChosen(form) {
		var field = form.querySelector('.kivun-short-slug');
		var slug = field ? kivunShortClean(field.value) : '';

		// Only for a link that has none yet: on an edit this stays empty and
		// the server keeps the code the link already has, so a reworded
		// message cannot break a link somebody already shared.
		if (!slug && !form.dataset.id && form.dataset.shortDraft) {
			slug = form.dataset.shortDraft;
		}

		return slug;
	}

	// A code for a link that has none yet. Drawn from the alphabet the field
	// carries, which is the server's own, so neither the characters nor the
	// length can drift apart from it.
	function kivunShortCode(field) {
		var alphabet = field.dataset.shortAlphabet || '',
			length = parseInt(field.dataset.shortLength, 10) || 5,
			out = '';

		if (!alphabet) { return ''; }

		for (var i = 0; i < length; i++) {
			out += alphabet.charAt(Math.floor(Math.random() * alphabet.length));
		}
		return out;
	}

	// Show the short link as soon as there is a link to shorten, rather than
	// only once it has been saved. It is a preview: the row it points at does
	// not exist yet, which is why it is text and not something to copy.
	function kivunShortRefresh(form, ready) {
		var field = form.querySelector('.kivun-short-slug'),
			row = form.querySelector('.kivun-short-preview');

		if (!field || !row) { return; }

		var typed = kivunShortClean(field.value);

		// A code already saved, or one somebody typed, is used as it is.
		// Otherwise one is drawn once and kept on the form, so it does not
		// change under the reader between two keystrokes — and so the code
		// previewed is the code sent when they save.
		if (!typed) {
			if (!form.dataset.shortDraft) { form.dataset.shortDraft = kivunShortCode(field); }
			typed = form.dataset.shortDraft;
		}

		var url = form.querySelector('.kivun-short-preview__url');
		if (url) { url.textContent = (field.dataset.shortBase || '') + typed; }

		row.hidden = !(ready && typed);

	}

	// Say, or stop saying, that the typed code was already in use.
	// Choosing "other" as the target reveals the free URL field. The picker
	// appears both in the campaign form and in the shortcut for creating a
	// campaign while assigning a phone number.
	document.addEventListener('change', function (e) {
		var sel = e.target.closest('.kivun-camp-target');
		if (!sel) { return; }
		var scope = sel.closest('.kivun-campaign-form, .kivun-newcamp');
		if (!scope) { return; }

		var custom = scope.querySelector('.kivun-camp-custom');
		if (custom) {
			custom.hidden = sel.value !== '__custom__';
			if (!custom.hidden) { custom.focus(); }
		}
	});

	// ── Create a campaign while assigning a phone number ─────────────────────────
	// Picking "+ new campaign" opens the fields in place; the half-filled
	// assignment above stays exactly as it was.
	document.addEventListener('change', function (e) {
		var sel = e.target.closest('.kivun-as-campaign');
		if (!sel) { return; }
		var box = sel.parentNode.querySelector('.kivun-newcamp');
		if (!box) { return; }

		box.hidden = sel.value !== '__new__';
		if (!box.hidden) {
			var name = box.querySelector('.kivun-newcamp-name');
			if (name) { name.focus(); }
		}
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-newcamp-btn');
		if (!btn) { return; }

		var box = btn.closest('.kivun-newcamp');
		var sel = box && box.parentNode.querySelector('.kivun-as-campaign');
		var err = box && box.querySelector('.kivun-newcamp-error');
		var status = box && box.querySelector('.kivun-newcamp-status');
		if (!box || !sel) { return; }

		var nameEl = box.querySelector('.kivun-newcamp-name');
		var name = nameEl ? nameEl.value.trim() : '';
		var target = kivunCampTarget(box);

		if (!name || !target) {
			showError(err, 'יש למלא שם קמפיין ולבחור יעד.');
			return;
		}
		if (err) { err.style.display = 'none'; }

		btn.disabled = true;
		if (status) { status.textContent = kivun.i18n.sending; }

		post(params({
			action: 'kivun_save_campaign',
			nonce: kivun.nonce,
			id: 0,
			label: name,
			utm_campaign: kivunCampClean(name),
			target_url: target
		})).then(function (res) {
			btn.disabled = false;
			if (!res.success || !res.data || !res.data.id) {
				if (status) { status.textContent = ''; }
				showError(err, (res.data && res.data.message) || kivun.i18n.error_generic);
				return;
			}

			// Every number on the page offers the same list, so the new campaign
			// is added to all of them — otherwise it would be missing from the
			// next assignment until the page was reloaded.
			var id = String(res.data.id);
			document.querySelectorAll('.kivun-as-campaign').forEach(function (list) {
				if (list.querySelector('option[value="' + id + '"]')) { return; }
				var opt = document.createElement('option');
				opt.value = id;
				opt.textContent = res.data.label;
				list.insertBefore(opt, list.querySelector('option[value="__new__"]'));
			});

			sel.value = id;
			box.hidden = true;
			if (nameEl) { nameEl.value = ''; }
			if (status) { status.textContent = ''; }
		}).catch(function (ex) {
			btn.disabled = false;
			if (status) { status.textContent = ''; }
			showError(err, failure(ex));
		});
	});

	document.addEventListener('input', function (e) {
		var form = e.target.closest('.kivun-camplink-form');
		if (form && !e.target.classList.contains('kivun-camp-result')) { kivunLinkRefresh(form); }
	});

	// Copy — the live preview and any saved row.
	document.addEventListener('click', function (e) {
		var copy = e.target.closest('.kivun-camp-copy');
		if (!copy) { return; }

		// Every field this button can copy is named above. The fallback below
		// reaches outside the button's own row, which is right for the one
		// button that sits apart from the message it copies — and wrong for
		// every other, which is how a button beside a short link came to put
		// a WhatsApp message on the clipboard.
		var field = copy.parentNode.querySelector('.kivun-camp-result, .kivun-camp-saved, .kivun-camp-short, .kivun-short-preview__url')
			|| (copy.closest('.kivun-cc-card') || document).querySelector('textarea.kivun-camp-saved');
		if (!field) { return; }

		// The short link's preview is a <code>, not a field — it is not
		// something to type into. Either way what gets copied is its text.
		var isField = 'value' in field;
		var text = isField ? field.value : (field.textContent || '').trim();
		if (!text) { return; }

		var done = function () {
			var original = copy.textContent;
			copy.textContent = '✓ הועתק';
			setTimeout(function () { copy.textContent = original; }, 1600);
		};
		if (navigator.clipboard) {
			navigator.clipboard.writeText(text).then(done, function () { if (isField) { field.select(); } });
		} else if (isField) {
			field.select();
			try { document.execCommand('copy'); done(); } catch (err) { /* selection is the fallback */ }
		}
	});

	// Reload back onto the campaigns tab: tabs are switched in JS and a plain
	// reload would land on the default tab, hiding what was just saved.
	function kivunCampReload(tab) {
		tab = tab || 'campaigns';
		try { window.sessionStorage.setItem('kivunConsoleTab', tab); } catch (err) { /* private mode */ }
		var next = new URL(window.location.href);
		next.searchParams.set('kivun_tab', tab);
		window.location.assign(next.toString());
	}

	// ── The fixed list of publishers ─────────────────────────────────────────────

	// The ids ticked in a form's list, joined for the request. Boxes of
	// publishers already in the campaign are drawn ticked but disabled, and
	// are not sent again.
	function kivunPubTicked(form) {
		return [].map.call(form.querySelectorAll('.kivun-pub-box:checked:not(:disabled)'), function (box) {
			return box.value;
		}).join(',');
	}

	document.addEventListener('submit', function (e) {
		// Add a publisher to the list, or edit one.
		var pubForm = e.target.closest('.kivun-publisher-form');
		if (pubForm) {
			e.preventDefault();
			var err = pubForm.querySelector('.kivun-camp-error');
			var source = kivunCampClean((pubForm.querySelector('.kivun-pub-source') || {}).value);
			if (!source) {
				showError(err, 'יש להזין מקור למפרסם.');
				return;
			}
			if (err) { err.style.display = 'none'; }
			kivunCampSubmit(pubForm, {
				action: 'kivun_save_publisher',
				nonce: kivun.nonce,
				id: pubForm.dataset.id || 0,
				label: ((pubForm.querySelector('.kivun-pub-label') || {}).value || '').trim(),
				utm_source: source,
				utm_medium: kivunCampClean((pubForm.querySelector('.kivun-pub-medium') || {}).value),
				utm_content: kivunCampClean((pubForm.querySelector('.kivun-pub-content') || {}).value)
			}, err);
			return;
		}

		// Add the publishers ticked under a campaign to it.
		var addForm = e.target.closest('.kivun-pubadd-form');
		if (addForm) {
			e.preventDefault();
			var addErr = addForm.querySelector('.kivun-camp-error');
			var ids = kivunPubTicked(addForm);
			if (!ids) {
				showError(addErr, 'סמנו לפחות מפרסם אחד.');
				return;
			}
			if (addErr) { addErr.style.display = 'none'; }
			kivunCampSubmit(addForm, {
				action: 'kivun_add_publishers',
				nonce: kivun.nonce,
				campaign_id: addForm.dataset.campaign,
				publishers: ids
			}, addErr);
		}
	});

	document.addEventListener('click', function (e) {
		var edit = e.target.closest('.kivun-edit-publisher');
		if (edit) {
			var row = document.querySelector('[data-publisher-edit="' + edit.dataset.id + '"]');
			if (row) {
				row.hidden = !row.hidden;
				var first = !row.hidden && row.querySelector('input');
				if (first) { first.focus(); }
			}
			return;
		}

		var del = e.target.closest('.kivun-delete-publisher');
		if (!del) { return; }
		if (!window.confirm(kivun.i18n.confirm_delete_publisher)) { return; }
		del.disabled = true;
		post(params({ action: 'kivun_delete_publisher', nonce: kivun.nonce, id: del.dataset.id })).then(function (res) {
			if (res.success) {
				kivunCampReload();
			} else {
				del.disabled = false;
				window.alert((res.data && res.data.message) || kivun.i18n.error_generic);
			}
		}).catch(function (err) {
			del.disabled = false;
			window.alert(failure(err));
		});
	});

	// ── The newspapers list, given numbers in a campaign ─────────────────────────

	function kivunPaperTicked(form) {
		return [].map.call(form.querySelectorAll('.kivun-paper-box:checked:not(:disabled)'), function (box) {
			return box.value;
		}).join(',');
	}

	document.addEventListener('submit', function (e) {
		// Add a newspaper to the list, or rename one — in the phones tab.
		var paperForm = e.target.closest('.kivun-newspaper-form');
		if (paperForm) {
			e.preventDefault();
			var err = paperForm.querySelector('.kivun-camp-error');
			var label = ((paperForm.querySelector('.kivun-paper-label') || {}).value || '').trim();
			if (!label) {
				showError(err, 'יש להזין שם לעיתון.');
				return;
			}
			if (err) { err.style.display = 'none'; }
			kivunCampSubmit(paperForm, {
				action: 'kivun_save_newspaper',
				nonce: kivun.nonce,
				id: paperForm.dataset.id || 0,
				label: label
			}, err, 'calls');
			return;
		}

		// Give the newspapers ticked under a campaign numbers in it.
		var addForm = e.target.closest('.kivun-paperadd-form');
		if (addForm) {
			e.preventDefault();
			var addErr = addForm.querySelector('.kivun-camp-error');
			var ids = kivunPaperTicked(addForm);
			if (!ids) {
				showError(addErr, 'סמנו לפחות עיתון אחד.');
				return;
			}
			if (addErr) { addErr.style.display = 'none'; }
			kivunCampSubmit(addForm, {
				action: 'kivun_add_newspapers',
				nonce: kivun.nonce,
				campaign_id: addForm.dataset.campaign,
				newspapers: ids,
				starts_on: (addForm.querySelector('.kivun-paper-from') || {}).value || ''
			}, addErr);
		}
	});

	document.addEventListener('click', function (e) {
		var edit = e.target.closest('.kivun-edit-newspaper');
		if (edit) {
			var row = document.querySelector('[data-newspaper-edit="' + edit.dataset.id + '"]');
			if (row) {
				row.hidden = !row.hidden;
				var first = !row.hidden && row.querySelector('input');
				if (first) { first.focus(); }
			}
			return;
		}

		var del = e.target.closest('.kivun-delete-newspaper');
		if (!del) { return; }
		if (!window.confirm(kivun.i18n.confirm_delete_newspaper)) { return; }
		del.disabled = true;
		post(params({ action: 'kivun_delete_newspaper', nonce: kivun.nonce, id: del.dataset.id })).then(function (res) {
			if (res.success) {
				kivunCampReload('calls');
			} else {
				del.disabled = false;
				window.alert((res.data && res.data.message) || kivun.i18n.error_generic);
			}
		}).catch(function (err) {
			del.disabled = false;
			window.alert(failure(err));
		});
	});

	// tab: the console tab to land on after the reload; the campaigns by default.
	function kivunCampSubmit(form, body, err, tab) {
		var btn = form.querySelector('button[type="submit"]');
		if (btn) {
			if (btn.disabled) { return; }
			btn.disabled = true;
		}
		var unlock = function () { if (btn) { btn.disabled = false; } };

		post(params(body)).then(function (res) {
			if (res.success) {
				// Publishers whose link was not made: the reload would lose
				// the message, so it is shown on the other side of it.
				if (res.data && res.data.warning) {
					try { window.sessionStorage.setItem('kivunCampNotice', res.data.warning); } catch (err2) { window.alert(res.data.warning); }
				}
				kivunCampReload(tab);
			} else {
				unlock();
				showError(err, (res.data && res.data.message) || kivun.i18n.error_generic);
			}
		}).catch(function (e) {
			unlock();
			showError(err, failure(e));
		});
	}

	document.addEventListener('submit', function (e) {
		// A campaign — the container the links hang from. The same form creates
		// one and edits one; data-id is what tells them apart.
		var campForm = e.target.closest('.kivun-campaign-form');
		if (campForm) {
			e.preventDefault();
			var campErr = campForm.querySelector('.kivun-camp-error');
			var nameEl = campForm.querySelector('.kivun-camp-campaign');
			var name = nameEl ? nameEl.value.trim() : '';
			var target = kivunCampTarget(campForm);

			if (!name || !target) {
				showError(campErr, 'יש למלא שם קמפיין ולבחור יעד.');
				return;
			}
			if (campErr) { campErr.style.display = 'none'; }

			// Editing exposes the identifier as its own field, so renaming the
			// campaign does not silently rewrite every link under it.
			var slugEl = campForm.querySelector('.kivun-camp-slug');
			var slug = kivunCampClean(slugEl ? slugEl.value : name);
			if (!slug) {
				showError(campErr, 'מזהה הקמפיין לא יכול להישאר ריק.');
				return;
			}

			kivunCampSubmit(campForm, {
				action: 'kivun_save_campaign',
				nonce: kivun.nonce,
				id: campForm.dataset.id || 0,
				// The publishers ticked as the campaign is made — each becomes
				// a link under it. None on an edit: the form shows no list.
				publishers: kivunPubTicked(campForm),
				// And the newspapers, each given a free number for a month.
				newspapers: kivunPaperTicked(campForm),
				papers_from: (campForm.querySelector('.kivun-paper-from') || {}).value || '',
				label: name,
				utm_campaign: slug,
				target_url: target
			}, campErr);
			return;
		}

		// A tracking link under a campaign — added, or edited in place.
		var linkForm = e.target.closest('.kivun-camplink-form');
		if (!linkForm) { return; }
		e.preventDefault();

		var linkErr = linkForm.querySelector('.kivun-camp-error');
		var sourceEl = linkForm.querySelector('.kivun-link-source');
		var source = sourceEl ? kivunCampClean(sourceEl.value) : '';
		if (!source) {
			showError(linkErr, 'יש להזין מקור לקישור.');
			return;
		}
		if (linkErr) { linkErr.style.display = 'none'; }

		var labelEl = linkForm.querySelector('.kivun-link-label');
		var mediumEl = linkForm.querySelector('.kivun-link-medium');
		var contentEl = linkForm.querySelector('.kivun-link-content');
		var preview = linkForm.querySelector('.kivun-camp-result');

		var waEl = linkForm.querySelector('.kivun-link-wa-text');
		// Whatever was previewed is what is sent, so the address on screen is
		// the address that gets stored — a preview the server then replaced
		// with a code of its own would have been a lie told in the one place
		// the reader was looking. The same answer the message was built
		// around; see kivunShortChosen().
		var shortSlug = kivunShortChosen(linkForm);

		kivunCampSubmit(linkForm, {
			action: 'kivun_save_campaign_link',
			nonce: kivun.nonce,
			id: linkForm.dataset.id || 0,
			campaign_id: linkForm.dataset.campaign,
			label: labelEl ? labelEl.value.trim() : '',
			target_url: preview ? preview.dataset.target : '',
			utm_source: source,
			utm_medium: mediumEl ? kivunCampClean(mediumEl.value) : '',
			utm_content: contentEl ? kivunCampClean(contentEl.value) : '',
			slug: shortSlug,
			// The short address the message in the box was written around,
			// so a code taken since then can be corrected inside it.
			wa_short: linkForm.dataset.waShort || '',
			whatsapp: waEl ? waEl.value : '',
			// Kept on the fixed list for the next campaign. Only a new link
			// has the box.
			remember: (linkForm.querySelector('.kivun-link-remember') || {}).checked ? 1 : 0
		}, linkErr);
	});

	// Reveal an edit form in place, rather than on a screen of its own: the row
	// being changed stays visible above it.
	document.addEventListener('click', function (e) {
		var edit = e.target.closest('.kivun-edit-campaign, .kivun-edit-link');
		if (!edit) { return; }

		var isCampaign = edit.classList.contains('kivun-edit-campaign');

		// The campaign's button sits inside the <summary>, so a click on it
		// would otherwise also toggle the panel it is trying to open.
		e.preventDefault();
		e.stopPropagation();

		var panel = document.querySelector(
			(isCampaign ? '[data-campaign-edit="' : '[data-link-edit="') + edit.dataset.id + '"]'
		);
		if (!panel) { return; }

		// Editing a campaign is pointless with its links hidden underneath.
		var card = edit.closest('details');
		if (isCampaign && card) { card.open = true; }

		panel.hidden = !panel.hidden;
		if (!panel.hidden) {
			var first = panel.querySelector('input, textarea, select');
			if (first) { first.focus(); }
		}
	});

	document.addEventListener('click', function (e) {
		var del = e.target.closest('.kivun-delete-campaign, .kivun-delete-link');
		if (!del) { return; }

		// The campaign's delete button sits inside the <summary>, so a click on
		// it would otherwise also open or close the panel — including when the
		// confirmation is declined.
		e.preventDefault();
		e.stopPropagation();

		var isCampaign = del.classList.contains('kivun-delete-campaign');
		var prompt = isCampaign ? kivun.i18n.confirm_delete_campaign : kivun.i18n.confirm_delete_link;
		if (!window.confirm(prompt)) { return; }

		del.disabled = true;
		post(params({
			action: isCampaign ? 'kivun_delete_campaign' : 'kivun_delete_campaign_link',
			nonce: kivun.nonce,
			id: del.dataset.id
		})).then(function (res) {
			if (res.success) {
				var selector = isCampaign
					? '[data-campaign-row="' + del.dataset.id + '"]'
					: '[data-link-row="' + del.dataset.id + '"],[data-link-edit="' + del.dataset.id + '"]';
				// A link owns two rows — the one on screen and its edit form
				// below it — and leaving the second behind orphans a form that
				// saves to a link that no longer exists.
				document.querySelectorAll(selector).forEach(function (row) {
					row.parentNode.removeChild(row);
				});
			} else {
				del.disabled = false;
			}
		}).catch(function () { del.disabled = false; });
	});

	// ── Put a campaign or a piece of content away, or bring it back ─────────────
	// The page is reloaded on success rather than the row being moved by hand:
	// the archive section, its count and the button's own direction all have to
	// change together, and a half-moved row is the kind of thing somebody acts
	// on believing it.
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-archive-campaign, .kivun-archive-content');
		if (!btn) { return; }

		// The campaign's button sits inside the <summary>, so a click on it
		// would otherwise also open or close the panel.
		e.preventDefault();
		e.stopPropagation();

		var isCampaign = btn.classList.contains('kivun-archive-campaign');
		var away = '1' === btn.dataset.archived;

		btn.disabled = true;
		post(params({
			action: isCampaign ? 'kivun_archive_campaign' : 'kivun_archive_content',
			nonce: kivun.nonce,
			id: btn.dataset.id || 0,
			group: btn.dataset.group || '',
			archived: away ? '1' : ''
		})).then(function (res) {
			if (res && res.success) {
				window.location.reload();
				return;
			}
			btn.disabled = false;
			window.alert((res && res.data && res.data.message) || kivun.i18n.error_generic);
		}).catch(function () {
			btn.disabled = false;
			window.alert(kivun.i18n.error_generic);
		});
	});

	// ── Content publishing wizard (multi-step form) ──────────────────────────────
	// Every field stays in the DOM the whole time — only visibility changes — so
	// the form still submits as one payload and the save logic is untouched.
	var KIVUN_WIZ_LAST = 4;

	function kivunWizCards(form) {
		return Array.prototype.slice.call(form.querySelectorAll('[data-step]'));
	}

	function kivunWizShow(form, step) {
		step = Math.min(KIVUN_WIZ_LAST, Math.max(1, step));
		form.dataset.current = String(step);

		kivunWizCards(form).forEach(function (card) {
			card.classList.toggle('kivun-step-off', card.dataset.step !== String(step));
		});

		form.querySelectorAll('.kivun-wiz-step').forEach(function (li) {
			var n = Number(li.dataset.gostep);
			li.classList.toggle('is-current', n === step);
			li.classList.toggle('is-done', n < step);
		});

		var prev = form.querySelector('.kivun-wiz-prev');
		var next = form.querySelector('.kivun-wiz-next');
		var send = form.querySelector('.kivun-wiz-submit');
		if (prev) { prev.hidden = step === 1; }
		if (next) { next.hidden = step === KIVUN_WIZ_LAST; }
		if (send) { send.hidden = step !== KIVUN_WIZ_LAST; }

		var progress = form.querySelector('.kivun-wiz-progress');
		if (progress) { progress.textContent = 'שלב ' + step + ' מתוך ' + KIVUN_WIZ_LAST; }

		// TinyMCE measures itself on init; a hidden editor comes back at zero
		// height, so nudge it once its step becomes visible.
		window.dispatchEvent(new Event('resize'));
		form.scrollIntoView({ behavior: 'smooth', block: 'start' });
	}

	function kivunWizError(form, message) {
		var box = form.querySelector('.kivun-wiz-error');
		if (!box) { return; }
		box.textContent = message || '';
		box.hidden = !message;
	}

	// Only block on fields that are actually visible in the current step.
	function kivunWizValid(form, step) {
		var ok = true;
		kivunWizError(form, '');

		// Step 1 decides what gets created — without a type there is nothing
		// to publish, and the later steps would ask about nothing.
		if (step === 1) {
			var chosen = form.querySelectorAll('.kivun-cc-toggle:checked').length;
			// The design says it on the helper under the title, which turns
			// red; the alert below still carries it for a screen reader.
			form.classList.toggle('kivun-wiz-tried-types', !chosen);
			if (!chosen) {
				kivunWizError(form, 'יש לבחור לפחות סוג תוכן אחד לפרסום.');
				var firstToggle = form.querySelector('.kivun-cc-toggle');
				if (firstToggle) { firstToggle.focus(); }
				return false;
			}
		}

		kivunWizCards(form).forEach(function (card) {
			if (card.dataset.step !== String(step) || card.hidden) { return; }
			card.querySelectorAll('[required]').forEach(function (field) {
				if (!field.value.trim()) {
					field.classList.add('kivun-field-invalid');
					if (ok) { field.focus(); }
					ok = false;
				} else {
					field.classList.remove('kivun-field-invalid');
				}
			});
		});
		if (!ok) { kivunWizError(form, 'יש למלא את שדות החובה המסומנים.'); }
		return ok;
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.kivun-wiz-next, .kivun-wiz-prev, .kivun-wiz-step');
		if (!btn) { return; }
		var form = btn.closest('.kivun-cc-wizard');
		if (!form) { return; }

		var current = Number(form.dataset.current || 1);

		if (btn.classList.contains('kivun-wiz-prev')) {
			kivunWizShow(form, current - 1);
			return;
		}
		if (btn.classList.contains('kivun-wiz-next')) {
			if (kivunWizValid(form, current)) { kivunWizShow(form, current + 1); }
			return;
		}
		// Clicking the stepper: forward only after the current step validates.
		var target = Number(btn.dataset.gostep);
		if (target <= current || kivunWizValid(form, current)) { kivunWizShow(form, target); }
	});

	// Submitting from any step must still surface a missing required field.
	document.addEventListener('submit', function (e) {
		var form = e.target.closest('.kivun-cc-wizard');
		if (!form) { return; }
		for (var s = 1; s <= KIVUN_WIZ_LAST; s++) {
			if (!kivunWizValid(form, s)) {
				e.preventDefault();
				kivunWizShow(form, s);
				return;
			}
		}
	});

	// Picking a type clears the "choose a type" warning immediately.
	document.addEventListener('change', function (e) {
		var toggle = e.target.closest('.kivun-cc-toggle');
		if (!toggle) { return; }
		var form = toggle.closest('.kivun-cc-wizard');
		if (form && form.querySelectorAll('.kivun-cc-toggle:checked').length) {
			kivunWizError(form, '');
			form.classList.remove('kivun-wiz-tried-types');
		}
	});

	// ── A recurring workshop's dates ────────────────────────────────────────────
	// A list of date boxes, each submitted as session_dates[]. "הוספת מועד"
	// copies the first row empty; removing the last row empties it instead,
	// so there is always a box to type the next date into.
	document.addEventListener('click', function (e) {
		var add = e.target.closest('.kivun-sessdate-add');
		var remove = e.target.closest('.kivun-sessdate-remove');
		var box = (add || remove) && (add || remove).closest('[data-session-dates]');
		if (!box) { return; }
		var list = box.querySelector('.kivun-cc-sessdates__list');
		var rows = list.querySelectorAll('.kivun-cc-sessdate');

		if (add) {
			var row = rows[0].cloneNode(true);
			var tag = row.querySelector('.kivun-cc-sessdate__tag');
			if (tag) { tag.remove(); }
			row.removeAttribute('data-state');
			row.querySelector('input').value = '';
			list.appendChild(row);
			row.querySelector('input').focus();
			return;
		}

		var mine = remove.closest('.kivun-cc-sessdate');
		if (rows.length > 1) {
			mine.remove();
		} else {
			mine.querySelector('input').value = '';
			var only = mine.querySelector('.kivun-cc-sessdate__tag');
			if (only) { only.remove(); }
			mine.removeAttribute('data-state');
		}
	});

	// ── The wizard's file zones ─────────────────────────────────────────────────
	// The real file input sits inside each zone and does the work; what shows is
	// the design's pill and a line for the file's name. That line is the one
	// thing the browser no longer draws for us, so it is kept in step here.
	function kivunDropName(zone) {
		var input = zone.querySelector('.kivun-cc-drop__input');
		var name = zone.querySelector('.kivun-cc-drop__name');
		var clear = zone.querySelector('.kivun-cc-drop__clear');
		var file = input && input.files && input.files[0];
		if (name) { name.textContent = file ? file.name : (name.dataset.empty || ''); }
		if (clear) { clear.hidden = !file; }
		zone.classList.toggle('has-file', !!file);
	}

	document.addEventListener('change', function (e) {
		var input = e.target.closest('.kivun-cc-drop__input');
		var zone = input && input.closest('.kivun-cc-drop');
		if (zone) { kivunDropName(zone); }
	});

	// "הסרה" empties the picker and nothing else. It is a button inside the
	// zone's label, so the click does not reopen the picker, and no change
	// event is sent: the media boxes read one as "a new image was chosen".
	document.addEventListener('click', function (e) {
		var clear = e.target.closest('.kivun-cc-drop__clear');
		if (clear) {
			e.preventDefault();
			var zone = clear.closest('.kivun-cc-drop');
			var input = zone && zone.querySelector('.kivun-cc-drop__input');
			if (input) { input.value = ''; }
			if (zone) { kivunDropName(zone); }
			return;
		}
		// The media box's own remove button empties its picker; the name
		// line follows it.
		var remove = e.target.closest('.kivun-cc-media__remove');
		var box = remove && remove.closest('.kivun-cc-media');
		if (box) {
			box.querySelectorAll('.kivun-cc-drop').forEach(function (zone) {
				// After the media handler has emptied the input.
				setTimeout(function () { kivunDropName(zone); }, 0);
			});
		}
	});

	// "צור תוכן" waits for something to work from: a topic, or an ad to read.
	// Until then it is drawn as unavailable rather than pressed and refused.
	function kivunGenReady() {
		var btn = document.querySelector('.kivun-cc-gen-btn');
		if (!btn || btn.dataset.busy === '1') { return; }
		var topic = document.querySelector('.kivun-cc-gen-topic');
		var img = document.querySelector('.kivun-cc-gen-image');
		var ready = (topic && topic.value.trim()) || (img && img.files && img.files.length);
		btn.disabled = !ready;
	}
	document.addEventListener('input', function (e) {
		if (e.target.closest && e.target.closest('.kivun-cc-gen-topic')) { kivunGenReady(); }
	});
	document.addEventListener('change', function (e) {
		if (e.target.closest && e.target.closest('.kivun-cc-gen-image, .kivun-cc-gen-topic')) { kivunGenReady(); }
	});
	document.addEventListener('click', function (e) {
		if (e.target.closest && e.target.closest('.kivun-cc-drop__clear')) { setTimeout(kivunGenReady, 0); }
	});

	// ── The CTA banner's preview ────────────────────────────────────────────────
	// Drawn from the three fields as they are typed, and shown once any of them
	// has something in it. It holds no inputs, so it cannot change what is saved.
	function kivunCtaPreview(form) {
		var box = form.querySelector('.kivun-cc-ctaprev');
		if (!box) { return; }
		var val = function (name) {
			var el = form.querySelector('[name="' + name + '"]');
			return el ? el.value.trim() : '';
		};
		var title = val('cta_title'), body = val('cta_content'), btn = val('cta_button');
		box.querySelector('.kivun-cc-ctaprev__title').textContent = title;
		box.querySelector('.kivun-cc-ctaprev__body').textContent = body;
		box.querySelector('.kivun-cc-ctaprev__btntext').textContent = btn;
		box.querySelector('.kivun-cc-ctaprev__btn').hidden = !btn;
		box.hidden = !(title || body || btn);
	}

	document.addEventListener('input', function (e) {
		if (!e.target.matches || !e.target.matches('[name="cta_title"], [name="cta_content"], [name="cta_button"]')) { return; }
		var form = e.target.closest('.kivun-cc-wizard');
		if (form) { kivunCtaPreview(form); }
	});

	document.querySelectorAll('.kivun-cc-wizard').forEach(function (form) {
		kivunWizShow(form, 1);
		kivunCtaPreview(form);
	});
	kivunGenReady();

	// ── Tabs (WAI-ARIA tab pattern) — employer dashboard + content console ───────
	function getTabs(tab) {
		return Array.prototype.slice.call(tab.closest('.kivun-tabs').querySelectorAll('.kivun-tab'));
	}

	// The tabbed containers in the plugin. Panels are scoped to their own
	// container so two tab sets on one page never toggle each other.
	function tabScope(el) {
		return el.closest('.kivun-employer-dashboard, .kivun-cc-console');
	}

	// Elements belonging to THIS tab set only. The employer dashboard can be
	// nested inside the content console, and both use the same class names —
	// without this, switching a console tab would also toggle the dashboard's
	// inner panels.
	function ownedBy(dash, selector) {
		return Array.prototype.filter.call(
			dash.querySelectorAll(selector),
			function (el) { return tabScope(el) === dash; }
		);
	}

	// keepUrl: the URL already names this tab, so leave it alone. Restoring
	// from ?kivun_tab= must not run the parameter-stripping below — it would
	// drop kivun_as and the rest from the address of a page already rendered
	// with them, and the next reload would land somewhere else entirely.
	function activateTab(tab, focusIt, keepUrl) {
		if (!tab) { return; }
		var dash = tabScope(tab);
		if (!dash) { return; }
		var name = tab.dataset.tab;

		ownedBy(dash, '.kivun-tab').forEach(function (t) {
			t.classList.remove('is-active');
			t.setAttribute('aria-selected', 'false');
			t.setAttribute('tabindex', '-1');
		});
		tab.classList.add('is-active');
		tab.setAttribute('aria-selected', 'true');
		tab.setAttribute('tabindex', '0');

		ownedBy(dash, '.kivun-tab-panel').forEach(function (panel) {
			var match = panel.dataset.panel === name;
			panel.classList.toggle('is-active', match);
			panel.hidden = !match;
		});

		// Keep the console tab in the URL. Server-side links already use
		// ?kivun_tab=..., so without this a reload (or anything that reloads on
		// your behalf) silently throws you back to the default tab.
		if (!keepUrl && dash.classList.contains('kivun-cc-console') && window.history && history.replaceState) {
			try {
				var url = new URL(window.location.href);

				// Every other kivun_* parameter describes the tab being left:
				// an edit in progress (kivun_group), a lead filter, a page
				// number. Carrying them over means the next reload lands on a
				// view nobody asked for — kivun_group in particular forces the
				// console back to the publish form — or narrows a table to
				// nothing. Switching tabs starts that tab clean.
				Array.from(url.searchParams.keys()).forEach(function (key) {
					if (key.indexOf('kivun_') === 0 && key !== 'kivun_tab') {
						url.searchParams.delete(key);
					}
				});
				url.searchParams.set('kivun_tab', name);
				history.replaceState(null, '', url.toString());
			} catch (err) { /* URL unsupported — the tab still switches. */ }
		}

		if (focusIt) { tab.focus(); }
	}

	document.addEventListener('click', function (e) {
		var tab = e.target.closest('.kivun-tab');
		if (tab) { activateTab(tab, false); }
	});

	// Come back to the tab the address names.
	//
	// activateTab() writes ?kivun_tab= on every switch, and nothing read it
	// back — so every reload threw you onto the default tab. Marking a
	// publisher disabled from the publishers tab reloads the page and lands
	// on the jobs list, at roughly the scroll offset you were at but in a
	// different table, which reads as the page having jumped.
	//
	// Runs before the fragment below, so a row inside a panel that was
	// hidden at parse time is on screen by the time we scroll to it.
	(function () {
		var dash = document.querySelector('.kivun-employer-dashboard, .kivun-cc-console');
		if (!dash) { return; }

		var name;
		try { name = new URL(window.location.href).searchParams.get('kivun_tab'); } catch (err) { return; }
		if (!name) { return; }

		var tab = dash.querySelector('.kivun-tab[data-tab="' + name + '"]');
		// Already active means the server rendered it, which the content
		// console does; there is nothing to switch and nothing to restore.
		if (tab && !tab.classList.contains('is-active')) { activateTab(tab, false, true); }
	}());

	// And to the row the address names.
	//
	// Marking a job filled is a link to admin-post.php, which does the work
	// and redirects back. That is a fresh navigation, so the browser starts
	// at the top however far down the row was — the one case a reload does
	// not already handle. The redirect now carries #kivun-job-<id>, and the
	// browser's own jump to it has usually already happened by here; this
	// repeats it for the case where the panel holding the row was hidden
	// when the page was parsed.
	(function () {
		if (!window.location.hash) { return; }

		var target;
		try { target = document.querySelector(window.location.hash); } catch (err) { return; }
		if (!target || !target.scrollIntoView) { return; }

		// After the tab switch above has laid the panel out.
		requestAnimationFrame(function () { target.scrollIntoView({ block: 'center' }); });
	}());

	// A reload that was asked to land on a specific console tab (see the
	// campaign save) restores it here, in case the query arg did not survive.
	(function () {
		var pending;
		try {
			pending = window.sessionStorage.getItem('kivunConsoleTab');
			window.sessionStorage.removeItem('kivunConsoleTab');
		} catch (err) { return; }
		if (!pending) { return; }

		var console_ = document.querySelector('.kivun-cc-console');
		var target = console_ && console_.querySelector('.kivun-tab[data-tab="' + pending + '"]');
		if (target && !target.classList.contains('is-active')) { activateTab(target, false); }
	}());

	// What a campaign save left undone, carried across its reload (see
	// kivunCampSubmit) and shown at the top of the campaigns tab.
	(function () {
		var notice;
		try {
			notice = window.sessionStorage.getItem('kivunCampNotice');
			window.sessionStorage.removeItem('kivunCampNotice');
		} catch (err) { return; }
		var panel = document.getElementById('kivun-ccpanel-campaigns');
		if (!notice || !panel) { return; }

		var p = document.createElement('p');
		p.className = 'kivun-error kivun-camp-notice';
		p.setAttribute('role', 'alert');
		p.textContent = notice;
		panel.insertBefore(p, panel.firstChild);
	}());

	document.addEventListener('keydown', function (e) {
		var tab = e.target.closest('.kivun-tab');
		if (!tab) { return; }

		var tabs = getTabs(tab);
		var count = tabs.length;
		var idx = tabs.indexOf(tab);
		var next;

		switch (e.key) {
			case 'ArrowLeft':  next = (idx + 1) % count; break;
			case 'ArrowRight': next = (idx - 1 + count) % count; break;
			case 'Home':       next = 0; break;
			case 'End':        next = count - 1; break;
			default: return;
		}
		e.preventDefault();
		activateTab(tabs[next], true);
	});

	// Jump from a job row's submissions count straight into the filtered list.
	document.addEventListener('click', function (e) {
		var link = e.target.closest('.kivun-view-job-apps');
		if (!link) { return; }

		var dash = tabScope(link);
		if (!dash) { return; }
		activateTab(dash.querySelector('.kivun-tab[data-tab="applications"]'), true);
		var jobFilter = dash.querySelector('#kivun-apps-filter-job');
		if (jobFilter) { jobFilter.value = String(link.dataset.job); }
		filterApplications();
	});

	// ── Applications filtering ───────────────────────────────────────────────────
	document.addEventListener('input', function (e) {
		if (e.target.closest('#kivun-apps-search')) {
			clearTimeout(filterTimeout);
			filterTimeout = setTimeout(filterApplications, 200);
		}
	});

	document.addEventListener('change', function (e) {
		if (e.target.closest('#kivun-apps-filter-job, #kivun-apps-filter-status')) {
			filterApplications();
		}
	});

	function filterApplications() {
		var rows = document.querySelectorAll('.kivun-app-row');
		if (!rows.length) { return; }

		var term = (val('kivun-apps-search') || '').toLowerCase().trim();
		var jobId = val('kivun-apps-filter-job');
		var status = val('kivun-apps-filter-status');
		var shown = 0;

		rows.forEach(function (row) {
			var ok =
				(!term || (row.dataset.search || '').indexOf(term) !== -1) &&
				(!jobId || String(row.dataset.job) === jobId) &&
				(!status || String(row.dataset.status) === status);

			row.style.display = ok ? '' : 'none';
			if (ok) { shown += 1; }
		});

		var empty = document.querySelector('.kivun-apps-empty');
		if (empty) { empty.style.display = shown === 0 ? 'block' : 'none'; }
	}

	// ── Application inline feedback ───────────────────────────────────────────────
	function flashSaved(indicator, ok) {
		if (!indicator) { return; }
		indicator.textContent = ok ? kivun.i18n.saved : kivun.i18n.save_error;
		indicator.style.color = ok ? '#15803d' : '#b91c1c';
		indicator.style.display = 'inline-block';
		if (ok) {
			setTimeout(function () { indicator.style.display = 'none'; }, 1600);
		}
	}

	// Status update (employer).
	document.addEventListener('change', function (e) {
		var select = e.target.closest('.kivun-app-status-select');
		if (!select) { return; }

		var row = select.closest('.kivun-app-row');
		var indicator = select.parentNode.querySelector('.kivun-saved-indicator');

		post(params({
			action: 'kivun_employer_update_app',
			nonce: kivun.nonce,
			app_id: select.dataset.app,
			status: select.value
		})).then(function (res) {
			if (res.success) {
				if (row) { row.dataset.status = res.data.status; }
				flashSaved(indicator, true);
			} else {
				flashSaved(indicator, false);
			}
		}).catch(function () {
			flashSaved(indicator, false);
		});
	});

	// Internal note auto-save on blur (employer).
	document.addEventListener('blur', function (e) {
		var note = e.target.closest('.kivun-app-note');
		if (!note) { return; }

		var row = note.closest('.kivun-app-row');
		var indicator = row ? row.querySelector('.kivun-saved-indicator') : null;

		post(params({
			action: 'kivun_employer_app_note',
			nonce: kivun.nonce,
			app_id: note.dataset.app,
			note: note.value
		})).then(function (res) {
			if (res.success) { flashSaved(indicator, true); }
		});
	}, true);

	// ── Employer login: move the social-login button above username/password ──────
	// Nextend Social Login renders its button wherever it likes (often below the
	// form); relocate it to just above the login form, regardless of placement.
	function placeSocialLogin() {
		var wrap = document.querySelector('.kivun-employer-login');
		if (!wrap) { return true; }
		var form = wrap.querySelector('#loginform');
		if (!form) { return true; }

		var nsl = wrap.querySelector('.nsl-container');
		if (!nsl) {
			var node = wrap.nextElementSibling, hops = 0;
			while (node && hops < 5 && !nsl) {
				if (node.classList && node.classList.contains('nsl-container')) { nsl = node; }
				else if (node.querySelector) { nsl = node.querySelector('.nsl-container'); }
				node = node.nextElementSibling; hops++;
			}
		}
		if (!nsl) { nsl = document.querySelector('.nsl-container'); }
		if (!nsl) { return false; }
		if (nsl.parentNode === wrap && nsl.nextElementSibling === form) { return true; }
		wrap.insertBefore(nsl, form);
		return true;
	}

	// ── Content creator (front-end shortcode): toggles, image preview, delete, AI ──
	if (document.querySelector('.kivun-cc-front')) {
		function kivunUpdateNonEvent() {
			var ev = document.querySelector('.kivun-cc-toggle[data-type="event"]:checked'),
				other = document.querySelector('.kivun-cc-toggle[data-type="landing"]:checked, .kivun-cc-toggle[data-type="course"]:checked, .kivun-cc-toggle[data-type="session"]:checked'),
				hide = ev && !other;
			document.querySelectorAll('.kivun-cc-nonevent').forEach(function (el) { el.style.display = hide ? 'none' : ''; });
		}
		document.querySelectorAll('.kivun-cc-toggle').forEach(function (cb) {
			cb.addEventListener('change', function () {
				var sec = document.querySelector('.kivun-cc-section[data-type="' + cb.dataset.type + '"]');
				if (sec) { sec.hidden = !cb.checked; }
				kivunUpdateNonEvent();
			});
		});
		kivunUpdateNonEvent();

		// The parts of one media box, named once. Two things need them: the
		// box's own buttons, and the AI button further down that fills the
		// featured image in. Both ask for them the same way, so neither can
		// reach for the first match on the page by accident.
		var kivunCcParts = function (box) {
			if (!box) { return null; }
			var preview = box.querySelector('.kivun-cc-media__preview');
			return {
				file: box.querySelector('.kivun-cc-file'),
				id: box.querySelector('.kivun-cc-media__id'),
				flag: box.querySelector('.kivun-cc-remove-flag'),
				remove: box.querySelector('.kivun-cc-media__remove'),
				preview: preview,
				img: preview ? preview.querySelector('img') : null
			};
		};

		// The box a given field belongs to, for a caller that means one of
		// them in particular rather than all of them.
		var kivunCcBoxFor = function (name) {
			var field = document.querySelector('.kivun-cc-media__id[name="' + name + '"]');
			return field ? kivunCcParts(field.closest('.kivun-cc-media')) : null;
		};

		// One media box at a time, and every lookup inside it. These used to
		// be `document.querySelector`, which binds the first match on the
		// page — fine while the console had a single image, and silently
		// wrong the moment a second one appeared beside it: the share
		// image's file input and remove button got no handlers at all, so
		// its preview never updated and its remove button did nothing while
		// looking as though it should. Found in review.
		document.querySelectorAll('.kivun-cc-media').forEach(function (box) {
			var parts = kivunCcParts(box),
				file = parts.file,
				preview = parts.preview,
				img = parts.img,
				idEl = parts.id,
				flag = parts.flag,
				remove = parts.remove;

			if (file) {
				file.addEventListener('change', function () {
					if (flag) { flag.value = '0'; }
					if (remove) { remove.hidden = false; }
					if (file.files && file.files[0] && img && window.FileReader) {
						var reader = new FileReader();
						reader.onload = function (e) { img.src = e.target.result; preview.style.display = ''; };
						reader.readAsDataURL(file.files[0]);
					}
				});
			}

			if (remove) {
				remove.addEventListener('click', function () {
					if (idEl) { idEl.value = ''; }
					if (flag) { flag.value = '1'; }
					if (file) { file.value = ''; }
					if (preview) { preview.style.display = 'none'; }
					remove.hidden = true;
				});
			}
		});

		// The library's filter bar. Both lists are already on the page — the
		// archive used to sit below the table in a shut <details> — so
		// switching panes and filtering rows is all that is needed, and
		// neither touches the server.
		// Every tab's panel is in the response, hidden rather than left out,
		// so more than one filter bar is on the page at once. Taking the
		// first bar and then every pane in the document meant the custom
		// forms search was never wired at all, library searches filtered the
		// forms rows too, and clicking a library segment hid the forms pane
		// — it matches neither "live" nor "archive" — leaving that tab blank
		// until a reload. Each bar now owns the panes in its own panel.
		document.querySelectorAll('.kivun-cc-filterbar').forEach(function (ccFilterBar) {
			var scope = ccFilterBar.closest('.kivun-tab-panel') || ccFilterBar.closest('.kivun-cc-front') || document;
			var ccPanes = scope.querySelectorAll('.kivun-cc-pane');
			var ccSearch = ccFilterBar.querySelector('.kivun-cc-search__input');

			var ccApplyFilter = function () {
				var term = (ccSearch ? ccSearch.value : '').trim().toLowerCase();
				var revealed = false;

				ccPanes.forEach(function (pane) {
					var shown = 0;
					var total = 0;
					pane.querySelectorAll('.kivun-cc-table tbody tr, .kivun-lib__row').forEach(function (row) {
						// The title is on the cell that holds it, so the test
						// is against the title alone and not against every
						// word in the row — searching for "קורס" should not
						// match every row that happens to be one.
						var cell = row.querySelector('[data-search]');
						if (!cell) {
							row.removeAttribute('data-filtered');
							return;
						}
						total++;

						var hit = !term || (cell.getAttribute('data-search') || '').toLowerCase().indexOf(term) !== -1;
						// The rows ship visible; only a miss sets the flag, so
						// a row the script never saw is never left hidden.
						if (hit) { row.removeAttribute('data-filtered'); } else { row.setAttribute('data-filtered', ''); }
						if (hit) { shown++; }
					});

					// The library says which kind of empty it is: there is
					// nothing in this list at all, or nothing matched the
					// search. Never both.
					var base = pane.querySelector('.kivun-lib__empty--base');
					if (base) {
						var none = pane.querySelector('.kivun-cc-noresults');
						base.hidden = total !== 0;
						if (none) { none.hidden = !(total !== 0 && shown === 0); }
						return;
					}

					var empty = pane.querySelector('.kivun-cc-noresults');
					if (empty) { empty.hidden = shown !== 0; }
					var wrap = pane.querySelector('.kivun-cc-tablewrap');
					if (wrap) {
						// A table in a hidden wrapper has no width, so the
						// script that measures tables skips it. Search for
						// something the archive does not have, open the
						// archive, then clear the search: the wrapper comes
						// back and nothing has told anyone to measure it,
						// leaving it unstacked on a phone. Noted here, where
						// the revealing happens.
						if (wrap.hidden && shown !== 0) { revealed = true; }
						wrap.hidden = shown === 0;
					}
				});

				// Said once per pass rather than per pane, and only when
				// something actually came back into view.
				if (revealed) { document.dispatchEvent(new CustomEvent('kivun:tables-shown')); }
			};

			if (ccSearch) { ccSearch.addEventListener('input', ccApplyFilter); }

			ccFilterBar.querySelectorAll('.kivun-cc-seg').forEach(function (seg) {
				seg.addEventListener('click', function () {
					var wanted = seg.dataset.shows;
					ccFilterBar.querySelectorAll('.kivun-cc-seg').forEach(function (other) {
						var on = other === seg;
						other.classList.toggle('is-active', on);
						other.setAttribute('aria-selected', on ? 'true' : 'false');
					});
					ccPanes.forEach(function (pane) { pane.hidden = pane.dataset.pane !== wanted; });
					kivunLibCancel(scope);
					ccApplyFilter();
				});
			});
		});

		var ccConfirm = 'למחוק את כל התוכן המקושר? הפעולה תעביר לפח את דף הנחיתה, הקורס והסדנה.';
		document.querySelectorAll('.kivun-cc-delete-form').forEach(function (f) {
			// The library asks in the row itself ("למחוק? מחיקה / ביטול"),
			// so its form has already been confirmed when it is submitted.
			if (f.closest('.kivun-lib__confirm')) { return; }
			f.addEventListener('submit', function (e) {
				if (!window.confirm(ccConfirm)) { e.preventDefault(); }
			});
		});

		var ccAi = document.querySelector('.kivun-cc-ai-btn');
		if (ccAi) {
			ccAi.addEventListener('click', function () {
				var titleEl = document.querySelector('.kivun-cc-front [name="title"]'),
					title = titleEl ? titleEl.value.trim() : '',
					ccStatus = document.querySelector('.kivun-cc-ai-status'),
					styleEl = document.querySelector('.kivun-cc-ai-style'),
					promptEl = document.querySelector('.kivun-cc-ai-prompt'),
					custom = promptEl ? promptEl.value.trim() : '';
				if (!title && !custom) {
					if (ccStatus) { ccStatus.textContent = 'מלאו כותרת או תיאור חופשי.'; }
					return;
				}
				var shortVal = (window.tinymce && tinymce.get('kivun_ccf_short'))
						? tinymce.get('kivun_ccf_short').getContent({ format: 'text' })
						: ((document.querySelector('.kivun-cc-front [name="short"]') || {}).value || ''),
					typeEl = document.querySelector('.kivun-cc-toggle:checked'),
					fd = new FormData();
				fd.append('action', 'kivun_generate_ai_image');
				fd.append('nonce', ccAi.dataset.nonce);
				fd.append('title', title);
				fd.append('desc', shortVal);
				fd.append('type', typeEl ? typeEl.dataset.type : '');
				fd.append('style', styleEl ? styleEl.value : 'photo');
				fd.append('prompt', custom);

				ccAi.disabled = true;
				if (ccStatus) { ccStatus.textContent = 'יוצר תמונה… זה עשוי לקחת עד דקה'; }

				fetch(ccAi.dataset.ajax || kivun.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						ccAi.disabled = false;
						if (res && res.success && res.data) {
							// Say which box this fills. Reaching for the first
							// preview on the page found the event's, which
							// comes earlier in the form: the generated picture
							// appeared on the event's thumbnail while the
							// featured image stayed empty and hidden, so a
							// generation that worked looked like one that did
							// nothing. The remove flag and button happened to
							// be right, by the order they sit in — this stops
							// that being luck.
							var shot = kivunCcBoxFor('thumbnail_id');
							if (shot) {
								if (shot.id) { shot.id.value = res.data.id; }
								if (shot.img) { shot.img.src = res.data.url; }
								if (shot.preview) { shot.preview.style.display = ''; }
								if (shot.flag) { shot.flag.value = '0'; }
								if (shot.remove) { shot.remove.hidden = false; }
								// A file still staged here would overrule the
								// image just generated, because the save takes
								// an upload over an id.
								if (shot.file) { shot.file.value = ''; }
							}
							if (ccStatus) { ccStatus.textContent = '✓ נוצרה תמונה'; }
						} else if (ccStatus) {
							ccStatus.textContent = (res && res.data && res.data.message) ? res.data.message : 'יצירת התמונה נכשלה';
						}
					})
					.catch(function () {
						ccAi.disabled = false;
						if (ccStatus) { ccStatus.textContent = 'שגיאת רשת'; }
					});
			});
		}

		var ccGen = document.querySelector('.kivun-cc-gen-btn');
		if (ccGen) {
			ccGen.addEventListener('click', function () {
				var topicEl = document.querySelector('.kivun-cc-gen-topic'),
					topic = topicEl ? topicEl.value.trim() : '',
					toneEl = document.querySelector('.kivun-cc-gen-tone'),
					imgEl = document.querySelector('.kivun-cc-gen-image'),
					imgFile = (imgEl && imgEl.files && imgEl.files[0]) ? imgEl.files[0] : null,
					gStat = document.querySelector('.kivun-cc-gen-status'),
					typeEl = document.querySelector('.kivun-cc-toggle:checked'),
					fd = new FormData();
				if (!topic && !imgFile) {
					if (gStat) { gStat.textContent = 'מלאו נושא או העלו מודעה.'; }
					return;
				}
				if (imgFile) { fd.append('image', imgFile); }
				fd.append('action', 'kivun_generate_ai_content');
				fd.append('nonce', ccGen.dataset.nonce);
				fd.append('topic', topic);
				fd.append('tone', toneEl ? toneEl.value : 'marketing');
				fd.append('type', typeEl ? typeEl.dataset.type : '');
				ccGen.disabled = true;
				ccGen.dataset.busy = '1';
				if (gStat) { gStat.textContent = 'יוצר תוכן… זה עשוי לקחת מספר שניות'; }
				function setByName(name, val) {
					var el = document.querySelector('.kivun-cc-front [name="' + name + '"]');
					if (el) { el.value = val || ''; }
				}
				fetch(ccGen.dataset.ajax || kivun.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						ccGen.disabled = false;
						delete ccGen.dataset.busy;
						if (res && res.success && res.data) {
							var d = res.data, t = document.getElementById('kivun-ccf-title');
							if (t && d.title) { t.value = d.title; }
							kivunSetEditor('kivun_ccf_short', d.short);
							kivunSetEditor('kivun_ccf_long', d.long);
							setByName('audience', d.audience);
							setByName('duration', d.duration);
							setByName('cost', d.cost);
							setByName('date', d.date);
							if (gStat) { gStat.textContent = '✓ נוצר תוכן — ערכו ושמרו'; }
						} else if (gStat) {
							gStat.textContent = (res && res.data && res.data.message) ? res.data.message : 'יצירת התוכן נכשלה';
						}
					})
					.catch(function () {
						ccGen.disabled = false;
						delete ccGen.dataset.busy;
						if (gStat) { gStat.textContent = 'שגיאת רשת'; }
					});
			});
		}
	}


	if (document.querySelector('.kivun-employer-login')) {
		if (!placeSocialLogin()) {
			var tries = 0;
			var timer = setInterval(function () {
				tries++;
				if (placeSocialLogin() || tries > 20) { clearInterval(timer); }
			}, 200);
		}
		if (window.MutationObserver) {
			var host = document.querySelector('.kivun-employer-login');
			var obs = new MutationObserver(function () { placeSocialLogin(); });
			if (host && host.parentNode) {
				obs.observe(host.parentNode, { childList: true, subtree: true });
			}
		}
	}

	// ── A number box, saying what it refuses ────────────────────────────────
	//
	// A number input drops a letter without a word: the key is pressed, the
	// character does not appear, and nothing says why. People read that as a
	// field that has stopped working, not as a character that was rejected —
	// so the refusal is said out loud, next to the field it happened in.

	function kivunNumberNote(input) {
		var note = input.parentNode && input.parentNode.querySelector('.kivun-field-note');
		return note || null;
	}

	function kivunSayNumbersOnly(input) {
		var note = kivunNumberNote(input);
		if (!note) { return; }
		note.textContent = 'בשדה הזה אפשר להקליד מספרים בלבד.';
		note.hidden = false;
	}

	function kivunClearNote(input) {
		var note = kivunNumberNote(input);
		if (note) {
			note.hidden = true;
			note.textContent = '';
		}
	}

	function kivunIsNumberField(el) {
		return el && el.tagName === 'INPUT' && el.type === 'number' && el.closest('.kivun-lead-form');
	}

	document.addEventListener('keydown', function (e) {
		if (!kivunIsNumberField(e.target)) { return; }
		// Printable keys only: Backspace, Tab, the arrows and shortcuts all
		// report a longer key name or a modifier, and must pass through.
		if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey) { return; }
		if (/[0-9.,+\-]/.test(e.key)) { return; }

		e.preventDefault();
		kivunSayNumbersOnly(e.target);
	});

	document.addEventListener('paste', function (e) {
		if (!kivunIsNumberField(e.target)) { return; }
		var text = e.clipboardData && e.clipboardData.getData('text');
		if (text && /[^0-9.,+\-\s]/.test(text)) {
			e.preventDefault();
			kivunSayNumbersOnly(e.target);
		}
	});

	document.addEventListener('input', function (e) {
		if (!kivunIsNumberField(e.target)) { return; }
		// badInput is what a browser that accepted the letters reports, since
		// not all of them refuse at the keystroke.
		if (e.target.validity && e.target.validity.badInput) {
			kivunSayNumbersOnly(e.target);
			return;
		}
		kivunClearNote(e.target);
	});

	// ── The form a landing page asks ────────────────────────────────────────
	//
	// The questions are edited as a list and posted as one definition. Saving
	// them one at a time would let a visitor meet a half-applied form, and
	// the order is itself part of what is being edited.

	var KIVUN_CF_TYPES = {
		text: 'טקסט קצר',
		textarea: 'טקסט ארוך',
		select: 'בחירה מרשימה',
		radio: 'בחירה יחידה',
		checkbox: 'בחירה מרובה',
		date: 'תאריך',
		number: 'מספר',
		consent: 'אישור'
	};

	// The built-in fields, in the order the form itself draws them. The
	// preview is only honest if it follows the template rather than the
	// order the checkboxes happen to be in.
	var KIVUN_CF_BUILTINS = [
		{ key: 'email', label: 'אימייל', type: 'text' },
		{ key: 'city', label: 'עיר', type: 'select' },
		{ key: 'gender', label: 'מגדר', type: 'radio', options: ['זכר', 'נקבה'] }
	];
	var KIVUN_CF_TAIL = [
		{ key: 'message', label: 'הערות חופשיות', type: 'textarea' },
		{ key: 'marketing_consent', label: 'אישור דיוור', type: 'consent' }
	];

	function kivunCfHasOptions(type) {
		return type === 'select' || type === 'radio' || type === 'checkbox';
	}

	function kivunCfRead(form) {
		var out = [];
		Array.prototype.forEach.call(form.querySelectorAll('.kivun-cf-row'), function (row) {
			var label = row.querySelector('.kivun-cf-label');
			var type = row.querySelector('.kivun-cf-type');
			var req = row.querySelector('.kivun-cf-required');
			var opts = row.querySelector('.kivun-cf-options');
			out.push({
				key: row.dataset.key || '',
				label: label ? label.value.trim() : '',
				type: type ? type.value : 'text',
				required: !!(req && req.checked),
				options: opts ? opts.value : ''
			});
		});
		return out;
	}

	function kivunCfBuiltinsOn(form) {
		var on = [];
		Array.prototype.forEach.call(form.querySelectorAll('.kivun-cf-builtin-box'), function (box) {
			if (box.checked) { on.push(box.value); }
		});
		return on;
	}

	function kivunCfRow(form, field) {
		var row = document.createElement('div');
		row.className = 'kivun-cf-row';
		row.dataset.key = field.key || '';
		row.draggable = true;

		var options = Object.keys(KIVUN_CF_TYPES).map(function (t) {
			return '<option value="' + t + '"' + (t === field.type ? ' selected' : '') + '>' + KIVUN_CF_TYPES[t] + '</option>';
		}).join('');

		// Built with DOM text nodes for the parts that carry the client's own
		// words — a label with a quote in it must not be able to end an
		// attribute.
		row.innerHTML =
			'<div class="kivun-cf-row__bar">' +
				'<span class="kivun-cf-handle" title="גרירה לשינוי הסדר" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="9" cy="6" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="9" cy="18" r="1"/><circle cx="15" cy="6" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="15" cy="18" r="1"/></svg></span>' +
				'<span class="kivun-cf-num" aria-hidden="true"></span>' +
				'<span class="kivun-cc-field kivun-cf-field"><input type="text" class="kivun-cc-input kivun-cf-label" placeholder="נוסח השאלה, כפי שהמבקר יקרא אותה"></span>' +
				'<span class="kivun-cf-moves">' +
					'<button type="button" class="kivun-cf-up" title="הזזה למעלה" aria-label="הזזת השאלה למעלה"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m18 15-6-6-6 6"/></svg></button>' +
					'<button type="button" class="kivun-cf-down" title="הזזה למטה" aria-label="הזזת השאלה למטה"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6"/></svg></button>' +
					'<button type="button" class="kivun-cf-remove" title="הסרה" aria-label="הסרת השאלה"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>' +
				'</span>' +
			'</div>' +
			'<div class="kivun-cf-row__meta">' +
				'<label class="kivun-cf-pick"><span>סוג</span><select class="kivun-cc-input kivun-cf-type">' + options + '</select></label>' +
				'<label class="kivun-cf-req"><input type="checkbox" class="kivun-cf-required"><span class="kivun-cf-track" aria-hidden="true"></span><span>שאלת חובה</span></label>' +
			'</div>' +
			'<div class="kivun-cf-row__options"' + (kivunCfHasOptions(field.type) ? '' : ' hidden') + '>' +
				'<label class="kivun-cc-sub">אפשרויות לבחירה — אחת בכל שורה</label>' +
				'<span class="kivun-cc-field kivun-cc-field--top"><textarea class="kivun-cc-input kivun-cc-textarea kivun-cf-options" rows="3"></textarea></span>' +
			'</div>';

		row.querySelector('.kivun-cf-label').value = field.label || '';
		row.querySelector('.kivun-cf-required').checked = !!field.required;
		row.querySelector('.kivun-cf-options').value = (field.options || []).join('\n');

		form.querySelector('.kivun-cf-list').appendChild(row);
		return row;
	}

	// The number badge, the count and the empty note all say the same thing,
	// so they are refreshed together rather than each by whoever changed the
	// list.
	function kivunCfRenumber(form) {
		var rows = form.querySelectorAll('.kivun-cf-row');
		Array.prototype.forEach.call(rows, function (row, i) {
			var num = row.querySelector('.kivun-cf-num');
			if (num) { num.textContent = String(i + 1); }
			var up = row.querySelector('.kivun-cf-up');
			var down = row.querySelector('.kivun-cf-down');
			if (up) { up.disabled = i === 0; }
			if (down) { down.disabled = i === rows.length - 1; }
		});

		var empty = form.querySelector('.kivun-cf-empty');
		if (empty) { empty.hidden = rows.length > 0; }
		var note = form.querySelector('.kivun-cf-dragnote');
		if (note) { note.hidden = rows.length < 2; }
		var count = form.querySelector('.kivun-cf-count');
		if (count) { count.textContent = String(rows.length); }
	}

	// One preview field, drawn rather than made of disabled inputs: boxes,
	// circles and squares in the handoff's shapes, so the preview looks like
	// the form and cannot be mistaken for one to fill in. Labels and options
	// are set as text, never as markup: they are the client's own words.
	function kivunCfPreviewField(field, required) {
		var wrap = document.createElement('div');
		wrap.className = 'kivun-cf-pv-field';
		var shape = function (cls) {
			var el = document.createElement('span');
			el.className = cls;
			el.setAttribute('aria-hidden', 'true');
			return el;
		};
		var star = function (into) {
			if (!required) { return; }
			var s = document.createElement('span');
			s.className = 'kivun-cf-pv-star';
			s.textContent = ' *';
			into.appendChild(s);
		};

		if (field.type === 'consent') {
			var line = document.createElement('span');
			line.className = 'kivun-cf-pv-consent';
			line.appendChild(shape('kivun-cf-pv-check'));
			line.appendChild(document.createTextNode(field.label));
			star(line);
			wrap.appendChild(line);
			return wrap;
		}

		var label = document.createElement('span');
		label.className = 'kivun-cf-pv-label';
		label.textContent = field.label;
		star(label);
		wrap.appendChild(label);

		var opts = field.options || [];
		if (field.type === 'radio' || field.type === 'checkbox') {
			var group = document.createElement('span');
			group.className = 'kivun-cf-pv-group';
			opts.forEach(function (opt) {
				var one = document.createElement('span');
				one.className = 'kivun-cf-pv-opt';
				one.appendChild(shape(field.type === 'radio' ? 'kivun-cf-pv-radio' : 'kivun-cf-pv-check'));
				one.appendChild(document.createTextNode(opt));
				group.appendChild(one);
			});
			wrap.appendChild(group);
			return wrap;
		}

		var box = shape('kivun-cf-pv-box' + (field.type === 'textarea' ? ' kivun-cf-pv-box--tall' : '') + (field.type === 'select' ? ' kivun-cf-pv-box--select' : ''));
		wrap.appendChild(box);
		return wrap;
	}

	// Drawn from exactly what a save would post, so the preview cannot show
	// a form that would not be stored — including a question still missing
	// its wording, which appears as the gap it is.
	function kivunCfPreview(form) {
		var body = form.querySelector('.kivun-cf-preview__body');
		if (!body) { return; }

		var on = kivunCfBuiltinsOn(form);
		var asks = function (key) { return on.indexOf(key) !== -1; };

		body.innerHTML = '';
		body.appendChild(kivunCfPreviewField({ label: 'שם מלא', type: 'text' }, true));
		body.appendChild(kivunCfPreviewField({ label: 'טלפון', type: 'text' }, true));
		KIVUN_CF_BUILTINS.forEach(function (b) {
			if (asks(b.key)) { body.appendChild(kivunCfPreviewField(b, false)); }
		});

		kivunCfRead(form).forEach(function (field, i) {
			var shown = {
				label: field.label || 'שאלה ' + (i + 1) + ' — חסר נוסח',
				type: field.type,
				options: (field.options || '').split('\n').map(function (o) { return o.trim(); }).filter(Boolean)
			};
			var node = kivunCfPreviewField(shown, field.required);
			if (!field.label) { node.classList.add('is-blank'); }
			body.appendChild(node);
		});

		KIVUN_CF_TAIL.forEach(function (b) {
			if (asks(b.key)) { body.appendChild(kivunCfPreviewField(b, false)); }
		});

		var send = document.createElement('span');
		send.className = 'kivun-cf-pv-send';
		send.textContent = 'שליחה';
		body.appendChild(send);
	}

	// Anything that changed the form refreshes the same three things, so no
	// caller has to remember which of them its own change affected.
	function kivunCfTouch(form, dirty) {
		kivunCfRenumber(form);
		kivunCfPreview(form);
		kivunCfSync(form);
		if (dirty) {
			var flag = form.querySelector('.kivun-cf-dirty');
			if (flag) { flag.hidden = false; }
		}
	}

	function kivunCfFill(form, fields) {
		var list = form.querySelector('.kivun-cf-list');
		if (!list) { return; }
		list.innerHTML = '';
		(fields || []).forEach(function (field) { kivunCfRow(form, field); });
		kivunCfRenumber(form);
		kivunCfPreview(form);
		kivunCfSync(form);
		var flag = form.querySelector('.kivun-cf-dirty');
		if (flag) { flag.hidden = true; }
	}

	// The builder lives in the wizard now, inside the content's own form, so
	// it has no save of its own: the questions travel as JSON in a hidden
	// field and are stored with the rest of the content. Kept in step on
	// every change, and once more just before the wizard submits.
	function kivunCfSync(form) {
		var out = form.querySelector('.kivun-cf-out');
		if (out) { out.value = JSON.stringify(kivunCfRead(form)); }
	}

	// Seeded from the definition already saved, so editing a page shows its
	// form as it stands rather than an empty one.
	document.querySelectorAll('.kivun-form-builder').forEach(function (form) {
		var seed = form.querySelector('.kivun-cf-seed');
		var fields = [];
		try { fields = JSON.parse((seed && seed.dataset.fields) || '[]'); } catch (err) { fields = []; }
		kivunCfFill(form, fields);
		form.dataset.ready = '1';
	});

	// A question with no wording is dropped by the save without a word, so
	// the wizard will not submit one: it goes to the step the builder is on
	// and says which. Only while the page's own form is switched on — off,
	// nothing of the builder is stored.
	document.addEventListener('submit', function (e) {
		var wizard = e.target.closest && e.target.closest('.kivun-cc-wizard');
		if (!wizard) { return; }
		var form = wizard.querySelector('.kivun-form-builder');
		if (!form) { return; }
		kivunCfSync(form);

		var sw = wizard.querySelector('.kivun-cf-switch');
		var section = form.closest('.kivun-cc-section');
		if (!sw || !sw.checked || (section && section.hidden)) { return; }

		var blank = kivunCfRead(form).filter(function (f) { return !f.label; }).length;
		var err = form.querySelector('.kivun-cf-error');
		if (blank) {
			e.preventDefault();
			e.stopImmediatePropagation();
			var step = section ? Number(section.dataset.step) : 3;
			kivunWizShow(wizard, step);
			showError(err, 'יש שאלה בלי נוסח. מלאו אותה או מחקו אותה.');
			return;
		}
		if (err) { err.style.display = 'none'; }
	}, true);

	document.addEventListener('click', function (e) {
		var form = e.target.closest('.kivun-form-builder');
		if (!form) { return; }

		// One button rather than a type to pick and then a button to press:
		// the wording is what the writer has in mind first, and the type can
		// be changed inside the question once it is there.
		var add = e.target.closest('.kivun-cf-add-btn');
		if (add) {
			var row = kivunCfRow(form, { label: '', type: 'text', required: false, options: [] });
			kivunCfTouch(form, true);
			var label = row.querySelector('.kivun-cf-label');
			if (label) { label.focus(); }
			return;
		}

		var remove = e.target.closest('.kivun-cf-remove');
		if (remove) {
			var dead = remove.closest('.kivun-cf-row');
			if (dead) {
				dead.parentNode.removeChild(dead);
				kivunCfTouch(form, true);
			}
			return;
		}

		var move = e.target.closest('.kivun-cf-up, .kivun-cf-down');
		if (move) {
			var moving = move.closest('.kivun-cf-row');
			if (!moving) { return; }
			var up = move.classList.contains('kivun-cf-up');
			var sibling = up ? moving.previousElementSibling : moving.nextElementSibling;
			if (!sibling) { return; }
			if (up) {
				moving.parentNode.insertBefore(moving, sibling);
			} else {
				moving.parentNode.insertBefore(sibling, moving);
			}
			kivunCfTouch(form, true);
			move.focus();
		}
	});

	// Dragging to reorder. The arrows above stay: a drag cannot be done from
	// a keyboard, and the order of the questions is part of what is being
	// edited rather than a convenience.
	var kivunCfDragged = null;

	document.addEventListener('dragstart', function (e) {
		var row = e.target.closest && e.target.closest('.kivun-cf-row');
		if (!row || !row.closest('.kivun-form-builder')) { return; }
		kivunCfDragged = row;
		row.classList.add('is-dragging');
		if (e.dataTransfer) {
			e.dataTransfer.effectAllowed = 'move';
			// Firefox starts no drag at all without data set on it.
			e.dataTransfer.setData('text/plain', '');
		}
	});

	document.addEventListener('dragover', function (e) {
		if (!kivunCfDragged) { return; }
		var over = e.target.closest && e.target.closest('.kivun-cf-row');
		if (!over || over === kivunCfDragged) { return; }
		if (over.parentNode !== kivunCfDragged.parentNode) { return; }
		e.preventDefault();

		// Past the halfway line the dragged question goes after this one,
		// which is what makes the list part either side of the pointer.
		var box = over.getBoundingClientRect();
		var after = (e.clientY - box.top) > (box.height / 2);
		over.parentNode.insertBefore(kivunCfDragged, after ? over.nextSibling : over);
	});

	document.addEventListener('dragend', function () {
		if (!kivunCfDragged) { return; }
		var form = kivunCfDragged.closest('.kivun-form-builder');
		kivunCfDragged.classList.remove('is-dragging');
		kivunCfDragged = null;
		if (form) { kivunCfTouch(form, true); }
	});

	// A type that takes a list of choices shows the box for them.
	document.addEventListener('change', function (e) {
		var form = e.target.closest('.kivun-form-builder');
		if (!form) { return; }

		var type = e.target.closest('.kivun-cf-type');
		if (type) {
			var row = type.closest('.kivun-cf-row');
			var box = row && row.querySelector('.kivun-cf-row__options');
			if (box) {
				box.hidden = !kivunCfHasOptions(type.value);
				var opts = row.querySelector('.kivun-cf-options');
				if (!box.hidden && opts && !opts.value.trim()) {
					opts.value = 'אפשרות א\nאפשרות ב';
				}
			}
		}

		kivunCfTouch(form, true);
	});

	// Typing a question's wording or its choices shows up in the preview as
	// it is typed, which is the whole point of having one.
	document.addEventListener('input', function (e) {
		var form = e.target.closest('.kivun-form-builder');
		if (!form) { return; }
		if (!e.target.closest('.kivun-cf-label, .kivun-cf-options')) { return; }
		kivunCfPreview(form);
		kivunCfSync(form);
		var flag = form.querySelector('.kivun-cf-dirty');
		if (flag) { flag.hidden = false; }
	});

}());
