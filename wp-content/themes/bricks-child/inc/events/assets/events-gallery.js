/**
 * Event gallery lightbox: click a photo to view it full-size, with
 * previous/next (buttons, arrow keys, swipe) and Esc to close.
 */
(function () {
	'use strict';

	var grid = document.querySelector('[data-lightbox]');
	if (!grid) {
		return;
	}

	var links = Array.prototype.slice.call(grid.querySelectorAll('a.agarwal-gal__item'));
	var current = 0;
	var opener = null;

	var box = document.createElement('div');
	box.className = 'agarwal-lb';
	box.hidden = true;
	box.setAttribute('role', 'dialog');
	box.setAttribute('aria-modal', 'true');
	box.setAttribute('aria-label', 'Photo viewer');
	box.innerHTML =
		'<span class="agarwal-lb__count"></span>' +
		'<button type="button" class="agarwal-lb__btn agarwal-lb__close" aria-label="Close">&times;</button>' +
		'<button type="button" class="agarwal-lb__btn agarwal-lb__prev" aria-label="Previous photo">&#8249;</button>' +
		'<img class="agarwal-lb__img" alt="">' +
		'<button type="button" class="agarwal-lb__btn agarwal-lb__next" aria-label="Next photo">&#8250;</button>' +
		'<div class="agarwal-lb__caption"></div>';
	document.body.appendChild(box);

	var img = box.querySelector('.agarwal-lb__img');
	var caption = box.querySelector('.agarwal-lb__caption');
	var count = box.querySelector('.agarwal-lb__count');

	function show(i) {
		current = (i + links.length) % links.length;
		var a = links[current];
		img.src = a.href;
		img.alt = (a.querySelector('img') || {}).alt || '';
		caption.textContent = a.getAttribute('data-caption') || '';
		count.textContent = current + 1 + ' / ' + links.length;
	}

	function open(i) {
		opener = document.activeElement;
		show(i);
		box.hidden = false;
		document.body.style.overflow = 'hidden';
		box.querySelector('.agarwal-lb__close').focus();
	}

	function close() {
		box.hidden = true;
		document.body.style.overflow = '';
		if (opener) {
			opener.focus();
		}
	}

	links.forEach(function (a, i) {
		a.addEventListener('click', function (e) {
			e.preventDefault();
			open(i);
		});
	});

	box.querySelector('.agarwal-lb__close').addEventListener('click', close);
	box.querySelector('.agarwal-lb__prev').addEventListener('click', function () {
		show(current - 1);
	});
	box.querySelector('.agarwal-lb__next').addEventListener('click', function () {
		show(current + 1);
	});
	box.addEventListener('click', function (e) {
		if (e.target === box) {
			close();
		}
	});

	document.addEventListener('keydown', function (e) {
		if (box.hidden) {
			return;
		}
		if (e.key === 'Escape') {
			close();
		} else if (e.key === 'ArrowLeft') {
			show(current - 1);
		} else if (e.key === 'ArrowRight') {
			show(current + 1);
		}
	});

	var startX = null;
	box.addEventListener('touchstart', function (e) {
		startX = e.touches[0].clientX;
	}, { passive: true });
	box.addEventListener('touchend', function (e) {
		if (startX === null) {
			return;
		}
		var dx = e.changedTouches[0].clientX - startX;
		if (Math.abs(dx) > 50) {
			show(current + (dx < 0 ? 1 : -1));
		}
		startX = null;
	}, { passive: true });
})();
