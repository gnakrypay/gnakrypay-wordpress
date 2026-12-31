<?php
/**
 * Plugin Name:       GnakryPay for WordPress
 * Plugin URI:        https://gnakrypay.com
 * Description:       Boutons de paiement, dons, adhésions et Easy Digital Downloads avec GnakryPay.
 * Version:           0.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            GnakryPay
 * License:           GPL-2.0-or-later
 * Text Domain:       gnakrypay-wordpress
 *
 * @package GnakryPay_WP
 */

defined( 'ABSPATH' ) || exit;

define( 'GNAKRYPAY_WP_VERSION', '0.2.0' );
define( 'GNAKRYPAY_WP_DIR', plugin_dir_path( __FILE__ ) );

if ( ! file_exists( GNAKRYPAY_WP_DIR . 'vendor/autoload.php' ) ) {
	add_action( 'admin_notices', static function () {
		echo '<div class="notice notice-error"><p>GnakryPay for WordPress : dépendances manquantes.</p></div>';
	} );
	return;
}
require_once GNAKRYPAY_WP_DIR . 'vendor/autoload.php';
require_once GNAKRYPAY_WP_DIR . 'includes/class-core.php';
require_once GNAKRYPAY_WP_DIR . 'includes/class-wp.php';
require_once GNAKRYPAY_WP_DIR . 'includes/class-edd.php';

register_activation_hook( __FILE__, array( 'GnakryPay_WP\Wpdb_Store', 'install' ) );
register_deactivation_hook( __FILE__, array( 'GnakryPay_WP\\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'GnakryPay_WP\Plugin', 'init' ) );
add_action( 'plugins_loaded', array( 'GnakryPay_WP\Edd', 'init' ), 20 );
