<?php
/**
 * Foundation: remove the "New Password" / "Confirm New Password" fields from
 * wp-admin's user profile screens (Users > Edit User, and the current user's
 * own Profile screen).
 *
 * Client request: nobody — not even an administrator editing another
 * administrator — should be able to hand-set a member's password from
 * wp-admin. "Send Password Reset Link" (a separate, unaffected row action on
 * Users > All Users) remains the only way to get a member into their
 * account. Role-based and site-wide, so it lives here rather than in any one
 * module.
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'show_password_fields', '__return_false' );
