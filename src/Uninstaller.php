<?php
/**
 * Desinstalación limpia: deja el sitio como estaba antes del plugin.
 *
 * Solo borra lo que el plugin creó y registró: su opción, su meta `_chompix` y los
 * ficheros listados en ella. Nunca toca metadatos ni ficheros de otros plugins (RF-09).
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Desinstalador.
 */
final class Uninstaller {

	/**
	 * Ejecuta la limpieza. Por lotes, para no agotar la memoria en bibliotecas grandes.
	 */
	public static function run() {
		do {
			$ids = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => 100,
					'meta_key'       => Converter::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'no_found_rows'  => true,
				)
			);
			foreach ( $ids as $id ) {
				Converter::forget( $id );
			}
			$more = ! empty( $ids ); // Cada vuelta borra la meta, así que la consulta avanza sola.
		} while ( $more );

		Rewrite::remove();
		Rewrite::remove_probe();
		delete_option( Rewrite::STATUS );
		delete_option( Bulk::OPTION );
		delete_option( Bulk::LOCK );
		delete_option( Settings::OPTION );
		delete_transient( Settings::QUOTA_CACHE );
		delete_transient( Bulk::STATUS_CACHE );
	}
}
