/**
 * Event Gallery meta box: media-library picker, drag to reorder, remove.
 */
(function ($) {
	'use strict';

	$('[data-gallery-admin]').each(function () {
		var $box = $(this);
		var $input = $box.find('[data-ids]');
		var $list = $box.find('[data-list]');
		var $count = $box.find('[data-count]');
		var frame = null;

		function sync() {
			var ids = $list
				.children('li')
				.map(function () {
					return $(this).data('id');
				})
				.get();
			$input.val(ids.join(','));
			$count.text(ids.length ? ids.length + (ids.length === 1 ? ' photo' : ' photos') : '');
		}

		function addItem(attachment) {
			if ($list.children('li[data-id="' + attachment.id + '"]').length) {
				return;
			}
			var sizes = attachment.sizes || {};
			var src = (sizes.thumbnail || sizes.full || attachment).url;
			var $li = $('<li>').attr('data-id', attachment.id).data('id', attachment.id);
			$li.append($('<img>').attr('src', src).attr('alt', ''));
			$li.append($('<button type="button" class="agarwal-gal-admin__remove" data-remove aria-label="Remove photo">&times;</button>'));
			$list.append($li);
		}

		$list.sortable({ items: '> li', tolerance: 'pointer', update: sync });

		$list.on('click', '[data-remove]', function () {
			$(this).closest('li').remove();
			sync();
		});

		$box.find('[data-add]').on('click', function (e) {
			e.preventDefault();

			if (!frame) {
				frame = wp.media({
					title: window.agarwalGalleryAdmin.title,
					button: { text: window.agarwalGalleryAdmin.button },
					library: { type: 'image' },
					multiple: 'add'
				});

				frame.on('select', function () {
					frame.state().get('selection').each(function (model) {
						addItem(model.toJSON());
					});
					sync();
				});
			}

			frame.open();
		});

		sync();
	});
})(jQuery);
