/**
 * Replaces the native category <select> with a brand-styled listbox.
 * The <select> stays in the DOM (hidden) and remains the source of truth, so
 * the form submits normally and the page still works without JS.
 */
(function () {
	'use strict';

	var select = document.querySelector('.agarwal-events-filter select');
	if (!select) {
		return;
	}

	var wrap = document.createElement('div');
	wrap.className = 'agarwal-dd';

	var button = document.createElement('button');
	button.type = 'button';
	button.className = 'agarwal-dd__button';
	button.setAttribute('aria-haspopup', 'listbox');
	button.setAttribute('aria-expanded', 'false');
	if (select.id) {
		button.setAttribute('aria-labelledby', 'agarwal-dd-label');
		var label = document.querySelector('label[for="' + select.id + '"]');
		if (label) {
			label.id = 'agarwal-dd-label';
			label.addEventListener('click', function (e) {
				e.preventDefault();
				button.focus();
			});
		}
	}

	var list = document.createElement('ul');
	list.className = 'agarwal-dd__list';
	list.setAttribute('role', 'listbox');
	list.tabIndex = -1;

	var items = [];
	Array.prototype.forEach.call(select.options, function (opt, i) {
		var li = document.createElement('li');
		li.className = 'agarwal-dd__option';
		li.setAttribute('role', 'option');
		li.textContent = opt.textContent.trim();
		li.dataset.index = i;
		li.addEventListener('mousedown', function (e) {
			e.preventDefault();
			choose(i);
		});
		list.appendChild(li);
		items.push(li);
	});

	var active = select.selectedIndex;

	function sync() {
		button.textContent = select.options[select.selectedIndex].textContent.trim();
		items.forEach(function (li, i) {
			var on = i === select.selectedIndex;
			li.setAttribute('aria-selected', on ? 'true' : 'false');
			li.classList.toggle('is-selected', on);
		});
	}

	function highlight(i) {
		active = Math.max(0, Math.min(items.length - 1, i));
		items.forEach(function (li, n) {
			li.classList.toggle('is-active', n === active);
		});
		items[active].scrollIntoView({ block: 'nearest' });
	}

	function open() {
		wrap.classList.add('is-open');
		button.setAttribute('aria-expanded', 'true');
		highlight(select.selectedIndex);
	}

	function close() {
		wrap.classList.remove('is-open');
		button.setAttribute('aria-expanded', 'false');
	}

	function choose(i) {
		select.selectedIndex = i;
		sync();
		close();
		button.focus();
	}

	button.addEventListener('click', function () {
		wrap.classList.contains('is-open') ? close() : open();
	});

	button.addEventListener('keydown', function (e) {
		var isOpen = wrap.classList.contains('is-open');
		if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
			e.preventDefault();
			if (!isOpen) {
				open();
			} else {
				highlight(active + (e.key === 'ArrowDown' ? 1 : -1));
			}
		} else if ((e.key === 'Enter' || e.key === ' ') && isOpen) {
			e.preventDefault();
			choose(active);
		} else if (e.key === 'Escape' && isOpen) {
			e.preventDefault();
			close();
		}
	});

	document.addEventListener('click', function (e) {
		if (!wrap.contains(e.target)) {
			close();
		}
	});

	select.classList.add('agarwal-dd__native');
	select.tabIndex = -1;
	select.setAttribute('aria-hidden', 'true');
	select.parentNode.insertBefore(wrap, select);
	wrap.appendChild(button);
	wrap.appendChild(list);
	wrap.appendChild(select);
	sync();
})();
