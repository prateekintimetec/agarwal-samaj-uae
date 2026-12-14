<?php
/**
 * Admin screen for Agarwal_Member_Import: Members → Import.
 *
 *   upload CSV  ->  preview (nothing written)  ->  "Import now"  ->  progress
 *   page that runs the import in time-boxed batches until every household is done.
 *
 * Usable only by the administrator named in wp-config.php
 * (AGARWAL_PAID_UPGRADE_ADMIN) because it creates paid members in bulk, the same
 * gate as Members → "Mark as paid".
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Member_Import_Admin {

	const PAGE_SLUG  = 'agarwal-members-import';
	const MAX_BYTES  = 5 * MB_IN_BYTES;
	const MAX_SHOWN  = 300;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 20 );
		add_action( 'admin_post_agarwal_import_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_agarwal_import_run', array( __CLASS__, 'handle_run' ) );
		add_action( 'admin_post_agarwal_import_template', array( __CLASS__, 'handle_template' ) );
	}

	public static function register_menu() {
		add_submenu_page(
			Agarwal_Members_Admin::PAGE_SLUG,
			__( 'Import members', 'bricks-child' ),
			__( 'Import', 'bricks-child' ),
			Agarwal_Members_Admin::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function allowed() {
		return current_user_can( Agarwal_Members_Admin::CAPABILITY ) && Agarwal_Paid_Upgrade::user_can_upgrade( get_current_user_id() );
	}

	private static function deny() {
		wp_die( esc_html__( 'Only the designated administrator can import members.', 'bricks-child' ), 403 );
	}

	/* --------------------------------------------------------------------- *
	 * Handlers
	 * --------------------------------------------------------------------- */

	public static function handle_template() {
		if ( ! self::allowed() ) {
			self::deny();
		}
		check_admin_referer( 'agarwal_import_template' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="agarwal-members-import-template.csv"' );
		echo Agarwal_Member_Import::template_csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function handle_upload() {
		if ( ! self::allowed() ) {
			self::deny();
		}
		check_admin_referer( 'agarwal_import_upload' );

		$file = $_FILES['import_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $file || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			wp_safe_redirect( self::url( array( 'notice' => 'no_file' ) ) );
			exit;
		}
		if ( (int) $file['size'] > self::MAX_BYTES || ! preg_match( '/\.(csv|txt)$/i', (string) $file['name'] ) ) {
			wp_safe_redirect( self::url( array( 'notice' => 'bad_file' ) ) );
			exit;
		}

		$text   = (string) file_get_contents( $file['tmp_name'] );
		$parsed = Agarwal_Member_Import::parse( $text );
		if ( $parsed['error'] ) {
			wp_safe_redirect( self::url( array( 'notice' => 'parse_error', 'detail' => rawurlencode( $parsed['error'] ) ) ) );
			exit;
		}

		wp_safe_redirect( self::url( array( 'job' => Agarwal_Member_Import::create_job( $text, get_current_user_id() ) ) ) );
		exit;
	}

	public static function handle_run() {
		if ( ! self::allowed() ) {
			self::deny();
		}
		$token = isset( $_REQUEST['job'] ) ? sanitize_key( wp_unslash( $_REQUEST['job'] ) ) : '';
		check_admin_referer( 'agarwal_import_run_' . $token );

		Agarwal_Member_Import::run_batch( $token );

		wp_safe_redirect( self::url( array( 'job' => $token, 'run' => 1 ) ) );
		exit;
	}

	/* --------------------------------------------------------------------- *
	 * Rendering
	 * --------------------------------------------------------------------- */

	public static function render_page() {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Only the designated administrator can import members.', 'bricks-child' ), 403 );
		}

		$token = isset( $_GET['job'] ) ? sanitize_key( wp_unslash( $_GET['job'] ) ) : '';
		$job   = $token ? Agarwal_Member_Import::get_job( $token ) : null;

		echo '<div class="wrap"><h1>' . esc_html__( 'Import members', 'bricks-child' ) . '</h1>';
		self::render_notice();

		if ( $job && ! empty( $_GET['run'] ) ) {
			self::render_progress( $token, $job );
		} elseif ( $job ) {
			self::render_preview( $token, $job );
		} else {
			self::render_upload();
		}

		echo '</div>';
	}

	private static function render_notice() {
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$texts  = array(
			'no_file'     => __( 'Choose a CSV file to upload.', 'bricks-child' ),
			'bad_file'    => __( 'The file must be a .csv under 5 MB.', 'bricks-child' ),
			'parse_error' => isset( $_GET['detail'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['detail'] ) ) ) : '',
		);
		if ( ! empty( $texts[ $notice ] ) ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $texts[ $notice ] ) );
		}
	}

	private static function render_upload() {
		$template = wp_nonce_url( admin_url( 'admin-post.php?action=agarwal_import_template' ), 'agarwal_import_template' );
		?>
		<p><?php esc_html_e( 'Load existing paid members, with their families, from a spreadsheet. Every person becomes a paid member, linked to their household, with their registration details filled in.', 'bricks-child' ); ?></p>
		<ol>
			<li><?php esc_html_e( 'Use the membership Google Form export as it is (one response per household, with spouse and children columns), or download the template for a one-row-per-person file.', 'bricks-child' ); ?></li>
			<li><?php esc_html_e( 'In Google Sheets choose File → Download → Comma Separated Values (.csv).', 'bricks-child' ); ?></li>
			<li><?php esc_html_e( 'Upload it below. You will see exactly what would change before anything is saved.', 'bricks-child' ); ?></li>
		</ol>
		<p><?php esc_html_e( 'Safe to repeat: people are matched by email, so uploading a corrected file updates them and never creates duplicates. Blank cells never erase existing data. Nothing is deleted and no emails are sent.', 'bricks-child' ); ?></p>
		<p><a class="button" href="<?php echo esc_url( $template ); ?>"><?php esc_html_e( 'Download CSV template', 'bricks-child' ); ?></a></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="agarwal_import_upload">
			<?php wp_nonce_field( 'agarwal_import_upload' ); ?>
			<p><input type="file" name="import_file" accept=".csv,text/csv" required></p>
			<?php submit_button( __( 'Upload and preview', 'bricks-child' ), 'primary', 'submit', false ); ?>
		</form>
		<?php
	}

	private static function render_preview( $token, array $job ) {
		$parsed = Agarwal_Member_Import::parse( $job['csv'] );
		$result = Agarwal_Member_Import::preview( $parsed );
		$c      = $result['counts'];
		$back   = self::url();

		printf( '<p><strong>%s</strong></p>', esc_html( sprintf(
			/* translators: 1: households, 2: people */
			__( 'Preview: %1$d households, %2$d people in the file. Nothing has been saved yet.', 'bricks-child' ), $c['households'], $c['people']
		) ) );

		printf( '<p>%s</p>', esc_html( sprintf( __( 'Membership: %1$d households paid, %2$d non-paid (they join as non-paid members; use Mark as paid later).', 'bricks-child' ), $c['paid'], $c['nonpaid'] ) ) );

		echo '<ul style="list-style:disc;margin-left:20px">';
		foreach ( array(
			'new'       => __( 'new households to create', 'bricks-child' ),
			'updated'   => __( 'existing households with changes', 'bricks-child' ),
			'unchanged' => __( 'already up to date', 'bricks-child' ),
			'error'     => __( 'with problems, which will be skipped until fixed', 'bricks-child' ),
		) as $key => $label ) {
			printf( '<li><strong>%d</strong> %s</li>', (int) $c[ $key ], esc_html( $label ) );
		}
		echo '</ul>';

		if ( ! empty( $parsed['notes'] ) ) {
			echo '<div class="notice notice-info inline"><ul style="list-style:disc;margin-left:20px">';
			foreach ( array_slice( $parsed['notes'], 0, 15 ) as $note ) {
				echo '<li>' . esc_html( $note ) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( $parsed['unmapped'] ) {
			printf( '<div class="notice notice-warning inline"><p>%s %s</p></div>', esc_html__( 'These columns were not recognised and will be ignored:', 'bricks-child' ), esc_html( implode( ', ', $parsed['unmapped'] ) ) );
		}

		$shown = 0;
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th style="width:90px">' . esc_html__( 'Household', 'bricks-child' ) . '</th><th style="width:110px">' . esc_html__( 'Result', 'bricks-child' ) . '</th><th>' . esc_html__( 'People and details', 'bricks-child' ) . '</th></tr></thead><tbody>';
		// Problems first, then changes.
		usort( $result['plans'], static function ( $a, $b ) {
			$rank = array( 'error' => 0, 'updated' => 1, 'new' => 2, 'unchanged' => 3 );
			return $rank[ $a['status'] ] <=> $rank[ $b['status'] ];
		} );
		foreach ( $result['plans'] as $plan ) {
			if ( 'unchanged' === $plan['status'] && ! $plan['warnings'] ) {
				continue;
			}
			if ( ++$shown > self::MAX_SHOWN ) {
				break;
			}
			echo '<tr><td>' . esc_html( $plan['household'] ) . '</td><td>' . esc_html( self::status_label( $plan['status'] ) . ( $plan['paid'] ? '' : ' ' . __( '(non-paid)', 'bricks-child' ) ) ) . '</td><td>';
			foreach ( $plan['errors'] as $message ) {
				echo '<div style="color:#b32d2e">' . esc_html( $message ) . '</div>';
			}
			if ( 'error' !== $plan['status'] ) {
				foreach ( $plan['people'] as $p ) {
					if ( 'unchanged' === $p['action'] && ! $p['warnings'] ) {
						continue;
					}
					printf( '<div><strong>%s</strong> (%s)%s</div>', esc_html( $p['name'] ), esc_html( $p['relation'] ), $p['changes'] && 'create' !== $p['action'] ? ': ' . esc_html( implode( '; ', $p['changes'] ) ) : '' );
					foreach ( $p['warnings'] as $warning ) {
						echo '<div style="color:#996800;margin-left:12px">⚠ ' . esc_html( $warning ) . '</div>';
					}
				}
			}
			echo '</td></tr>';
		}
		if ( ! $shown ) {
			echo '<tr><td colspan="3">' . esc_html__( 'Nothing to change.', 'bricks-child' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $shown > self::MAX_SHOWN ) {
			echo '<p class="description">' . esc_html( sprintf( __( 'Showing the first %d; the rest are processed the same way.', 'bricks-child' ), self::MAX_SHOWN ) ) . '</p>';
		}

		$runnable = $c['new'] + $c['updated'];
		echo '<p style="margin-top:16px">';
		if ( $runnable ) {
			printf(
				'<a class="button button-primary" href="%s">%s</a> ',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=agarwal_import_run&job=' . $token ), 'agarwal_import_run_' . $token ) ),
				esc_html( sprintf( __( 'Import %d households now', 'bricks-child' ), $runnable ) )
			);
		}
		printf( '<a class="button" href="%s">%s</a></p>', esc_url( $back ), esc_html__( 'Choose a different file', 'bricks-child' ) );
	}

	private static function render_progress( $token, array $job ) {
		$total = (int) ( $job['total_households'] ?? 0 );
		$t     = $job['totals'];

		if ( ! $job['done'] ) {
			$next = wp_nonce_url( admin_url( 'admin-post.php?action=agarwal_import_run&job=' . $token ), 'agarwal_import_run_' . $token );
			printf( '<meta http-equiv="refresh" content="1;url=%s">', esc_url( $next ) );
			printf( '<p><strong>%s</strong></p><p>%s</p>', esc_html( sprintf( __( 'Importing… %1$d of %2$s households processed.', 'bricks-child' ), $t['households'], $total ?: '?' ) ), esc_html__( 'Keep this page open; it continues by itself.', 'bricks-child' ) );
			return;
		}

		printf( '<div class="notice notice-success inline"><p><strong>%s</strong></p></div>', esc_html__( 'Import finished.', 'bricks-child' ) );
		printf(
			'<ul style="list-style:disc;margin-left:20px"><li>%s</li><li>%s</li><li>%s</li><li>%s</li></ul>',
			esc_html( sprintf( __( '%d accounts created', 'bricks-child' ), $t['created'] ) ),
			esc_html( sprintf( __( '%d accounts updated', 'bricks-child' ), $t['updated'] ) ),
			esc_html( sprintf( __( '%d households already up to date', 'bricks-child' ), $t['skipped'] ) ),
			esc_html( sprintf( __( '%d households skipped because of problems', 'bricks-child' ), $t['failed'] ) )
		);

		$problems = array_filter( $job['results'], static function ( $r ) {
			return 'error' === $r['status'];
		} );
		if ( $problems ) {
			echo '<h2>' . esc_html__( 'Households skipped (fix these rows in the sheet and upload again)', 'bricks-child' ) . '</h2><ul style="list-style:disc;margin-left:20px">';
			foreach ( $problems as $r ) {
				foreach ( $r['messages'] as $message ) {
					printf( '<li>%s: %s</li>', esc_html( sprintf( __( 'Household %s', 'bricks-child' ), $r['household'] ) ), esc_html( $message ) );
				}
			}
			echo '</ul>';
		}

		printf( '<p><a class="button button-primary" href="%s">%s</a> <a class="button" href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=' . Agarwal_Members_Admin::PAGE_SLUG ) ), esc_html__( 'View members', 'bricks-child' ), esc_url( self::url() ), esc_html__( 'Import another file', 'bricks-child' ) );
	}

	private static function status_label( $status ) {
		$labels = array(
			'new'       => __( 'Will create', 'bricks-child' ),
			'updated'   => __( 'Will update', 'bricks-child' ),
			'unchanged' => __( 'Up to date', 'bricks-child' ),
			'error'     => __( 'Problem', 'bricks-child' ),
		);
		return $labels[ $status ] ?? $status;
	}
}
