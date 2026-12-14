/**
 * Family step: one repeatable "family member" block, no upper bound.
 *
 * The server renders at least one real row plus a hidden
 * `.agarwal-family-member-row--template`. "+ Add Another Family Member"
 * clones the template, rewrites its field names from the `__INDEX__`
 * placeholder to the next free index, and inserts it before the template.
 * "Remove" drops a row; the last remaining row is cleared rather than
 * removed so the form is never left with zero members.
 * Vanilla JS, no jQuery dependency.
 */
document.addEventListener( 'DOMContentLoaded', function () {
	document.querySelectorAll( '.agarwal-family-members' ).forEach( function ( wrap ) {
		var template = wrap.querySelector( '.agarwal-family-member-row--template' );
		var addBtn = wrap.querySelector( '.agarwal-add-member' );
		// Edit forms have neither a template nor an add button; the field toggles below still apply.

		// Statuses with no industry (keep in step with Agarwal_Profile_Fields::NO_INDUSTRY_STATUSES).
		var NO_INDUSTRY = [ 'student', 'homemaker', 'not_in_school' ];

		// Current Status drives the work fields in each row: Designation only for a
		// Salaried Professional, no Industry for a Student, Homemaker or child not yet in school.
		function applyStatus( row ) {
			var status = row.querySelector( '.agarwal-family-status' );
			var value = status ? status.value : '';
			var designation = row.querySelector( '.agarwal-family-designation' );
			var industry = row.querySelector( '.agarwal-family-industry' );
			if ( designation ) {
				designation.style.display = 'salaried' === value ? '' : 'none';
			}
			if ( industry ) {
				// No industry to give: a student, a homemaker, a child not yet in school.
				industry.style.display = NO_INDUSTRY.indexOf( value ) !== -1 ? 'none' : '';
			}
		}

		wrap.addEventListener( 'change', function ( e ) {
			var status = e.target.closest( '.agarwal-family-status' );
			if ( status && wrap.contains( status ) ) {
				applyStatus( status.closest( '.agarwal-family-member-row' ) );
			}
		} );

		// Picking a relationship pre-selects the gender it implies (still editable).
		var RELATION_GENDER = { husband: 'male', son: 'male', father: 'male', wife: 'female', daughter: 'female', mother: 'female' };
		// Email and Mobile Number are optional for a Son or Daughter: hide their " *".
		function applyContactRequired( row ) {
			var relation = row.querySelector( '.agarwal-family-relation' );
			var isChild = relation && ( 'son' === relation.value || 'daughter' === relation.value );
			row.querySelectorAll( '.agarwal-family-contact-req' ).forEach( function ( mark ) {
				mark.style.display = isChild ? 'none' : '';
			} );
			// Child-only statuses ("Not yet in school") are offered for a Son or Daughter only.
			row.querySelectorAll( 'option[data-child-only]' ).forEach( function ( option ) {
				option.hidden = ! isChild;
				option.disabled = ! isChild;
				if ( ! isChild && option.selected ) {
					option.parentNode.value = '';
					applyStatus( row );
				}
			} );
		}

		wrap.addEventListener( 'change', function ( e ) {
			var relation = e.target.closest( '.agarwal-family-relation' );
			if ( ! relation || ! wrap.contains( relation ) ) {
				return;
			}
			applyContactRequired( relation.closest( '.agarwal-family-member-row' ) );
			var row = relation.closest( '.agarwal-family-member-row' );
			var gender = row ? row.querySelector( '.agarwal-family-gender' ) : null;
			if ( gender && RELATION_GENDER[ relation.value ] ) {
				gender.value = RELATION_GENDER[ relation.value ];
			}
		} );

		function realRows() {
			return wrap.querySelectorAll( '.agarwal-family-member-row:not(.agarwal-family-member-row--template)' );
		}

		function nextIndex() {
			var n = parseInt( wrap.getAttribute( 'data-next-index' ), 10 );
			if ( isNaN( n ) ) {
				n = realRows().length;
			}
			wrap.setAttribute( 'data-next-index', n + 1 );
			return n;
		}

		function refreshRemoveState() {
			var only = realRows().length <= 1;
			realRows().forEach( function ( row ) {
				var btn = row.querySelector( '.agarwal-remove-member' );
				if ( btn ) {
					btn.style.display = only ? 'none' : '';
				}
			} );
		}

		if ( addBtn && template ) {
		addBtn.addEventListener( 'click', function () {
			var clone = template.cloneNode( true );
			clone.classList.remove( 'agarwal-family-member-row--template' );

			var index = nextIndex();
			clone.querySelectorAll( '[name]' ).forEach( function ( el ) {
				el.setAttribute( 'name', el.getAttribute( 'name' ).replace( '__INDEX__', index ) );
				el.disabled = false;
			} );

			wrap.insertBefore( clone, template );
			refreshRemoveState();
		} );
		}

		wrap.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '.agarwal-remove-member' );
			if ( ! btn || ! wrap.contains( btn ) ) {
				return;
			}
			var row = btn.closest( '.agarwal-family-member-row' );
			if ( ! row || row.classList.contains( 'agarwal-family-member-row--template' ) ) {
				return;
			}

			if ( realRows().length > 1 ) {
				row.remove();
			} else {
				row.querySelectorAll( 'input, select' ).forEach( function ( el ) {
					el.value = '';
					el.readOnly = false;
				} );
				applyStatus( row );
				applyContactRequired( row );
			}
			refreshRemoveState();
		} );

		refreshRemoveState();
	} );
} );

/**
 * Dev-only "Generate dummy data" buttons (Info / Family steps). The PHP
 * side only ever renders these when wp_get_environment_type() !==
 * 'production', so this code is inert in production even though the file
 * still ships there. Fills the CURRENT step's real fields with realistic
 * fake values, then the tester still submits normally — through real
 * validation, not a bypass. The OTP step has no fill button: its dev code
 * is already printed directly on the page (nothing to fill locally).
 */
document.addEventListener( 'DOMContentLoaded', function () {
	var FIRST_NAMES = [ 'Aarav', 'Rohit', 'Priya', 'Ananya', 'Vikram', 'Neha', 'Karan', 'Isha', 'Aditya', 'Simran' ];
	var LAST_NAMES = [ 'Agarwal', 'Bansal', 'Goyal', 'Jindal', 'Mittal', 'Singhal', 'Tayal', 'Garg', 'Nagal', 'Kansal' ];
	var CITIES = [ 'Jaipur', 'Kanpur', 'Agra', 'Meerut', 'Bikaner', 'Alwar', 'Ajmer', 'Kota' ];
	var COMPANIES = [ 'Al Futtaim Trading', 'Emaar Properties', 'DP World', 'Al Ghurair Group', 'Landmark Group' ];
	var DESIGNATIONS = [ 'Sales Manager', 'Software Engineer', 'Accountant', 'Operations Head', 'Business Owner' ];

	function pick( arr ) {
		return arr[ Math.floor( Math.random() * arr.length ) ];
	}

	function randomDigits( n ) {
		var s = '';
		for ( var i = 0; i < n; i++ ) {
			s += Math.floor( Math.random() * 10 );
		}
		return s;
	}

	function pad2( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}

	function randomDob() {
		var year = 1965 + Math.floor( Math.random() * 40 );
		var month = pad2( 1 + Math.floor( Math.random() * 12 ) );
		var day = pad2( 1 + Math.floor( Math.random() * 28 ) );
		return year + '-' + month + '-' + day;
	}

	function fireInput( el ) {
		el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	}

	function fillSelect( select ) {
		var options = Array.prototype.filter.call( select.options, function ( o ) {
			return '' !== o.value;
		} );
		if ( options.length ) {
			select.value = pick( options ).value;
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	function fillTextLike( el, value ) {
		if ( ! el || el.disabled ) {
			return;
		}
		el.value = value;
		fireInput( el );
	}

	/** Realistic value per known "Your Information" field key; a sensible generic fallback otherwise. */
	function infoValueFor( key ) {
		switch ( key ) {
			case 'mobile_number':
			case 'whatsapp_number':
			case 'alternate_contact':
			case 'emergency_contact_number':
				return '05' + randomDigits( 8 );
			case 'date_of_birth':
				return randomDob();
			case 'native_city':
				return pick( CITIES );
			case 'company_name':
				return pick( COMPANIES );
			case 'designation_role':
				return pick( DESIGNATIONS );
			case 'linkedin_url':
				return 'https://www.linkedin.com/in/' + pick( FIRST_NAMES ).toLowerCase() + randomDigits( 3 );
			case 'uae_address':
				return 'Building ' + ( 1 + Math.floor( Math.random() * 40 ) ) + ', Al Nahda, Dubai, UAE';
			case 'emergency_contact_name':
				return pick( FIRST_NAMES ) + ' ' + pick( LAST_NAMES );
			case 'hobbies':
				return 'Reading, cricket, community volunteering';
			default:
				return 'Sample ' + key.replace( /_/g, ' ' );
		}
	}

	function fillInfoStep() {
		document.querySelectorAll( '[id^="agarwal_info_"]' ).forEach( function ( el ) {
			var key = el.id.replace( 'agarwal_info_', '' );
			if ( 'SELECT' === el.tagName ) {
				fillSelect( el );
				return;
			}
			fillTextLike( el, infoValueFor( key ) );
		} );
	}

	function fillFamilyStep() {
		document.querySelectorAll( '.agarwal-family-member-row:not(.agarwal-family-member-row--template)' ).forEach( function ( row ) {
			fillTextLike( row.querySelector( '[name$="[first_name]"]' ), pick( FIRST_NAMES ) );
			fillTextLike( row.querySelector( '[name$="[last_name]"]' ), pick( LAST_NAMES ) );
			fillTextLike( row.querySelector( '[name$="[email]"]' ), 'family' + randomDigits( 5 ) + '@example.com' );
			fillTextLike( row.querySelector( '[name$="[mobile_number]"]' ), '05' + randomDigits( 8 ) );
			fillTextLike( row.querySelector( '[name$="[dob]"]' ), randomDob() );

			var relation = row.querySelector( '[name$="[relation]"]' );
			if ( relation && ! relation.disabled ) {
				fillSelect( relation );
			}
		} );
	}

	document.querySelectorAll( '[data-agarwal-dev-fill]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var scope = button.getAttribute( 'data-agarwal-dev-fill' );
			if ( 'info' === scope ) {
				fillInfoStep();
			} else if ( 'family' === scope ) {
				fillFamilyStep();
			}
		} );
	} );
} );

/**
 * Conditional "Your Information" fields: show Designation/Role only for a
 * Salaried Professional, and mark Industry required for a Business Owner.
 * The rules live in Agarwal_Profile_Fields (`show_if` / `required_if`) and
 * arrive as data-* attributes; the server re-checks everything on save.
 */
document.addEventListener( 'DOMContentLoaded', function () {
	document.querySelectorAll( 'form' ).forEach( function ( form ) {
		if ( ! form.querySelector( '[data-show-if], [data-hide-if], [data-required-if]' ) ) {
			return;
		}

		function currentValue( key ) {
			var el = form.querySelector( '[name="agarwal_info[' + key + ']"]' );
			return el ? el.value : '';
		}

		function ruleMet( rule ) {
			return Object.keys( rule ).every( function ( key ) {
				return rule[ key ].indexOf( currentValue( key ) ) !== -1;
			} );
		}

		function update() {
			form.querySelectorAll( '[data-show-if], [data-hide-if]' ).forEach( function ( field ) {
				var show = field.getAttribute( 'data-show-if' );
				var hide = field.getAttribute( 'data-hide-if' );
				var visible = ( ! show || ruleMet( JSON.parse( show ) ) ) && ( ! hide || ! ruleMet( JSON.parse( hide ) ) );
				field.style.display = visible ? '' : 'none';
			} );
			form.querySelectorAll( '[data-required-if]' ).forEach( function ( field ) {
				var marker = field.querySelector( '.agarwal-req' );
				if ( marker ) {
					var on = ruleMet( JSON.parse( field.getAttribute( 'data-required-if' ) ) ) && 'none' !== field.style.display;
					marker.style.display = on ? '' : 'none';
				}
			} );
		}

		form.addEventListener( 'change', update );
		update();
	} );
} );

/**
 * Edit Profile page: "your details", each family member's Edit form and the
 * "add a family member" form are independent forms, so submitting one throws
 * away anything typed in another. Warn first. A form counts as changed when its
 * current values differ from how it looked on load (empty values and the hidden
 * clone-source row are ignored), so typing then deleting, or opening an empty
 * extra row, never triggers the warning.
 */
document.addEventListener( 'DOMContentLoaded', function () {
	var page = document.querySelector( '.agarwal-edit-profile' );
	if ( ! page ) {
		return;
	}

	var message = page.getAttribute( 'data-unsaved-message' ) || '';
	var leaving = false;

	function snapshot( form ) {
		var parts = [];
		new FormData( form ).forEach( function ( value, key ) {
			if ( value instanceof File ) {
				if ( ! value.size ) {
					return;
				}
				value = value.name + ':' + value.size;
			} else if ( '' === value ) {
				return;
			}
			parts.push( key + '=' + value );
		} );
		return parts.sort().join( '&' );
	}

	var guarded = Array.prototype.map.call( page.querySelectorAll( 'form' ), function ( form ) {
		return { form: form, initial: snapshot( form ) };
	} );

	function changedForms( except ) {
		return guarded.filter( function ( g ) {
			return g.form !== except && snapshot( g.form ) !== g.initial;
		} );
	}

	guarded.forEach( function ( g ) {
		g.form.addEventListener( 'submit', function ( e ) {
			if ( changedForms( g.form ).length && ! window.confirm( message ) ) {
				e.preventDefault();
				return;
			}
			leaving = true;
		} );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( leaving || ! changedForms( null ).length ) {
			return;
		}
		e.preventDefault();
		e.returnValue = '';
	} );
} );
