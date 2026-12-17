<?php
/**
 * "Regenerate images" bulk action on the Sponsor Ads list.
 *
 * @package SponsorManager
 */

namespace SponsorManager\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SponsorManager\Constants;

/**
 * Rebuilds the image sizes of the selected ads' images, so older uploads get the
 * current crops (and WebP copies, where the site makes them) without WP-CLI.
 * Existing files are kept; only missing or changed sizes are written.
 */
class RegenerateImages {

	const ACTION = 'sponsor_manager_regenerate_images';

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_filter( 'bulk_actions-edit-' . Constants::POST_TYPE, array( __CLASS__, 'add_action' ) );
		add_filter( 'handle_bulk_actions-edit-' . Constants::POST_TYPE, array( __CLASS__, 'handle' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function add_action( $actions ) {
		if ( current_user_can( 'upload_files' ) ) {
			$actions[ self::ACTION ] = __( 'Regenerate images', 'sponsor-manager' );
		}
		return $actions;
	}

	/**
	 * @param string $redirect Redirect URL.
	 * @param string $action   Chosen bulk action.
	 * @param int[]  $post_ids Selected ads.
	 * @return string
	 */
	public static function handle( $redirect, $action, $post_ids ) {
		if ( self::ACTION !== $action || ! current_user_can( 'upload_files' ) ) {
			return $redirect;
		}

		$attachments = array();
		foreach ( (array) $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$thumb_id = (int) get_post_thumbnail_id( $post_id );
			if ( $thumb_id && wp_attachment_is_image( $thumb_id ) ) {
				$attachments[ $thumb_id ] = $thumb_id;
			}
		}

		$done   = 0;
		$failed = 0;
		if ( $attachments ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- several large images.
			}
			foreach ( $attachments as $attachment_id ) {
				if ( self::regenerate( $attachment_id ) ) {
					++$done;
				} else {
					++$failed;
				}
			}
		}

		return add_query_arg(
			array(
				'sm_regenerated' => $done,
				'sm_regen_fail'  => $failed,
			),
			remove_query_arg( array( 'sm_regenerated', 'sm_regen_fail' ), $redirect )
		);
	}

	/**
	 * Rebuild one attachment's sizes.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private static function regenerate( $attachment_id ) {
		// With WP Offload Media removing local copies, ask it to bring the file back first.
		add_filter( 'as3cf_get_attached_file_copy_back_to_local', '__return_true' );
		$attached = get_attached_file( $attachment_id );
		$original = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $attachment_id ) : false;
		remove_filter( 'as3cf_get_attached_file_copy_back_to_local', '__return_true' );

		// Prefer the pre-scaling original, as WP-CLI does. Fall back to the attached file.
		$source = ( $original && file_exists( $original ) ) ? $original : $attached;
		if ( ! $source || ! file_exists( $source ) ) {
			return false;
		}

		$metadata = wp_generate_attachment_metadata( $attachment_id, $source );
		if ( is_wp_error( $metadata ) || empty( $metadata ) ) {
			return false;
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );
		return true;
	}

	/**
	 * Result notice after the redirect.
	 */
	public static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ! isset( $_GET['sm_regenerated'] ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-' . Constants::POST_TYPE !== $screen->id ) {
			return;
		}
		$done   = absint( $_GET['sm_regenerated'] );
		$failed = isset( $_GET['sm_regen_fail'] ) ? absint( $_GET['sm_regen_fail'] ) : 0;
		// phpcs:enable

		if ( ! $done && ! $failed ) {
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'None of the selected ads has a featured image to regenerate.', 'sponsor-manager' ) );
			return;
		}

		if ( $done ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of images. */
						_n( 'Regenerated %d ad image.', 'Regenerated %d ad images.', $done, 'sponsor-manager' ),
						$done
					)
				)
			);
		}
		if ( $failed ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of images. */
						_n( '%d image could not be regenerated: its original file was not found on the server.', '%d images could not be regenerated: their original files were not found on the server.', $failed, 'sponsor-manager' ),
						$failed
					)
				)
			);
		}
	}
}
