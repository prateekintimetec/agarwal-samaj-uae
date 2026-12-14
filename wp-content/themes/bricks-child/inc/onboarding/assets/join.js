/**
 * Open registration entry form: name + email + WhatsApp-verified mobile,
 * then "Continue Registration". Talks to admin-post.php JSON endpoints
 * (see Agarwal_Request_Form). Changing the mobile number after verifying
 * throws the verification away, so the verified number is always the one
 * that gets submitted. Vanilla JS.
 */
document.addEventListener( 'DOMContentLoaded', function () {
	var form = document.querySelector( '.agarwal-join-form' );
	if ( ! form ) {
		return;
	}

	// WhatsApp verification switched off: the number is just typed in (no code step).
	var whatsapp = '0' !== form.getAttribute( 'data-whatsapp' );
	var url = form.getAttribute( 'action' );
	var nonce = form.querySelector( '.agarwal-join__nonce' ).value;
	var tokenEl = form.querySelector( '.agarwal-join__token' );
	var phoneEl = form.querySelector( '#agarwal_join_phone' );
	var codeEl = form.querySelector( '#agarwal_join_code' );
	var sendBtn = form.querySelector( '.agarwal-join__send' );
	var verifyBtn = form.querySelector( '.agarwal-join__verify' );
	var verifyRow = form.querySelector( '.agarwal-join__verify-row' );
	var statusEl = form.querySelector( '.agarwal-join__status' );
	var continueBtn = form.querySelector( '.agarwal-join__continue' );
	var phoneField = form.querySelector( '.agarwal-join__phone-field' );
	var errorEl = document.querySelector( '.agarwal-join__error' );
	var verifiedPhone = '';

	function post( action, params ) {
		var body = new URLSearchParams( params );
		body.set( 'action', action );
		body.set( '_wpnonce', nonce );
		return fetch( url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			credentials: 'same-origin',
			body: body.toString(),
		} ).then( function ( r ) {
			return r.json();
		} );
	}

	function setStatus( text, isError ) {
		statusEl.textContent = text;
		statusEl.classList.toggle( 'agarwal-family-otp__status--error', !! isError );
	}

	function showError( text ) {
		if ( ! errorEl ) {
			return;
		}
		errorEl.textContent = text || '';
		errorEl.style.display = text ? '' : 'none';
	}

	function message( res, fallback ) {
		return ( res && res.data && res.data.message ) || fallback;
	}

	function resetVerification() {
		verifiedPhone = '';
		tokenEl.value = '';
		continueBtn.disabled = true;
		phoneField.classList.remove( 'agarwal-family-otp--verified' );
		sendBtn.style.display = '';
	}

	if ( whatsapp ) {
	phoneEl.addEventListener( 'input', function () {
		if ( verifiedPhone && phoneEl.value.trim() !== verifiedPhone ) {
			resetVerification();
			verifyRow.style.display = 'none';
			setStatus( '', false );
		}
	} );

	sendBtn.addEventListener( 'click', function () {
		var phone = phoneEl.value.trim();
		showError( '' );
		if ( ! phone ) {
			setStatus( 'Please enter your mobile number first.', true );
			return;
		}

		sendBtn.disabled = true;
		setStatus( 'Sending code…', false );

		post( 'agarwal_join_send_code', { phone: phone } ).then( function ( res ) {
			sendBtn.disabled = false;
			if ( ! res.success ) {
				setStatus( message( res, 'Could not send the code.' ), true );
				return;
			}
			verifyRow.style.display = '';
			sendBtn.textContent = 'Resend Code';
			setStatus(
				res.data && res.data.dev_code
					? 'Code sent. Dev hint: ' + res.data.dev_code + ' (no real WhatsApp message sent).'
					: message( res, 'A verification code has been sent to your WhatsApp.' ),
				false
			);
			codeEl.focus();
		} ).catch( function () {
			sendBtn.disabled = false;
			setStatus( 'Could not send the code. Please try again.', true );
		} );
	} );

	verifyBtn.addEventListener( 'click', function () {
		var phone = phoneEl.value.trim();
		var code = codeEl.value.trim();
		showError( '' );
		if ( ! code ) {
			setStatus( 'Please enter the verification code.', true );
			return;
		}

		verifyBtn.disabled = true;
		setStatus( 'Verifying…', false );

		post( 'agarwal_join_verify_code', { phone: phone, code: code } ).then( function ( res ) {
			verifyBtn.disabled = false;
			if ( ! res.success ) {
				setStatus( message( res, 'That code is incorrect.' ), true );
				return;
			}
			verifiedPhone = phone;
			tokenEl.value = res.data.token;
			continueBtn.disabled = false;
			verifyRow.style.display = 'none';
			sendBtn.style.display = 'none';
			phoneField.classList.add( 'agarwal-family-otp--verified' );
			setStatus( 'Verified ✓', false );
		} ).catch( function () {
			verifyBtn.disabled = false;
			setStatus( 'Could not verify the code. Please try again.', true );
		} );
	} );

	}

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		showError( '' );

		var emailVal = form.querySelector( '#agarwal_join_email' ).value.trim();
		var emailConfirm = form.querySelector( '#agarwal_join_email_confirm' ).value.trim();
		if ( emailVal.toLowerCase() !== emailConfirm.toLowerCase() ) {
			showError( "The two email addresses don't match. Please check for typos." );
			return;
		}

		if ( whatsapp && ! tokenEl.value ) {
			showError( 'Please verify your mobile number first.' );
			return;
		}

		if ( ! whatsapp && ! phoneEl.value.trim() ) {
			showError( 'Please enter your mobile number.' );
			return;
		}

		continueBtn.disabled = true;
		continueBtn.textContent = 'Please wait…';

		post( 'agarwal_join_submit', {
			first_name: form.querySelector( '#agarwal_join_first_name' ).value.trim(),
			last_name: form.querySelector( '#agarwal_join_last_name' ).value.trim(),
			email: form.querySelector( '#agarwal_join_email' ).value.trim(),
			phone: whatsapp ? verifiedPhone : phoneEl.value.trim(),
			token: tokenEl.value,
		} ).then( function ( res ) {
			if ( res.success && res.data && res.data.redirect ) {
				window.location.href = res.data.redirect;
				return;
			}
			continueBtn.disabled = false;
			continueBtn.textContent = 'Continue Registration';
			showError( message( res, 'Something went wrong. Please try again.' ) );
			if ( whatsapp && res && res.data && 'phone_not_verified' === res.data.code ) {
				resetVerification();
			}
			window.scrollTo( { top: errorEl ? errorEl.getBoundingClientRect().top + window.pageYOffset - 100 : 0, behavior: 'smooth' } );
		} ).catch( function () {
			continueBtn.disabled = false;
			continueBtn.textContent = 'Continue Registration';
			showError( 'Something went wrong. Please try again.' );
		} );
	} );
} );
