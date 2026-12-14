<?php
/**
 * Admin Activity Log (Module 7) — wp-admin screen, filter form, list table
 * and CSV export handler.
 *
 * Admin-only (`manage_options`). Access is enforced here AND, independently,
 * in Agarwal_Audit_Log_Query — a non-admin hitting the export URL directly
 * gets nothing. The CSV export writes an audit row via
 * agarwal_log_activity('audit-log', 'export', …); viewing / filtering the log
 * on screen is NOT logged (consistent with Membership Reports — on-screen
 * viewing is not an extraction).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Log_Admin {

	const CAPABILITY = 'manage_options';
	const PAGE_SLUG  = 'agarwal-activity-log';
	const NONCE      = 'agarwal_audit_log_export';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		// Export must run before any admin HTML is sent.
		add_action( 'admin_init', array( __CLASS__, 'maybe_handle_export' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function register_menu() {
		add_menu_page(
			__( 'Activity Log', 'bricks-child' ),
			__( 'Activity Log', 'bricks-child' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-list-view',
			29
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'agarwal-audit-log',
			get_stylesheet_directory_uri() . '/inc/audit-log/assets/audit-log.css',
			array(),
			'1.0.0'
		);
	}

	/* ------------------------------------------------------------------ *
	 * Export
	 * ------------------------------------------------------------------ */

	public static function maybe_handle_export() {
		if ( ! isset( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] || empty( $_GET['agarwal_audit_export'] ) ) {
			return;
		}

		$format = sanitize_key( wp_unslash( $_GET['agarwal_audit_export'] ) );
		if ( 'csv' !== $format ) {
			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to export the activity log.', 'bricks-child' ), 403 );
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? wp_unslash( $_GET['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_die( esc_html__( 'Security check failed. Please reload the activity log and try again.', 'bricks-child' ), 403 );
		}

		$filters = Agarwal_Audit_Log_Query::sanitize_filters( (array) $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = ( isset( $_GET['order'] ) && 'asc' === strtolower( (string) wp_unslash( $_GET['order'] ) ) ) ? 'asc' : 'desc';

		$rows = Agarwal_Audit_Log_Query::export_rows( $filters, array( 'orderby' => 'timestamp', 'order' => $order ) );
		if ( is_wp_error( $rows ) ) {
			wp_die( esc_html( $rows->get_error_message() ), 403 );
		}

		$columns = Agarwal_Audit_Log_Export::columns();
		$summary = self::filter_summary( $filters );

		agarwal_log_activity(
			'audit-log',
			'export',
			array(
				'object_type' => 'audit_log',
				'description' => sprintf(
					/* translators: 1: export format, 2: row count, 3: filter summary. */
					__( 'Activity log exported as %1$s (%2$d row(s)); filters: %3$s', 'bricks-child' ),
					strtoupper( $format ),
					count( $rows ),
					'' !== $summary ? $summary : __( 'none', 'bricks-child' )
				),
				'meta'        => array(
					'format'         => $format,
					'row_count'      => count( $rows ),
					'filter_summary' => $summary,
				),
			)
		);

		Agarwal_Audit_Log_Export::send_csv( $rows, $columns, 'activity-log' );
	}

	/* ------------------------------------------------------------------ *
	 * Screen
	 * ------------------------------------------------------------------ */

	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bricks-child' ) );
		}

		$table = new Agarwal_Audit_Log_List_Table();
		$table->prepare_items();

		$filters = Agarwal_Audit_Log_Query::sanitize_filters( (array) $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = ( isset( $_GET['order'] ) && 'asc' === strtolower( (string) wp_unslash( $_GET['order'] ) ) ) ? 'asc' : 'desc';

		echo '<div class="wrap agarwal-audit-log">';
		echo '<h1>' . esc_html__( 'Activity Log', 'bricks-child' ) . '</h1>';
		echo '<p class="description">' . esc_html__(
			'A read-only record of admin-facing and state-changing actions across all modules. Filter the log and export the result as CSV. Exports are themselves logged; on-screen viewing is not.',
			'bricks-child'
		) . '</p>';

		self::render_filter_form( $filters );

		$export_url = self::export_url( $filters, $order );
		echo '<p class="agarwal-audit-actions">';
		printf(
			'<a class="button" href="%s">%s</a>',
			esc_url( $export_url ),
			esc_html__( 'Export CSV (current filters)', 'bricks-child' )
		);
		echo '</p>';

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		$table->display();
		echo '</form>';

		echo '</div>';
	}

	private static function render_filter_form( array $f ) {
		$action = admin_url( 'admin.php' );
		?>
		<form method="get" action="<?php echo esc_url( $action ); ?>" class="agarwal-audit-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">

			<div class="agarwal-audit-grid">
				<?php
				self::field_select(
					__( 'User', 'bricks-child' ),
					'actor',
					Agarwal_Audit_Log_Query::actors(),
					$f['actor']
				);
				self::field_select(
					__( 'Area', 'bricks-child' ),
					'module',
					self::labelize( Agarwal_Audit_Log_Query::distinct_modules(), 'module' ),
					$f['module']
				);
				self::field_select(
					__( 'Activity', 'bricks-child' ),
					'action',
					self::labelize( Agarwal_Audit_Log_Query::distinct_actions(), 'action' ),
					$f['action']
				);
				self::field_select(
					__( 'Related to', 'bricks-child' ),
					'object_type',
					self::labelize( Agarwal_Audit_Log_Query::distinct_object_types(), 'object_type' ),
					$f['object_type']
				);
				self::field_date_range( __( 'Date range', 'bricks-child' ), 'date_from', 'date_to', $f );
				self::field_text( __( 'Description contains', 'bricks-child' ), 's', $f['search'] );
				?>
			</div>

			<p class="agarwal-audit-filter-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Apply filters', 'bricks-child' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="button"><?php esc_html_e( 'Reset', 'bricks-child' ); ?></a>
			</p>
		</form>
		<?php
	}

	/** Build the nonce'd CSV export URL carrying the current filters + sort. */
	private static function export_url( array $f, $order ) {
		$args = array(
			'page'                 => self::PAGE_SLUG,
			'agarwal_audit_export' => 'csv',
			'order'                => 'asc' === $order ? 'asc' : 'desc',
			'_wpnonce'             => wp_create_nonce( self::NONCE ),
		);
		foreach ( $f as $key => $val ) {
			$out_key = 'search' === $key ? 's' : $key;
			if ( '' !== (string) $val ) {
				$args[ $out_key ] = $val;
			}
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Human-readable list of the filters in effect, for the audit log entry.
	 *
	 * @return string
	 */
	public static function filter_summary( array $raw ) {
		$f   = Agarwal_Audit_Log_Query::sanitize_filters( $raw );
		$out = array();

		if ( Agarwal_Audit_Log_Query::ACTOR_SYSTEM === $f['actor'] ) {
			$out[] = __( 'Actor', 'bricks-child' ) . ': ' . __( 'System', 'bricks-child' );
		} elseif ( '' !== $f['actor'] ) {
			$user  = get_userdata( (int) $f['actor'] );
			$out[] = __( 'Actor', 'bricks-child' ) . ': ' . ( $user ? $user->display_name . ' (#' . (int) $f['actor'] . ')' : '#' . (int) $f['actor'] );
		}
		if ( '' !== $f['module'] ) {
			$out[] = __( 'Module', 'bricks-child' ) . ': ' . $f['module'];
		}
		if ( '' !== $f['action'] ) {
			$out[] = __( 'Action', 'bricks-child' ) . ': ' . $f['action'];
		}
		if ( '' !== $f['object_type'] ) {
			$out[] = __( 'Object type', 'bricks-child' ) . ': ' . $f['object_type'];
		}
		if ( '' !== $f['date_from'] || '' !== $f['date_to'] ) {
			$out[] = sprintf(
				'%s: %s → %s',
				__( 'Date', 'bricks-child' ),
				$f['date_from'] ?: '…',
				$f['date_to'] ?: '…'
			);
		}
		if ( '' !== $f['search'] ) {
			$out[] = __( 'Description contains', 'bricks-child' ) . ': ' . $f['search'];
		}

		return implode( '; ', $out );
	}

	/* -- helpers -- */

	/**
	 * [ 'foo', 'bar' ] => [ 'foo' => 'Foo', 'bar' => 'Bar' ] for field_select() —
	 * the option VALUE stays the raw slug (so the filter still matches the DB),
	 * only the visible label is humanised.
	 *
	 * @param string $kind '' | 'module' | 'action' | 'object_type'
	 */
	private static function labelize( array $values, $kind = '' ) {
		$out = array();
		foreach ( $values as $v ) {
			$v = (string) $v;
			if ( class_exists( 'Agarwal_Audit_Log_Humanize' ) ) {
				if ( 'module' === $kind ) {
					$out[ $v ] = Agarwal_Audit_Log_Humanize::module( $v );
					continue;
				}
				if ( 'action' === $kind ) {
					$out[ $v ] = Agarwal_Audit_Log_Humanize::action( $v );
					continue;
				}
				if ( 'object_type' === $kind ) {
					$out[ $v ] = Agarwal_Audit_Log_Humanize::object_type( $v );
					continue;
				}
			}
			$out[ $v ] = $v;
		}
		return $out;
	}

	private static function field_select( $label, $name, array $options, $selected ) {
		echo '<div class="agarwal-audit-field"><label for="agarwal-audit-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>';
		printf( '<select id="agarwal-audit-%1$s" name="%1$s">', esc_attr( $name ) );
		printf( '<option value="">%s</option>', esc_html__( 'Any', 'bricks-child' ) );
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
			'<div class="agarwal-audit-field"><label for="agarwal-audit-%2$s">%1$s</label><input type="search" id="agarwal-audit-%2$s" name="%2$s" value="%3$s"></div>',
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( $value )
		);
	}

	private static function field_date_range( $label, $from, $to, array $f ) {
		printf(
			'<div class="agarwal-audit-field"><label>%s</label><span class="agarwal-audit-range">
				<input type="date" name="%s" value="%s" aria-label="%s"> <input type="date" name="%s" value="%s" aria-label="%s"></span>%s</div>',
			esc_html( $label ),
			esc_attr( $from ),
			esc_attr( $f[ $from ] ),
			esc_attr__( 'From date', 'bricks-child' ),
			esc_attr( $to ),
			esc_attr( $f[ $to ] ),
			esc_attr__( 'To date', 'bricks-child' ),
			self::date_presets_html( $f )
		);
	}

	/** Quick "Today / 7 days / 30 days" links that keep every other filter as-is. */
	private static function date_presets_html( array $f ) {
		$today = current_time( 'Y-m-d' );

		$presets = array(
			__( 'Today', 'bricks-child' )   => array( $today, $today ),
			__( '7 days', 'bricks-child' )  => array( gmdate( 'Y-m-d', strtotime( '-6 days', strtotime( $today ) ) ), $today ),
			__( '30 days', 'bricks-child' ) => array( gmdate( 'Y-m-d', strtotime( '-29 days', strtotime( $today ) ) ), $today ),
		);

		$links = array();
		foreach ( $presets as $label => $range ) {
			$links[] = sprintf(
				'<a href="%s" class="agarwal-audit-date-preset">%s</a>',
				esc_url( self::preset_url( $f, $range[0], $range[1] ) ),
				esc_html( $label )
			);
		}

		return '<span class="agarwal-audit-date-presets">' . implode( ' | ', $links ) . '</span>';
	}

	/** Same query as the filter form itself, but with the date range overridden — used by the quick presets. */
	private static function preset_url( array $f, $date_from, $date_to ) {
		$args = array( 'page' => self::PAGE_SLUG );
		foreach ( $f as $key => $val ) {
			if ( in_array( $key, array( 'date_from', 'date_to' ), true ) ) {
				continue;
			}
			$out_key = 'search' === $key ? 's' : $key;
			if ( '' !== (string) $val ) {
				$args[ $out_key ] = $val;
			}
		}
		$args['date_from'] = $date_from;
		$args['date_to']   = $date_to;

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}
}
