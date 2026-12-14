<?php
/**
 * Reports: wp-admin screen, filter form, results table and export handlers
 * for Membership Reports (Module F).
 *
 * Admin-only (`manage_options`). Access is enforced here AND, independently,
 * in Agarwal_Reports_Query — a non-admin hitting the export URL directly gets
 * nothing. Every CSV / PDF export writes an audit row via
 * agarwal_log_activity('reports', 'export', …); on-screen viewing/filtering is
 * not logged (not an extraction).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Reports_Admin {

	const CAPABILITY = 'manage_options';
	const PAGE_SLUG  = 'agarwal-reports';
	const NONCE      = 'agarwal_reports_export';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		// Export runs before any admin HTML is sent.
		add_action( 'admin_init', array( __CLASS__, 'maybe_handle_export' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function register_menu() {
		add_menu_page(
			__( 'Membership Reports', 'bricks-child' ),
			__( 'Reports', 'bricks-child' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-chart-bar',
			28
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}

		$uri = get_stylesheet_directory_uri() . '/inc/reports/assets';
		$dir = get_stylesheet_directory() . '/inc/reports/assets';

		// Select2 — vendored locally (no CDN: WP-admin CSP + offline dev).
		wp_enqueue_style(
			'agarwal-select2',
			$uri . '/select2/select2.min.css',
			array(),
			'4.0.13'
		);
		wp_enqueue_script(
			'agarwal-select2',
			$uri . '/select2/select2.min.js',
			array( 'jquery' ),
			'4.0.13',
			true
		);

		wp_enqueue_style(
			'agarwal-reports',
			$uri . '/reports.css',
			array( 'agarwal-select2' ),
			file_exists( $dir . '/reports.css' ) ? (string) filemtime( $dir . '/reports.css' ) : '1.1.0'
		);

		// Turn every .agarwal-reports-multi <select multiple> into a searchable
		// tag box so the filters read as proper dropdowns, not a resized list.
		$placeholder = esc_js( __( 'Any', 'bricks-child' ) );
		wp_add_inline_script(
			'agarwal-select2',
			'jQuery(function($){$(".agarwal-reports-multi").select2({width:"100%",placeholder:"' . $placeholder . '",allowClear:true});});'
		);
	}

	/* ------------------------------------------------------------------ *
	 * Export
	 * ------------------------------------------------------------------ */

	public static function maybe_handle_export() {
		if ( ! isset( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] || empty( $_GET['agarwal_report_export'] ) ) {
			return;
		}

		$format = sanitize_key( wp_unslash( $_GET['agarwal_report_export'] ) );
		if ( ! in_array( $format, array( 'csv', 'pdf' ), true ) ) {
			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to export membership reports.', 'bricks-child' ), 403 );
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? wp_unslash( $_GET['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_die( esc_html__( 'Security check failed. Please reload the reports page and try again.', 'bricks-child' ), 403 );
		}

		// sanitize_filters() unslashes + whitelists every field it reads.
		$filters = Agarwal_Reports_Fields::sanitize_filters( (array) $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$opts    = self::sort_opts_from_request();

		$rows = Agarwal_Reports_Query::export_rows( $filters, $opts );
		if ( is_wp_error( $rows ) ) {
			wp_die( esc_html( $rows->get_error_message() ), 403 );
		}

		$columns = Agarwal_Reports_Fields::columns();

		agarwal_log_activity(
			'reports',
			'export',
			array(
				'object_type' => 'membership_report',
				'description' => sprintf(
					'Membership report exported as %s (%d row(s), scope: %s)',
					strtoupper( $format ),
					count( $rows ),
					$filters['scope']
				),
				'meta'        => array(
					'format'         => $format,
					'row_count'      => count( $rows ),
					'filter_summary' => self::filter_summary( $filters ),
				),
			)
		);

		if ( 'csv' === $format ) {
			Agarwal_Reports_Export::send_csv( $rows, $columns, 'membership-report' );
		}

		Agarwal_Reports_Export::render_print_page(
			$rows,
			$columns,
			array(
				'title'          => __( 'Agarwal Samaj — Membership Report', 'bricks-child' ),
				'generated_at'   => current_time( 'mysql' ),
				'total'          => count( $rows ),
				'filter_summary' => self::filter_summary( $filters ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Screen
	 * ------------------------------------------------------------------ */

	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bricks-child' ) );
		}

		// sanitize_filters() unslashes + whitelists every field it reads.
		$filters = Agarwal_Reports_Fields::sanitize_filters( (array) $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$opts    = self::sort_opts_from_request();
		$opts['page']     = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$opts['per_page'] = Agarwal_Reports_Query::DEFAULT_PER_PAGE;

		$result = Agarwal_Reports_Query::run( $filters, $opts );

		echo '<div class="wrap agarwal-reports">';
		echo '<h1>' . esc_html__( 'Membership Reports', 'bricks-child' ) . '</h1>';

		echo '<p class="description">' . esc_html__(
			'Filter the membership base and export the result as CSV or a print-ready PDF. One row per covered person by default; switch the row model below for one row per household.',
			'bricks-child'
		) . '</p>';

		self::render_filter_form( $filters, $opts );

		if ( is_wp_error( $result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $result->get_error_message() ) . '</p></div></div>';
			return;
		}

		self::render_results( $result, $filters, $opts );

		echo '</div>';
	}

	private static function render_filter_form( array $f, array $opts ) {
		$action = admin_url( 'admin.php' );
		?>
		<form method="get" action="<?php echo esc_url( $action ); ?>" class="agarwal-reports-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
			<input type="hidden" name="orderby" value="<?php echo esc_attr( $opts['orderby'] ); ?>">
			<input type="hidden" name="order" value="<?php echo esc_attr( $opts['order'] ); ?>">

			<div class="agarwal-reports-grid">
				<?php
				self::field_multi( __( 'Membership status', 'bricks-child' ), 'membership_status', Agarwal_Reports_Fields::membership_statuses(), $f['membership_status'] );
				self::field_multi( __( 'Plan', 'bricks-child' ), 'plan', Agarwal_Reports_Fields::plans(), $f['plan'] );
				self::field_select( __( 'Auto-renew', 'bricks-child' ), 'auto_renew', array( 'yes' => __( 'On', 'bricks-child' ), 'no' => __( 'Off / none', 'bricks-child' ) ), $f['auto_renew'] );
				self::field_date_range( __( 'Membership started', 'bricks-child' ), 'start_date_from', 'start_date_to', $f );
				self::field_date_range( __( 'Renews / expires', 'bricks-child' ), 'end_date_from', 'end_date_to', $f );
				self::field_multi( __( 'Emirate of residence', 'bricks-child' ), 'uae_emirate', Agarwal_Reports_Fields::emirates(), $f['uae_emirate'] );
				self::field_multi( __( 'Native state (India)', 'bricks-child' ), 'native_state', Agarwal_Reports_Fields::india_states(), $f['native_state'] );
				self::field_text( __( 'Native city contains', 'bricks-child' ), 'native_city', $f['native_city'] );
				self::field_multi( __( 'Gotra', 'bricks-child' ), 'gotra', Agarwal_Reports_Fields::gotras(), $f['gotra'] );
				self::field_multi( __( 'Current status / occupation', 'bricks-child' ), 'current_status', Agarwal_Reports_Fields::current_statuses(), $f['current_status'] );
				// Gender is single-select — filtering by "male OR female" is the
				// same as no filter, so multi-select added nothing here.
				self::field_select( __( 'Gender', 'bricks-child' ), 'gender', Agarwal_Reports_Fields::genders(), $f['gender'][0] ?? '' );
				self::field_int_range( __( 'Age (years)', 'bricks-child' ), 'age_min', 'age_max', $f );
				self::field_multi( __( 'Family relation', 'bricks-child' ), 'relation', Agarwal_Reports_Fields::relations(), $f['relation'] );
				self::field_int_range( __( 'Family size', 'bricks-child' ), 'family_size_min', 'family_size_max', $f );
				self::field_date_range( __( 'Request approved', 'bricks-child' ), 'approved_from', 'approved_to', $f );
				self::field_select( __( 'Account activation', 'bricks-child' ), 'activation_status', Agarwal_Reports_Fields::activation_statuses(), $f['activation_status'] );
				self::field_text( __( 'Name / email contains', 'bricks-child' ), 'search', $f['search'] );
				self::field_select( __( 'Row model', 'bricks-child' ), 'scope', Agarwal_Reports_Fields::scopes(), $f['scope'], false );
				?>
			</div>

			<p class="agarwal-reports-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Apply filters', 'bricks-child' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="button"><?php esc_html_e( 'Reset', 'bricks-child' ); ?></a>
			</p>
		</form>
		<?php
	}

	private static function render_results( array $result, array $f, array $opts ) {
		$columns = Agarwal_Reports_Fields::columns();
		$rows    = $result['rows'];
		$total   = $result['total'];

		$export_base = add_query_arg(
			array_merge(
				self::query_args_from_filters( $f ),
				array(
					'page'     => self::PAGE_SLUG,
					'orderby'  => $opts['orderby'],
					'order'    => $opts['order'],
					'_wpnonce' => wp_create_nonce( self::NONCE ),
				)
			),
			admin_url( 'admin.php' )
		);

		echo '<div class="agarwal-reports-summary">';
		printf(
			'<span class="agarwal-reports-count">%s</span>',
			esc_html( sprintf( _n( '%s member matches', '%s members match', $total, 'bricks-child' ), number_format_i18n( $total ) ) )
		);
		if ( $total > 0 ) {
			printf(
				' <a class="button" href="%s">%s</a> <a class="button" target="_blank" rel="noopener" href="%s">%s</a>',
				esc_url( add_query_arg( 'agarwal_report_export', 'csv', $export_base ) ),
				esc_html__( 'Export CSV', 'bricks-child' ),
				esc_url( add_query_arg( 'agarwal_report_export', 'pdf', $export_base ) ),
				esc_html__( 'Print / Save as PDF', 'bricks-child' )
			);
		}
		echo '</div>';

		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No members match these filters.', 'bricks-child' ) . '</p>';
			return;
		}

		$sortable = Agarwal_Reports_Fields::orderby_map();

		echo '<table class="widefat striped agarwal-reports-table"><thead><tr>';
		foreach ( $columns as $key => $label ) {
			if ( isset( $sortable[ $key ] ) ) {
				$next  = ( $opts['orderby'] === $key && 'asc' === $opts['order'] ) ? 'desc' : 'asc';
				$url   = add_query_arg(
					array_merge(
						self::query_args_from_filters( $f ),
						array( 'page' => self::PAGE_SLUG, 'orderby' => $key, 'order' => $next )
					),
					admin_url( 'admin.php' )
				);
				printf( '<th><a href="%s">%s</a></th>', esc_url( $url ), esc_html( $label ) );
			} else {
				printf( '<th>%s</th>', esc_html( $label ) );
			}
		}
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( array_keys( $columns ) as $key ) {
				printf( '<td>%s</td>', esc_html( Agarwal_Reports_Export::cell( $row, $key ) ) );
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		self::render_pagination( $result, $f, $opts );
	}

	private static function render_pagination( array $result, array $f, array $opts ) {
		if ( $result['pages'] < 2 ) {
			return;
		}

		$base = add_query_arg(
			array_merge(
				self::query_args_from_filters( $f ),
				array( 'page' => self::PAGE_SLUG, 'orderby' => $opts['orderby'], 'order' => $opts['order'] )
			),
			admin_url( 'admin.php' )
		);

		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo wp_kses_post(
			paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%', $base ),
					'format'    => '',
					'current'   => $result['page'],
					'total'     => $result['pages'],
					'prev_text' => '‹',
					'next_text' => '›',
				)
			)
		);
		echo '</div></div>';
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function sort_opts_from_request() {
		$map     = Agarwal_Reports_Fields::orderby_map();
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'name';
		$order   = ( isset( $_GET['order'] ) && 'desc' === strtolower( (string) wp_unslash( $_GET['order'] ) ) ) ? 'desc' : 'asc';
		return array(
			'orderby' => isset( $map[ $orderby ] ) ? $orderby : 'name',
			'order'   => $order,
		);
	}

	/** Flatten a normalised filter array back into GET-able query args. */
	private static function query_args_from_filters( array $f ) {
		$args = array();
		foreach ( $f as $key => $val ) {
			if ( is_array( $val ) ) {
				if ( $val ) {
					$args[ $key ] = array_values( $val );
				}
			} elseif ( '' !== (string) $val ) {
				$args[ $key ] = $val;
			}
		}
		return $args;
	}

	/** Human-readable list of the filters in effect, for the audit log + print header. */
	public static function filter_summary( array $f ) {
		$out    = array();
		$labels = array(
			'membership_status' => array( __( 'Membership status', 'bricks-child' ), Agarwal_Reports_Fields::membership_statuses() ),
			'plan'              => array( __( 'Plan', 'bricks-child' ), Agarwal_Reports_Fields::plans() ),
			'uae_emirate'       => array( __( 'Emirate', 'bricks-child' ), Agarwal_Reports_Fields::emirates() ),
			'native_state'      => array( __( 'Native state', 'bricks-child' ), Agarwal_Reports_Fields::india_states() ),
			'gotra'             => array( __( 'Gotra', 'bricks-child' ), Agarwal_Reports_Fields::gotras() ),
			'current_status'    => array( __( 'Current status', 'bricks-child' ), Agarwal_Reports_Fields::current_statuses() ),
			'gender'            => array( __( 'Gender', 'bricks-child' ), Agarwal_Reports_Fields::genders() ),
			'relation'          => array( __( 'Relation', 'bricks-child' ), Agarwal_Reports_Fields::relations() ),
		);

		foreach ( $labels as $key => $spec ) {
			if ( ! empty( $f[ $key ] ) ) {
				$vals = array_map(
					static function ( $v ) use ( $spec ) {
						return isset( $spec[1][ $v ] ) ? $spec[1][ $v ] : $v;
					},
					$f[ $key ]
				);
				$out[] = $spec[0] . ': ' . implode( ', ', $vals );
			}
		}

		$ranges = array(
			'start_date' => __( 'Started', 'bricks-child' ),
			'end_date'   => __( 'Renews/expires', 'bricks-child' ),
			'approved'   => __( 'Approved', 'bricks-child' ),
		);
		foreach ( array( 'start_date_from' => 'start_date', 'end_date_from' => 'end_date', 'approved_from' => 'approved' ) as $fkey => $grp ) {
			$tkey = str_replace( '_from', '_to', $fkey );
			if ( '' !== $f[ $fkey ] || '' !== $f[ $tkey ] ) {
				$out[] = sprintf( '%s: %s → %s', $ranges[ $grp ], $f[ $fkey ] ?: '…', $f[ $tkey ] ?: '…' );
			}
		}

		foreach ( array( 'age' => __( 'Age', 'bricks-child' ), 'family_size' => __( 'Family size', 'bricks-child' ) ) as $grp => $label ) {
			if ( '' !== $f[ $grp . '_min' ] || '' !== $f[ $grp . '_max' ] ) {
				$out[] = sprintf( '%s: %s–%s', $label, ( '' === $f[ $grp . '_min' ] ? '0' : $f[ $grp . '_min' ] ), ( '' === $f[ $grp . '_max' ] ? '∞' : $f[ $grp . '_max' ] ) );
			}
		}

		if ( '' !== $f['auto_renew'] ) {
			$out[] = __( 'Auto-renew', 'bricks-child' ) . ': ' . ( 'yes' === $f['auto_renew'] ? __( 'On', 'bricks-child' ) : __( 'Off / none', 'bricks-child' ) );
		}
		if ( '' !== $f['activation_status'] ) {
			$a = Agarwal_Reports_Fields::activation_statuses();
			$out[] = __( 'Account', 'bricks-child' ) . ': ' . ( $a[ $f['activation_status'] ] ?? $f['activation_status'] );
		}
		if ( '' !== $f['native_city'] ) {
			$out[] = __( 'Native city contains', 'bricks-child' ) . ': ' . $f['native_city'];
		}
		if ( '' !== $f['search'] ) {
			$out[] = __( 'Name/email contains', 'bricks-child' ) . ': ' . $f['search'];
		}

		$scopes = Agarwal_Reports_Fields::scopes();
		$out[]  = __( 'Row model', 'bricks-child' ) . ': ' . ( $scopes[ $f['scope'] ] ?? $f['scope'] );

		return $out;
	}

	/* -- form field renderers -- */

	private static function field_multi( $label, $name, array $options, array $selected ) {
		echo '<div class="agarwal-reports-field"><label>' . esc_html( $label ) . '</label>';
		if ( empty( $options ) ) {
			echo '<em class="agarwal-reports-empty">' . esc_html__( 'No options available', 'bricks-child' ) . '</em></div>';
			return;
		}
		printf( '<select name="%s[]" multiple size="%d" class="agarwal-reports-multi">', esc_attr( $name ), esc_attr( min( 6, max( 3, count( $options ) ) ) ) );
		foreach ( $options as $value => $text ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				in_array( (string) $value, array_map( 'strval', $selected ), true ) ? ' selected' : '',
				esc_html( $text )
			);
		}
		echo '</select></div>';
	}

	private static function field_select( $label, $name, array $options, $selected, $blank = true ) {
		echo '<div class="agarwal-reports-field"><label>' . esc_html( $label ) . '</label>';
		printf( '<select name="%s">', esc_attr( $name ) );
		if ( $blank ) {
			printf( '<option value="">%s</option>', esc_html__( 'Any', 'bricks-child' ) );
		}
		foreach ( $options as $value => $text ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				(string) $selected === (string) $value ? ' selected' : '',
				esc_html( $text )
			);
		}
		echo '</select></div>';
	}

	private static function field_text( $label, $name, $value ) {
		printf(
			'<div class="agarwal-reports-field"><label>%s</label><input type="text" name="%s" value="%s"></div>',
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( $value )
		);
	}

	private static function field_date_range( $label, $from, $to, array $f ) {
		printf(
			'<div class="agarwal-reports-field"><label>%s</label><span class="agarwal-reports-range">
				<input type="date" name="%s" value="%s"> <input type="date" name="%s" value="%s"></span></div>',
			esc_html( $label ),
			esc_attr( $from ),
			esc_attr( $f[ $from ] ),
			esc_attr( $to ),
			esc_attr( $f[ $to ] )
		);
	}

	private static function field_int_range( $label, $min, $max, array $f ) {
		printf(
			'<div class="agarwal-reports-field"><label>%s</label><span class="agarwal-reports-range">
				<input type="number" min="0" name="%s" value="%s" placeholder="%s"> <input type="number" min="0" name="%s" value="%s" placeholder="%s"></span></div>',
			esc_html( $label ),
			esc_attr( $min ),
			esc_attr( $f[ $min ] ),
			esc_attr__( 'min', 'bricks-child' ),
			esc_attr( $max ),
			esc_attr( $f[ $max ] ),
			esc_attr__( 'max', 'bricks-child' )
		);
	}
}
