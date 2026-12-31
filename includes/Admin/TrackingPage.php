<?php
/**
 * Tracking tab on the Sponsor Manager dashboard.
 *
 * @package SponsorManager
 */

namespace SponsorManager\Admin;

use SponsorManager\Constants;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Chooses where ad views and clicks are sent.
 */
class TrackingPage {

	/**
	 * Register the save handler.
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Where stats go: gtm, ga or none. The browser event fires for all three.
	 *
	 * @return string
	 */
	public static function destination() {
		$saved = get_option( Constants::TRACKING_OPTION, 'gtm' );
		return in_array( $saved, array( 'gtm', 'ga', 'none' ), true ) ? $saved : 'gtm';
	}

	/**
	 * Persist the destination.
	 */
	public static function handle_save() {
		if ( ! isset( $_POST['sponsor_manager_save_tracking'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change Sponsor Manager tracking.', 'sponsor-manager' ) );
		}
		check_admin_referer( 'sponsor_manager_save_tracking' );

		$destination = isset( $_POST['sponsor_manager_tracking'] ) ? sanitize_key( wp_unslash( $_POST['sponsor_manager_tracking'] ) ) : '';
		if ( in_array( $destination, array( 'gtm', 'ga', 'none' ), true ) ) {
			update_option( Constants::TRACKING_OPTION, $destination );
		}

		wp_safe_redirect( Dashboard::url( array( 'tab' => 'tracking', 'updated' => 'tracking-saved' ) ) );
		exit;
	}

	/**
	 * Output the Tracking tab.
	 */
	public static function render() {
		$destination = self::destination();
		require SPONSOR_MANAGER_PATH . 'includes/Admin/views/tracking-tab.php';
	}
}
