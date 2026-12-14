/**
 * Event registration card: guest cards, live headcount and price, inline
 * submit. Everything degrades to a normal form POST without JS.
 */
(function () {
	'use strict';

	var root = document.querySelector('.agarwal-reg');
	if (!root) {
		return;
	}

	var form = root.querySelector('.agarwal-reg__form');
	if (!form) {
		return;
	}

	var max = (window.agarwalEventReg && window.agarwalEventReg.maxAttendees) || 10;
	var price = parseFloat(form.getAttribute('data-price')) || 0;
	var currency = form.getAttribute('data-currency') || '';
	var guestWrap = form.querySelector('[data-guests]');
	var template = form.querySelector('[data-guest-template]');
	var addBtn = form.querySelector('[data-add-guest]');
	var totalEl = form.querySelector('[data-total]');
	var amountEl = form.querySelector('[data-amount]');
	var errorBox = root.querySelector('.agarwal-reg__error');
	var submitBtn = form.querySelector('[data-submit]');
	var nextIndex = 0;

	function money(n) {
		var text = Math.floor(n) === n ? String(n) : n.toFixed(2);
		return currency + ' ' + text.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
	}

	function guestRows() {
		return guestWrap.querySelectorAll('[data-guest]');
	}

	function count() {
		var n = 1 + form.querySelectorAll('input[name="family[]"]:checked').length;
		Array.prototype.forEach.call(guestRows(), function (row) {
			if (row.querySelector('[data-guest-name]').value.trim() !== '') {
				n++;
			}
		});
		return n;
	}

	function refresh() {
		var n = count();
		totalEl.textContent = n;

		if (price > 0) {
			var total = money(price * n);
			if (amountEl) {
				amountEl.textContent = total;
			}
			submitBtn.textContent = form.getAttribute('data-paid-label').replace('%s', total);
		}

		Array.prototype.forEach.call(guestRows(), function (row, i) {
			row.querySelector('[data-guest-number]').textContent = i + 1;
		});

		var picked = form.querySelectorAll('input[name="family[]"]:checked').length;
		addBtn.disabled = 1 + picked + guestRows().length >= max;
	}

	function showError(msg) {
		errorBox.textContent = msg;
		errorBox.hidden = false;
		errorBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
	}

	addBtn.addEventListener('click', function () {
		var html = template.innerHTML.replace(/__i__/g, nextIndex++);
		var holder = document.createElement('div');
		holder.innerHTML = html.trim();
		var row = holder.firstElementChild;
		guestWrap.appendChild(row);
		row.querySelector('input').focus();
		refresh();
	});

	guestWrap.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-remove-guest]');
		if (btn) {
			guestWrap.removeChild(btn.closest('[data-guest]'));
			refresh();
		}
	});

	form.addEventListener('input', refresh);
	form.addEventListener('change', refresh);

	function firstIncomplete() {
		var fields = form.querySelectorAll('input[required], select[required]');
		for (var i = 0; i < fields.length; i++) {
			if (!fields[i].value.trim()) {
				return fields[i];
			}
		}
		return null;
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		errorBox.hidden = true;

		var missing = firstIncomplete();
		if (missing) {
			missing.focus();
			showError('Please fill in all the required fields.');
			return;
		}

		var data = new FormData(form);
		data.append('ajax', '1');
		submitBtn.disabled = true;
		var label = submitBtn.textContent;
		submitBtn.textContent = '…';

		function reset(msg) {
			showError(msg);
			submitBtn.disabled = false;
			submitBtn.textContent = label;
		}

		fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) {
				return r.json();
			})
			.then(function (res) {
				if (res.success && res.data.redirect) {
					window.location.href = res.data.redirect;
				} else if (res.success) {
					root.innerHTML = res.data.html;
					root.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
				} else {
					reset((res.data && res.data.message) || 'Something went wrong. Please try again.');
				}
			})
			.catch(function () {
				reset('Network error. Please try again.');
			});
	});

	refresh();
})();
