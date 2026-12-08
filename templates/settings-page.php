<?php
/**
 * Settings page template for ATmosphere.
 *
 * @package Atmosphere
 */

\defined( 'ABSPATH' ) || exit;
?>
<div class="wrap">
	<h1><?php \esc_html_e( 'ATmosphere', 'atmosphere' ); ?></h1>
	<p><?php \esc_html_e( 'Publish your WordPress content to the ATmosphere, an open social network. Posts share to Bluesky and save in full via standard.site for reading apps.', 'atmosphere' ); ?></p>

	<form method="post" action="options.php">
		<?php \settings_fields( 'atmosphere' ); ?>
		<?php \do_settings_sections( 'atmosphere' ); ?>
		<?php \submit_button(); ?>
	</form>
</div>
