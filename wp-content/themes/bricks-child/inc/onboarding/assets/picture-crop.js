/**
 * Profile-picture cropper. When a member picks a photo in any
 * `.agarwal-field--picture` file input (registration, profile edit, family
 * rows - including rows cloned later), a modal lets them crop it to a square.
 * The cropped JPEG is put back into the same file input, so the form submits
 * it exactly like a normal upload and the server-side code is unchanged.
 * Delegated listeners keep this working for dynamically added family rows.
 * Without Cropper.js (or File/DataTransfer support) the plain upload is used.
 */
( function () {
	'use strict';

	var OUTPUT_SIZE = 800;
	var modal = null;
	var cropper = null;
	var activeInput = null;
	var imageEl = null;

	function supported() {
		return !! ( window.Cropper && window.File && window.DataTransfer && HTMLCanvasElement.prototype.toBlob );
	}

	function buildModal() {
		modal = document.createElement( 'div' );
		modal.className = 'agarwal-crop-modal';
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );
		modal.setAttribute( 'aria-label', 'Crop your picture' );
		modal.hidden = true;
		modal.innerHTML =
			'<div class="agarwal-crop-modal__panel">' +
				'<h3 class="agarwal-crop-modal__title">Crop your picture</h3>' +
				'<p class="agarwal-crop-modal__hint">Drag to move, scroll or pinch to zoom.</p>' +
				'<div class="agarwal-crop-modal__stage"><img alt=""></div>' +
				'<div class="agarwal-crop-modal__actions">' +
					'<button type="button" class="agarwal-crop-modal__btn agarwal-crop-modal__btn--ghost" data-crop="cancel">Cancel</button>' +
					'<button type="button" class="agarwal-crop-modal__btn" data-crop="apply">Use this picture</button>' +
				'</div>' +
			'</div>';
		document.body.appendChild( modal );
		imageEl = modal.querySelector( 'img' );

		modal.addEventListener( 'click', function ( e ) {
			var action = e.target.getAttribute && e.target.getAttribute( 'data-crop' );
			if ( 'apply' === action ) {
				apply();
			} else if ( 'cancel' === action || e.target === modal ) {
				cancel();
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && modal && ! modal.hidden ) {
				cancel();
			}
		} );
	}

	function close() {
		if ( cropper ) {
			cropper.destroy();
			cropper = null;
		}
		if ( imageEl.src ) {
			URL.revokeObjectURL( imageEl.src );
			imageEl.removeAttribute( 'src' );
		}
		modal.hidden = true;
		document.documentElement.classList.remove( 'agarwal-crop-open' );
		activeInput = null;
	}

	function cancel() {
		if ( activeInput ) {
			activeInput.value = '';
		}
		close();
	}

	function setPreview( input, blob ) {
		var field = input.closest( '.agarwal-field--picture' );
		if ( ! field ) {
			return;
		}
		var img = field.querySelector( '.agarwal-picture-preview' );
		if ( ! img ) {
			img = document.createElement( 'img' );
			img.className = 'agarwal-picture-preview';
			img.alt = '';
			img.width = 64;
			img.height = 64;
			field.insertBefore( img, input );
		}
		img.src = URL.createObjectURL( blob );
	}

	function apply() {
		if ( ! cropper || ! activeInput ) {
			return;
		}
		var input = activeInput;
		var canvas = cropper.getCroppedCanvas( {
			width: OUTPUT_SIZE,
			height: OUTPUT_SIZE,
			fillColor: '#ffffff',
			imageSmoothingQuality: 'high'
		} );
		if ( ! canvas ) {
			cancel();
			return;
		}
		canvas.toBlob( function ( blob ) {
			if ( ! blob ) {
				cancel();
				return;
			}
			var file = new File( [ blob ], 'profile-picture.jpg', { type: 'image/jpeg' } );
			var dt = new DataTransfer();
			dt.items.add( file );
			input.files = dt.files;
			setPreview( input, blob );
			close();
		}, 'image/jpeg', 0.9 );
	}

	document.addEventListener( 'change', function ( e ) {
		var input = e.target;
		if ( ! input.matches || ! input.matches( '.agarwal-field--picture input[type="file"]' ) ) {
			return;
		}
		if ( ! input.files || ! input.files[ 0 ] || ! supported() ) {
			return;
		}
		if ( ! /^image\//.test( input.files[ 0 ].type ) ) {
			return;
		}
		if ( ! modal ) {
			buildModal();
		}
		activeInput = input;
		imageEl.src = URL.createObjectURL( input.files[ 0 ] );
		modal.hidden = false;
		document.documentElement.classList.add( 'agarwal-crop-open' );

		cropper = new window.Cropper( imageEl, {
			aspectRatio: 1,
			viewMode: 1,
			dragMode: 'move',
			autoCropArea: 1,
			background: false,
			guides: false,
			center: false,
			highlight: false,
			cropBoxMovable: false,
			cropBoxResizable: false,
			toggleDragModeOnDblclick: false
		} );
		modal.querySelector( '[data-crop="apply"]' ).focus();
	} );
}() );
