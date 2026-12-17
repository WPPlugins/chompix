<?php
/**
 * Arranque: registra hooks según haya clave o no.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Punto de entrada.
 */
final class Plugin {

	/**
	 * Registra los hooks. Sin clave solo existe la página de ajustes: ningún hook
	 * que pueda hacer una llamada saliente llega a registrarse (sec-consent-012, D8).
	 */
	public static function boot() {
		if ( is_admin() ) {
			Settings::register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}
		if ( ! Settings::has_key() ) {
			return;
		}
		Converter::register();
		Delivery::register();
		Bulk::register();
		/**
		 * Con clave, tras registrar la conversión al subir (S3.2) y la entrega (S3.3).
		 */
		do_action( 'chompix_booted' );
	}
}
