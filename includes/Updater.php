<?php
/**
 * Plugin updates from the Cloudflare metadata file.
 *
 * @package SponsorManager
 */

namespace SponsorManager;

use SponsorManager\Updates\License;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offers Sponsor Manager from the published metadata on updates.bemistech.com.
 */
class Updater {

	const METADATA_URL = 'https://updates.bemistech.com/sponsor-manager.json';

	const BETA_METADATA_URL = 'https://updates.bemistech.com/sponsor-manager-beta.json';

	const PACKAGE_PREFIX = 'https://updates.bemistech.com/sponsor-manager/';

	/**
	 * Whether a metadata request is already running.
	 *
	 * @var bool
	 */
	private static $checking = false;

	/**
	 * Whether the update hooks are already registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Register the metadata check and the request key.
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'update_plugins_updates.bemistech.com', array( __CLASS__, 'from_hostname' ), 10, 4 );
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'offer' ) );
		add_filter( 'http_request_args', array( __CLASS__, 'authorize' ), 10, 2 );
		add_action( 'core_upgrade_preamble', array( __CLASS__, 'channel_notice' ) );
	}

	/**
	 * Which releases this site takes: "beta" or "stable".
	 *
	 * Set BEMISTECH_UPDATE_CHANNEL in wp-config.php to choose; nothing can override it. Without it, a site whose
	 * WP_ENVIRONMENT_TYPE is "staging" takes betas and every other site takes stable releases.
	 * The setting lives in wp-config.php, not the database, so copying the live database
	 * to staging cannot switch staging back to stable.
	 *
	 * @return string
	 */
	public static function channel() {
		if ( defined( 'BEMISTECH_UPDATE_CHANNEL' ) ) {
			return 'beta' === strtolower( (string) BEMISTECH_UPDATE_CHANNEL ) ? 'beta' : 'stable';
		}
		$channel = 'staging' === wp_get_environment_type() ? 'beta' : 'stable';
		$channel = apply_filters( 'bemistech_update_channel', $channel, 'sponsor-manager' );
		return 'beta' === $channel ? 'beta' : 'stable';
	}

	/**
	 * Say on Dashboard > Updates which channel this site follows. Shown once for all packages.
	 */
	public static function channel_notice() {
		if ( defined( 'BEMISTECH_CHANNEL_NOTICE_SHOWN' ) ) {
			return;
		}
		define( 'BEMISTECH_CHANNEL_NOTICE_SHOWN', true );
		$beta = 'beta' === self::channel();
		printf(
			'<div class="notice notice-%1$s inline"><p>%2$s</p></div>',
			$beta ? 'warning' : 'info',
			$beta
				? esc_html__( 'Bemis Tech packages on this site follow the Beta update channel: pre-releases are offered as well as stable releases.', 'sponsor-manager' )
				: esc_html__( 'Bemis Tech packages on this site follow the Stable update channel.', 'sponsor-manager' )
		);
	}

	/**
	 * Answer WordPress when it asks the Update URI host about this plugin.
	 *
	 * @param array|false $update      Existing update data.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin basename.
	 * @param array       $locales     Installed locales.
	 * @return array|false
	 */
	public static function from_hostname( $update, $plugin_data, $plugin_file, $locales ) {
		unset( $plugin_data, $locales );
		if ( plugin_basename( SPONSOR_MANAGER_FILE ) !== $plugin_file ) {
			return $update;
		}
		$remote = self::metadata();
		if ( ! isset( $remote['version'], $remote['download_url'] ) ) {
			return $update;
		}
		return array(
			'slug'        => 'sponsor-manager',
			'plugin'      => $plugin_file,
			'version'     => $remote['version'],
			'new_version' => $remote['version'],
			'url'         => $remote['details_url'],
			'package'     => $remote['download_url'],
		);
	}

	/**
	 * Add a newer package to the plugin update list.
	 *
	 * @param mixed $transient Update transient.
	 * @return mixed
	 */
	public static function offer( $transient ) {
		if ( self::$checking || ! is_object( $transient ) ) {
			return $transient;
		}
		self::$checking = true;
		$remote         = self::metadata();
		self::$checking = false;
		$file           = plugin_basename( SPONSOR_MANAGER_FILE );
		$installed      = defined( 'SPONSOR_MANAGER_VERSION' ) ? SPONSOR_MANAGER_VERSION : '';
		if ( ! isset( $remote['version'], $remote['download_url'] ) || '' === $installed || ! version_compare( $remote['version'], $installed, '>' ) ) {
			return $transient;
		}
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		unset( $transient->no_update[ $file ] );
		$transient->response[ $file ] = (object) array(
			'id'          => $file,
			'slug'        => 'sponsor-manager',
			'plugin'      => $file,
			'new_version' => $remote['version'],
			'url'         => $remote['details_url'],
			'package'     => $remote['download_url'],
		);
		return $transient;
	}

	/**
	 * Send this plugin's license key only with its own update requests.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url  Request URL.
	 * @return array
	 */
	public static function authorize( $args, $url ) {
		if ( ! is_string( $url ) || ! self::is_update_url( $url ) ) {
			return $args;
		}
		$key = License::plain();
		if ( '' === $key ) {
			return $args;
		}
		if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
			$args['headers'] = array();
		}
		$args['headers']['Authorization'] = 'Bearer ' . $key;
		// Do not follow redirects, so the key can only ever reach this host.
		$args['redirection'] = 0;
		return $args;
	}

	/**
	 * Whether a URL is this plugin's metadata or package.
	 *
	 * @param string $url Request URL.
	 * @return bool
	 */
	private static function is_update_url( $url ) {
		foreach ( array( self::METADATA_URL, self::BETA_METADATA_URL ) as $metadata ) {
			if ( $metadata === $url || 0 === strpos( $url, $metadata . '?' ) ) {
				return true;
			}
		}
		return 0 === strpos( $url, self::PACKAGE_PREFIX );
	}

	/**
	 * The newest release this site's channel offers. Beta sites take the beta build only
	 * while it is newer than the stable one, so a stable release always moves them on.
	 *
	 * @return array
	 */
	private static function metadata() {
		$stable = self::fetch( self::METADATA_URL );
		// A pre-release in the stable file is a publishing mistake; never offer it.
		if ( isset( $stable['version'] ) && false !== strpos( $stable['version'], '-' ) ) {
			$stable = array();
		}
		if ( 'beta' !== self::channel() ) {
			return $stable;
		}
		$beta = self::fetch( self::BETA_METADATA_URL );
		if ( isset( $beta['version'] ) && ( ! isset( $stable['version'] ) || version_compare( $beta['version'], $stable['version'], '>' ) ) ) {
			return $beta;
		}
		return $stable;
	}

	/**
	 * Read and validate one published metadata file.
	 *
	 * @param string $url Metadata URL.
	 * @return array
	 */
	private static function fetch( $url ) {
		$response = wp_remote_get( $url, array( 'timeout' => 8 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$version  = isset( $data['version'] ) ? (string) $data['version'] : '';
		$download = isset( $data['download_url'] ) ? (string) $data['download_url'] : '';
		$details  = isset( $data['details_url'] ) ? (string) $data['details_url'] : '';
		if ( ! preg_match( '/^\d+\.\d+\.\d+(?:\.\d+)?(?:-(?:alpha|beta|rc)\.\d+)?$/', $version ) || self::PACKAGE_PREFIX . 'sponsor-manager-' . $version . '.zip' !== $download || ! wp_http_validate_url( $download ) ) {
			return array();
		}
		if ( '' !== $details && ! wp_http_validate_url( $details ) ) {
			$details = '';
		}
		return array(
			'version'      => $version,
			'download_url' => $download,
			'details_url'  => $details,
		);
	}
}
