<?php
/**
 * Onboarding: optional profile picture for a member (primary or family member).
 *
 * Stored as a Media Library attachment id in user meta (never in the
 * Agarwal_Profile_Fields registry, so the dashboard / reports / directory
 * field loops don't try to print an id as if it were a text answer). Any
 * code that calls get_avatar() for a member automatically gets this picture
 * via the `pre_get_avatar_data` filter below, falling back to the default
 * avatar when none is set.
 *
 * HTTP-agnostic except for reading an already-built $_FILES-shaped array.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Profile_Picture {

	const META_ID   = '_agarwal_profile_picture_id';
	const MAX_BYTES = 3145728; // 3 MB.

	public static function init() {
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'filter_avatar_data' ), 10, 2 );
	}

	/** @return array<string,string> ext-regex => mime, the only formats accepted. */
	public static function allowed_mimes() {
		return array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
		);
	}

	/** @return int Attachment id, or 0 if the user has no picture. */
	public static function get_attachment_id( $user_id ) {
		return (int) get_user_meta( $user_id, self::META_ID, true );
	}

	/**
	 * @param array $file A single $_FILES-shaped entry (name, type, tmp_name, error, size).
	 * @return bool True if a file was actually chosen (an empty file input
	 *              submits error UPLOAD_ERR_NO_FILE, which means "no picture").
	 */
	public static function has_file( $file ) {
		return is_array( $file ) && isset( $file['error'] ) && UPLOAD_ERR_NO_FILE !== (int) $file['error'] && ! empty( $file['name'] );
	}

	/**
	 * Cheap, side-effect-free validation, run BEFORE anything is persisted so
	 * a bad picture never leaves a half-created registration behind.
	 *
	 * @return true|WP_Error
	 */
	public static function validate( $file ) {
		if ( ! self::has_file( $file ) ) {
			return true;
		}

		if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new WP_Error( 'picture_upload_failed', __( 'The picture could not be uploaded. Please try a different file.', 'bricks-child' ) );
		}

		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return new WP_Error( 'picture_too_large', __( 'The picture is too large. Please choose one under 3 MB.', 'bricks-child' ) );
		}

		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], self::allowed_mimes() );
		if ( empty( $check['type'] ) || ! in_array( $check['type'], self::allowed_mimes(), true ) ) {
			return new WP_Error( 'picture_bad_type', __( 'Please choose a JPG, PNG or WebP image.', 'bricks-child' ) );
		}

		return true;
	}

	/**
	 * Validate, store in the Media Library (authored by the picture's owner)
	 * and set as the user's picture, replacing (and deleting) any previous
	 * one.
	 *
	 * @param int   $user_id Picture owner.
	 * @param array $file    $_FILES-shaped entry.
	 * @return int|WP_Error|null Attachment id; WP_Error on failure; null if no file was chosen.
	 */
	public static function save_upload( $user_id, $file ) {
		if ( ! self::has_file( $file ) ) {
			return null;
		}

		$valid = self::validate( $file );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		if ( ! function_exists( 'media_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}

		// media_handle_upload() reads from $_FILES by key, so expose this one
		// entry under a throwaway key (the real $_FILES shape for family rows
		// is nested and can't be passed directly).
		$key            = 'agarwal_profile_picture_upload';
		$_FILES[ $key ] = $file;

		$attachment_id = media_handle_upload(
			$key,
			0,
			array(
				'post_author' => (int) $user_id,
				'post_title'  => sprintf( 'Profile picture (user %d)', (int) $user_id ),
			),
			array(
				'test_form' => false,
				'mimes'     => self::allowed_mimes(),
			)
		);

		unset( $_FILES[ $key ] );

		if ( is_wp_error( $attachment_id ) ) {
			return new WP_Error( 'picture_upload_failed', __( 'The picture could not be saved. Please try a different file.', 'bricks-child' ) );
		}

		$previous = self::get_attachment_id( $user_id );
		update_user_meta( $user_id, self::META_ID, (int) $attachment_id );

		// Only ever delete a picture this module put there (authored by the
		// user), never an arbitrary attachment id found in the meta.
		if ( $previous && $previous !== (int) $attachment_id && (int) get_post_field( 'post_author', $previous ) === (int) $user_id ) {
			wp_delete_attachment( $previous, true );
		}

		return (int) $attachment_id;
	}

	public static function remove( $user_id ) {
		$id = self::get_attachment_id( $user_id );
		delete_user_meta( $user_id, self::META_ID );

		if ( $id && (int) get_post_field( 'post_author', $id ) === (int) $user_id ) {
			wp_delete_attachment( $id, true );
		}
	}

	/**
	 * The "Profile Picture (optional)" field block. $input_name is the
	 * file input's `name` (e.g. `agarwal_profile_picture`, or
	 * `agarwal_family_photo[__INDEX__]` for a family row).
	 *
	 * @param string $input_name
	 * @param int    $user_id    Whose current picture to preview (0 = none).
	 * @param bool   $disabled   Render the input disabled (the hidden family-row clone template).
	 */
	public static function render_field( $input_name, $user_id = 0, $disabled = false ) {
		$attachment_id = $user_id ? self::get_attachment_id( $user_id ) : 0;
		$thumb         = $attachment_id ? wp_get_attachment_image_url( $attachment_id, array( 96, 96 ) ) : '';
		?>
		<div class="agarwal-field agarwal-field--picture">
			<label><?php esc_html_e( 'Profile Picture (optional)', 'bricks-child' ); ?></label>
			<?php if ( $thumb ) : ?>
				<img class="agarwal-picture-preview" src="<?php echo esc_url( $thumb ); ?>" alt="" width="64" height="64">
			<?php endif; ?>
			<input type="file" name="<?php echo esc_attr( $input_name ); ?>" accept="image/jpeg,image/png,image/webp"<?php echo $disabled ? ' disabled' : ''; ?>>
			<p class="agarwal-field__hint"><?php esc_html_e( 'JPG, PNG or WebP, up to 3 MB. If the form shows an error after you submit, please choose the picture again.', 'bricks-child' ); ?></p>
			<?php if ( $thumb && ! $disabled && false === strpos( $input_name, '[' ) ) : ?>
				<label class="agarwal-checkbox-inline">
					<input type="checkbox" name="agarwal_remove_profile_picture" value="1">
					<?php esc_html_e( 'Remove my current picture', 'bricks-child' ); ?>
				</label>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Serve the member's own picture wherever WordPress asks for their avatar. */
	public static function filter_avatar_data( $args, $id_or_email ) {
		$user_id = 0;

		if ( is_numeric( $id_or_email ) ) {
			$user_id = (int) $id_or_email;
		} elseif ( $id_or_email instanceof WP_User ) {
			$user_id = (int) $id_or_email->ID;
		} elseif ( $id_or_email instanceof WP_Post ) {
			$user_id = (int) $id_or_email->post_author;
		} elseif ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$user = get_user_by( 'email', $id_or_email );
			$user_id = $user ? (int) $user->ID : 0;
		}

		if ( ! $user_id ) {
			return $args;
		}

		$attachment_id = self::get_attachment_id( $user_id );
		if ( ! $attachment_id ) {
			return $args;
		}

		$size = isset( $args['size'] ) ? (int) $args['size'] : 96;
		$url  = wp_get_attachment_image_url( $attachment_id, array( $size, $size ) );

		if ( $url ) {
			$args['url']          = $url;
			$args['found_avatar'] = true;
		}

		return $args;
	}
}
