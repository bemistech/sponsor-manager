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
		add_action( 'admin_post_bemistech_update_channel', array( __CLASS__, 'save_channel' ) );
	}

	/**
	 * Which releases this site takes: "beta" or "stable".
	 *
	 * 1. BEMISTECH_UPDATE_CHANNEL in wp-config.php, if defined, wins outright.
	 * 2. Otherwise the choice saved on Dashboard > Updates. It is stored with a fingerprint of
	 *    this site's address, so when the database is copied to another site (live to staging
	 *    or staging to live) the copy ignores it, even after a search-replace of URLs.
	 * 3. Otherwise beta when WP_ENVIRONMENT_TYPE is "staging", else stable.
	 *
	 * @return string
	 */
	public static function channel() {
		if ( defined( 'BEMISTECH_UPDATE_CHANNEL' ) ) {
			return 'beta' === strtolower( (string) BEMISTECH_UPDATE_CHANNEL ) ? 'beta' : 'stable';
		}
		$saved = get_site_option( 'bemistech_update_channel' );
		if ( is_array( $saved ) && isset( $saved['channel'], $saved['site'] ) && hash_equals( self::site_fingerprint(), (string) $saved['site'] ) ) {
			return 'beta' === $saved['channel'] ? 'beta' : 'stable';
		}
		$channel = 'staging' === wp_get_environment_type() ? 'beta' : 'stable';
		$channel = apply_filters( 'bemistech_update_channel', $channel, 'sponsor-manager' );
		return 'beta' === $channel ? 'beta' : 'stable';
	}

	/**
	 * A hash of this site's address. Search-replace cannot rewrite it, so a saved channel
	 * belongs only to the site that saved it.
	 *
	 * @return string
	 */
	private static function site_fingerprint() {
		$home = strtolower( untrailingslashit( preg_replace( '#^https?://#i', '', network_home_url() ) ) );
		return hash( 'sha256', 'bemistech-update-channel|' . $home );
	}

	/**
	 * Show and change the channel on Dashboard > Updates. Shown once for all packages.
	 */
	public static function channel_notice() {
		if ( defined( 'BEMISTECH_CHANNEL_NOTICE_SHOWN' ) ) {
			return;
		}
		define( 'BEMISTECH_CHANNEL_NOTICE_SHOWN', true );
		$beta = 'beta' === self::channel();
		echo '<div class="notice notice-' . ( $beta ? 'warning' : 'info' ) . ' inline"><p>';
		echo $beta
			? esc_html__( 'Bemis Tech packages on this site follow the Beta update channel: pre-releases are offered as well as stable releases.', 'sponsor-manager' )
			: esc_html__( 'Bemis Tech packages on this site follow the Stable update channel.', 'sponsor-manager' );
		echo '</p>';
		if ( defined( 'BEMISTECH_UPDATE_CHANNEL' ) ) {
			echo '<p>' . esc_html__( 'Set by BEMISTECH_UPDATE_CHANNEL in wp-config.php.', 'sponsor-manager' ) . '</p>';
		} elseif ( current_user_can( 'update_plugins' ) ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 8px">
				<input type="hidden" name="action" value="bemistech_update_channel">
				<?php wp_nonce_field( 'bemistech_update_channel' ); ?>
				<label for="bemistech-channel"><?php esc_html_e( 'Update channel', 'sponsor-manager' ); ?></label>
				<select id="bemistech-channel" name="bemistech_channel">
					<option value="stable" <?php selected( ! $beta ); ?>><?php esc_html_e( 'Stable', 'sponsor-manager' ); ?></option>
					<option value="beta" <?php selected( $beta ); ?>><?php esc_html_e( 'Beta (pre-releases)', 'sponsor-manager' ); ?></option>
				</select>
				<?php submit_button( __( 'Save channel', 'sponsor-manager' ), 'secondary', 'submit', false ); ?>
				<span class="description"><?php esc_html_e( 'Saved for this site\'s address only: a copy of this database on another site ignores it.', 'sponsor-manager' ); ?></span>
			</form>
			<?php
		}
		echo '</div>';
	}

	/**
	 * Save the channel chosen on Dashboard > Updates, then check for updates again.
	 */
	public static function save_channel() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You cannot change the update channel.', 'sponsor-manager' ), 403 );
		}
		check_admin_referer( 'bemistech_update_channel' );
		$channel = isset( $_POST['bemistech_channel'] ) && 'beta' === $_POST['bemistech_channel'] ? 'beta' : 'stable';
		update_site_option(
			'bemistech_update_channel',
			array(
				'channel' => $channel,
				'site'    => self::site_fingerprint(),
			)
		);
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		wp_safe_redirect( add_query_arg( 'force-check', '1', is_multisite() ? network_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' ) ) );
		exit;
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
