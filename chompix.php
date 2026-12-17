<?php
/**
 * Plugin Name:       Chompix
 * Plugin URI:        https://chompix.top
 * Description:       Converts your images to AVIF and WebP in the cloud. Needs nothing from your hosting: no GD, no Imagick, no server configuration.
 * Version:           0.1.4
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Chompix
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       chompix
 * Domain Path:       /languages
 *
 * @package Chompix
 */

defined( 'ABSPATH' ) || exit;

define( 'CHOMPIX_VERSION', '0.1.4' );
define( 'CHOMPIX_FILE', __FILE__ );
define( 'CHOMPIX_DEFAULT_ENDPOINT', 'https://api.chompix.top' );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Chompix\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

add_action( 'plugins_loaded', array( 'Chompix\\Plugin', 'boot' ) );
register_deactivation_hook( __FILE__, array( 'Chompix\\Rewrite', 'remove' ) );
