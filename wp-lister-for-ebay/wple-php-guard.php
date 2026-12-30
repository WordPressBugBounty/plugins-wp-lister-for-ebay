<?php
/**
 * PHP version guard for WP-Lister for eBay.
 *
 * Loaded by the main plugin file before anything else when PHP_VERSION < 7.4.
 * The rest of the plugin (and its bundled Guzzle/PSR libraries) uses PHP 7.4
 * syntax and would fatal on older PHP, so the plugin does not load and an
 * admin notice explains why instead.
 *
 * KEEP THIS FILE PHP 5.6 COMPATIBLE: no scalar/return types, no ??, no
 * short closures, no typed properties. CI lints it on PHP 5.6 and 7.0.
 */

if ( ! defined( 'WPLE_MIN_PHP_VERSION' ) ) {
	define( 'WPLE_MIN_PHP_VERSION', '7.4' );
}

if ( ! function_exists( 'wple_php_version_notice' ) ) {
	function wple_php_version_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$message = sprintf(
			'<strong>WP-Lister for eBay</strong> requires PHP %1$s or newer. This site runs PHP %2$s, so WP-Lister has not been loaded and your eBay listings and orders are not being synced. Please ask your host to update PHP to %1$s or newer; WP-Lister will start working again as soon as it is.',
			esc_html( WPLE_MIN_PHP_VERSION ),
			esc_html( PHP_VERSION )
		);
		echo '<div class="notice notice-error"><p>' . $message . '</p></div>';
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'admin_notices', 'wple_php_version_notice' );
	add_action( 'network_admin_notices', 'wple_php_version_notice' );
}
