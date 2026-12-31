<?php
/**
 * Tracking destination form.
 *
 * @var string $destination Saved destination: gtm, ga or none.
 *
 * @package SponsorManager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$choices = array(
	'gtm'  => array( __( 'Google Tag Manager', 'sponsor-manager' ), __( 'Adds events to the data layer. Your container needs a tag to forward them.', 'sponsor-manager' ) ),
	'ga'   => array( __( 'Google Analytics', 'sponsor-manager' ), __( 'Sends events straight to the Google tag already on your site.', 'sponsor-manager' ) ),
	'none' => array( __( 'Browser event only', 'sponsor-manager' ), __( 'Sends nothing to Google. Use the event below to connect another tool.', 'sponsor-manager' ) ),
);
$example = "document.addEventListener( 'sponsor-manager:track', ( { detail } ) => {\n\tconst { event, ...details } = detail;\n\tposthog.capture( event, details );\n} );";
?>
<div class="card" style="max-width:720px;margin-top:20px;padding:8px 20px 20px;">
	<h2><?php esc_html_e( 'Ad views and clicks', 'sponsor-manager' ); ?></h2>
	<p><?php esc_html_e( 'Sponsors blocks report sponsor_view when half an ad has been on screen for one second, and sponsor_click when it is clicked. Each includes sponsor_placement, sponsor_ad and sponsor_ad_id.', 'sponsor-manager' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=sponsor_manager&tab=tracking' ) ); ?>">
		<?php wp_nonce_field( 'sponsor_manager_save_tracking' ); ?>
		<input type="hidden" name="sponsor_manager_save_tracking" value="1">
		<fieldset>
			<legend><strong><?php esc_html_e( 'Send stats to', 'sponsor-manager' ); ?></strong></legend>
			<?php foreach ( $choices as $value => $choice ) : ?>
				<p>
					<label>
						<input type="radio" name="sponsor_manager_tracking" value="<?php echo esc_attr( $value ); ?>" <?php checked( $destination, $value ); ?>>
						<?php echo esc_html( $choice[0] ); ?>
					</label><br>
					<span class="description"><?php echo esc_html( $choice[1] ); ?></span>
				</p>
			<?php endforeach; ?>
		</fieldset>
		<p class="description"><?php esc_html_e( 'If your site uses a page cache, clear it after changing this.', 'sponsor-manager' ); ?></p>
		<?php submit_button( __( 'Save tracking', 'sponsor-manager' ) ); ?>
	</form>
	<h2><?php esc_html_e( 'Other analytics tools', 'sponsor-manager' ); ?></h2>
	<p><?php esc_html_e( 'Every choice above also fires a sponsor-manager:track event in the browser. For example, with PostHog:', 'sponsor-manager' ); ?></p>
	<pre style="overflow:auto;padding:12px;background:#f6f7f7;"><code style="padding:0;background:none;"><?php echo esc_html( $example ); ?></code></pre>
</div>
